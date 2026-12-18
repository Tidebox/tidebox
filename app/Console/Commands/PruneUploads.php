<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\UploadSession;
use App\Services\BlobStore;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Removes what uploads left behind:
 *
 *  - resumable upload sessions that did not finish within the TTL
 *    (tidebox.upload_session_ttl_hours, 72 h by default): their part
 *    file, the thumbnail the browser sent, a blob that was already moved
 *    into the store but never attached to a file, and the row;
 *  - finished sessions older than a day: only the row (the file and its
 *    blob belong to the tree);
 *  - part files without a session, scratch files of writes that died
 *    half-way and part files of the first-generation chunked upload, once
 *    nothing touched them for a day (including the legacy tree under
 *    storage/app/private/chunks);
 *  - batches that `tidebox:fsck --delete-orphans` put into quarantine,
 *    once they are older than Fsck::QUARANTINE_DAYS.
 *
 * Never deleted: a part file another process holds an flock() on (an
 * append or a finalize in progress), a session whose lock is held, and
 * anything in the scratch directory that does not match the names this
 * application gives its own scratch files (the scratch directory may be
 * shared with the web server's body spool).
 *
 * Runs hourly (routes/schedule/maintenance.php).
 */
class PruneUploads extends Command
{
    protected $signature = 'tidebox:prune-uploads
        {--hours= : Age in hours after which an unfinished upload is given up (default: tidebox.upload_session_ttl_hours)}
        {--dry-run : Only report what would be removed}';

    protected $description = 'Remove expired resumable uploads, old finished upload sessions and stale scratch files';

    /** Finished sessions are kept this long (a client may still ask for the result). */
    private const COMPLETED_KEEP_HOURS = 24;

    /** Scratch and orphan part files untouched for this long are stale. */
    private const STALE_FILE_HOURS = 24;

    private const CHUNK = 200;

    private bool $dryRun = false;

    /** @var array<string, int> */
    private array $counts = [
        'expired sessions' => 0,
        'finished sessions' => 0,
        'blobs never attached' => 0,
        'session thumbnails' => 0,
        'session part files' => 0,
        'orphan part files' => 0,
        'scratch files' => 0,
        'legacy chunk files' => 0,
        'quarantine batches' => 0,
        'skipped (in use)' => 0,
        'errors' => 0,
    ];

    private int $freedBytes = 0;

    public function handle(BlobStore $blobs): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        $hoursOption = $this->option('hours');

        if ($hoursOption !== null && (! is_numeric($hoursOption) || (int) $hoursOption < 1)) {
            $this->error('--hours must be a whole number of hours, at least 1.');

            return self::FAILURE;
        }

        $ttl = $hoursOption !== null
            ? (int) $hoursOption
            : max(1, (int) config('tidebox.upload_session_ttl_hours'));

        if ($this->dryRun) {
            $this->warn('Dry run: nothing is deleted.');
        }

        $this->expiredSessions($blobs, CarbonImmutable::now()->subHours($ttl));
        $this->finishedSessions(CarbonImmutable::now()->subHours(self::COMPLETED_KEEP_HOURS));

        $staleBefore = CarbonImmutable::now()->subHours(self::STALE_FILE_HOURS)->getTimestamp();

        try {
            $tmp = $blobs->tmpRoot();
        } catch (Throwable $e) {
            $tmp = null;
            $this->warn('The scratch directory is not configured; its stale files were not looked at.');
        }

        if ($tmp !== null && is_dir($tmp)) {
            $this->orphanParts($tmp.'/uploads', $staleBefore);
            $this->scratchFiles($tmp, $staleBefore);
            $this->sweepPartTree($tmp.'/chunks', $staleBefore);
        }

        foreach ($this->legacyChunkRoots() as $root) {
            $this->sweepPartTree($root, $staleBefore, legacy: true);
        }

        $this->expireQuarantine();

        $this->table(
            ['', $this->dryRun ? 'would remove' : 'removed'],
            collect($this->counts)->map(fn (int $n, string $label) => [$label, $n])->values()->all(),
        );

        $this->line(($this->dryRun ? 'Would free ' : 'Freed ').$this->formatBytes($this->freedBytes).'.');

        return $this->counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    // ── Sessions ────────────────────────────────────────────────────────────

    /** Unfinished sessions nobody touched since $cutoff. */
    private function expiredSessions(BlobStore $blobs, CarbonImmutable $cutoff): void
    {
        UploadSession::query()
            ->whereNull('completed_at')
            ->where('updated_at', '<', $cutoff)
            ->chunkById(self::CHUNK, function ($sessions) use ($blobs, $cutoff): void {
                foreach ($sessions as $session) {
                    /** @var UploadSession $session */
                    try {
                        $this->expireSession($blobs, $session, $cutoff);
                    } catch (Throwable $e) {
                        report($e);
                        $this->counts['errors']++;
                        $this->error('Upload '.$session->id.': '.OutputFormatter::escape($e->getMessage()));
                    }
                }
            });
    }

    private function expireSession(BlobStore $blobs, UploadSession $session, CarbonImmutable $cutoff): void
    {
        $partPath = $this->partPath($blobs, $session);

        if ($this->dryRun) {
            $this->counts['expired sessions']++;
            $this->countPart($partPath, 'session part files');
            $this->countBlob($session->blob_path);
            $this->countThumb($session->thumb_path);

            return;
        }

        // The same lock the upload service takes to attach the bytes: while
        // a request holds it, the session is alive whatever its age says.
        $lock = Cache::lock('cloudspace:upload:'.$session->id, 600);

        if (! $lock->get()) {
            $this->counts['skipped (in use)']++;

            return;
        }

        try {
            $part = $partPath !== null && is_file($partPath) ? @fopen($partPath, 'rb') : false;

            try {
                // An append or a finalize holds the part file locked.
                if ($part !== false && ! flock($part, LOCK_EX | LOCK_NB)) {
                    $this->counts['skipped (in use)']++;

                    return;
                }

                $fresh = UploadSession::query()->whereKey($session->id)->first();

                // Finished or touched meanwhile: not ours to remove.
                if ($fresh === null || $fresh->completed_at !== null || ($fresh->updated_at !== null && $fresh->updated_at->greaterThanOrEqualTo($cutoff))) {
                    return;
                }

                // The row goes first, so nothing can resume the session
                // while its bytes are being removed. A crash after this
                // leaves files without a row, which the sweeps below and
                // `tidebox:fsck --orphans` find.
                UploadSession::query()->whereKey($fresh->id)->delete();
                $this->counts['expired sessions']++;

                if ($partPath !== null && is_file($partPath)) {
                    $size = (int) @filesize($partPath);

                    if (@unlink($partPath)) {
                        $this->counts['session part files']++;
                        $this->freedBytes += $size;
                    }
                }

                $this->discardBlob($fresh->blob_path);
                $this->discardThumb($fresh->thumb_path);
            } finally {
                if ($part !== false) {
                    flock($part, LOCK_UN);
                    fclose($part);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** Finished sessions older than $cutoff: the row only. */
    private function finishedSessions(CarbonImmutable $cutoff): void
    {
        $query = UploadSession::query()
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $cutoff);

        if ($this->dryRun) {
            $this->counts['finished sessions'] += (clone $query)->count();

            return;
        }

        // A thumbnail still on a finished row was never handed to a file
        // (the service clears the column when it is); it goes with the row
        // when no file uses it.
        (clone $query)->whereNotNull('thumb_path')->select(['id', 'thumb_path'])
            ->chunkById(self::CHUNK, function ($sessions): void {
                foreach ($sessions as $session) {
                    $this->discardThumb($session->thumb_path, afterRowsGone: [$session->id]);
                }
            });

        try {
            $this->counts['finished sessions'] += $query->delete();
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->error('Finished sessions: '.OutputFormatter::escape($e->getMessage()));
        }
    }

    /**
     * Delete a blob a session moved into the store, unless a file or a
     * version refers to it (the bytes were attached after all).
     */
    private function discardBlob(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            $disk = File::storage();

            if (! $disk->exists($path)) {
                return;
            }

            $referenced = File::query()->where('disk_path', $path)->exists()
                || FileVersion::query()->where('disk_path', $path)->exists();

            if ($referenced) {
                return;
            }

            $size = (int) $disk->size($path);
            $disk->delete($path);
            $this->counts['blobs never attached']++;
            $this->freedBytes += $size;
        } catch (Throwable $e) {
            // Without the check nothing is deleted; fsck --orphans finds it.
            report($e);
            $this->counts['errors']++;
        }
    }

    /**
     * Delete a session's thumbnail no file uses.
     *
     * @param  list<string>  $afterRowsGone  sessions whose own reference does not count
     */
    private function discardThumb(?string $path, array $afterRowsGone = []): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            $usedByFile = File::query()->where('thumb_path', $path)->exists();
            $usedBySession = UploadSession::query()
                ->where('thumb_path', $path)
                ->when($afterRowsGone !== [], fn ($q) => $q->whereKeyNot($afterRowsGone))
                ->exists();

            if ($usedByFile || $usedBySession) {
                return;
            }

            $disk = File::thumbStorage();

            if (! $disk->exists($path)) {
                return;
            }

            $size = (int) $disk->size($path);
            $disk->delete($path);
            $this->counts['session thumbnails']++;
            $this->freedBytes += $size;
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
        }
    }

    // ── Scratch directory ───────────────────────────────────────────────────

    /**
     * "{tmp}/uploads/{user}/{session id}.part" without a session row,
     * untouched for a day and not locked.
     */
    private function orphanParts(string $dir, int $staleBefore): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach ($this->subdirectories($dir) as $userDir) {
            if (! ctype_digit(basename($userDir))) {
                continue;
            }

            $candidates = [];

            foreach ($this->filesIn($userDir) as $path) {
                $name = basename($path);

                if (! str_ends_with($name, '.part')) {
                    continue;
                }

                $id = substr($name, 0, -strlen('.part'));

                if ($this->isStale($path, $staleBefore)) {
                    $candidates[$id] = $path;
                }
            }

            foreach (array_chunk($candidates, 500, true) as $chunk) {
                // A part whose session still exists belongs to that
                // session: it expires with it, by the TTL.
                $live = UploadSession::query()
                    ->whereIn('id', array_map('strval', array_keys($chunk)))
                    ->pluck('id')
                    ->map(fn ($id) => strtolower((string) $id))
                    ->flip();

                foreach ($chunk as $id => $path) {
                    if (! $live->has(strtolower((string) $id))) {
                        $this->removeUnlocked($path, $staleBefore, 'orphan part files');
                    }
                }
            }

            $this->removeDirectoryIfEmpty($userDir, $staleBefore);
        }
    }

    /** Scratch files of BlobStore::tmpFile() ("{prefix}-{random}.tmp", directly in the root). */
    private function scratchFiles(string $tmp, int $staleBefore): void
    {
        foreach ($this->filesIn($tmp) as $path) {
            if (preg_match('/\A[A-Za-z0-9_-]+-[A-Za-z0-9]{32}\.tmp\z/', basename($path)) !== 1) {
                continue;
            }

            if ($this->isStale($path, $staleBefore)) {
                $this->removeUnlocked($path, $staleBefore, 'scratch files');
            }
        }
    }

    /**
     * "{root}/{user}/{id}.part" of the first-generation chunked upload:
     * no row tracks them, so age and the lock decide. Directories that end
     * up empty are removed too.
     */
    private function sweepPartTree(string $root, int $staleBefore, bool $legacy = false): void
    {
        if (! is_dir($root) || is_link($root)) {
            return;
        }

        $label = $legacy ? 'legacy chunk files' : 'orphan part files';

        foreach ($this->subdirectories($root) as $userDir) {
            if (! ctype_digit(basename($userDir))) {
                continue;
            }

            foreach ($this->filesIn($userDir) as $path) {
                if (str_ends_with($path, '.part') && $this->isStale($path, $staleBefore)) {
                    $this->removeUnlocked($path, $staleBefore, $label);
                }
            }

            $this->removeDirectoryIfEmpty($userDir, $staleBefore);
        }

        if ($legacy) {
            // Nothing writes to the legacy tree any more.
            $this->removeDirectoryIfEmpty($root, PHP_INT_MAX);
        }
    }

    /**
     * Where the first-generation chunked upload kept its parts before they
     * moved to the scratch directory: "chunks/" on the private disk and on
     * the blob disk (the same directory unless the blob root was moved).
     *
     * @return list<string>
     */
    private function legacyChunkRoots(): array
    {
        $roots = [storage_path('app/private/chunks')];

        try {
            $disk = File::storage();

            if (method_exists($disk, 'path')) {
                $roots[] = rtrim($disk->path(''), '/').'/chunks';
            }
        } catch (Throwable) {
            // Not a local disk: it never held part files.
        }

        try {
            $local = Storage::disk('local');

            if (method_exists($local, 'path')) {
                $roots[] = rtrim($local->path(''), '/').'/chunks';
            }
        } catch (Throwable) {
            // No such disk.
        }

        $unique = [];

        foreach ($roots as $root) {
            $key = realpath($root) ?: $root;
            $unique[$key] = $root;
        }

        // The scratch directory's own "chunks" is swept separately.
        try {
            $current = realpath(app(BlobStore::class)->tmpRoot().'/chunks');

            if ($current !== false) {
                unset($unique[$current]);
            }
        } catch (Throwable) {
            // Not configured.
        }

        return array_values($unique);
    }

    /** Quarantine batches of `tidebox:fsck --delete-orphans` past their keep time. */
    private function expireQuarantine(): void
    {
        try {
            $roots = Fsck::localRoots();
        } catch (Throwable) {
            return;
        }

        foreach ($roots as $storeRoot) {
            $this->expireQuarantineIn($storeRoot.'/'.Fsck::QUARANTINE_DIR);
        }
    }

    private function expireQuarantineIn(string $root): void
    {
        if (! is_dir($root) || is_link($root)) {
            return;
        }

        $cutoff = CarbonImmutable::now()->subDays(Fsck::QUARANTINE_DAYS);

        foreach ($this->subdirectories($root) as $batch) {
            // Only directories this application named, judged by the time
            // in their name (moving a blob in keeps its old times).
            if (preg_match('/\A\d{8}-\d{6}\z/', basename($batch)) !== 1) {
                continue;
            }

            try {
                $stamp = CarbonImmutable::createFromFormat('!Ymd-His', basename($batch), 'UTC');
            } catch (Throwable) {
                continue;
            }

            if (! $stamp instanceof CarbonImmutable || $stamp->greaterThan($cutoff)) {
                continue;
            }

            $bytes = $this->treeSize($batch);

            if ($this->dryRun) {
                $this->counts['quarantine batches']++;
                $this->freedBytes += $bytes;

                continue;
            }

            if ($this->removeTree($batch)) {
                $this->counts['quarantine batches']++;
                $this->freedBytes += $bytes;
            } else {
                $this->counts['errors']++;
                $this->error('Could not remove the quarantine batch '.OutputFormatter::escape($batch).'.');
            }
        }
    }

    // ── File helpers ────────────────────────────────────────────────────────

    /**
     * Delete a file unless someone holds a lock on it or it was touched
     * meanwhile. Counts it under $label.
     */
    private function removeUnlocked(string $path, int $staleBefore, string $label): void
    {
        $size = (int) @filesize($path);

        if ($this->dryRun) {
            $this->counts[$label]++;
            $this->freedBytes += $size;

            return;
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                $this->counts['skipped (in use)']++;

                return;
            }

            // Written to while we were looking: leave it.
            if (! $this->isStale($path, $staleBefore)) {
                return;
            }

            if (@unlink($path)) {
                $this->counts[$label]++;
                $this->freedBytes += $size;
            } else {
                $this->counts['errors']++;
                $this->error('Could not delete '.OutputFormatter::escape($path).'.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Neither the content nor the inode changed since $staleBefore; never a link. */
    private function isStale(string $path, int $staleBefore): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return false;
        }

        return max((int) $stat['mtime'], (int) $stat['ctime']) < $staleBefore;
    }

    private function removeDirectoryIfEmpty(string $dir, int $staleBefore): void
    {
        if ($this->dryRun || is_link($dir) || ! is_dir($dir)) {
            return;
        }

        clearstatcache(true, $dir);

        // A directory that just got its first file may be about to get
        // another; rmdir refuses a non-empty one anyway.
        if ($staleBefore !== PHP_INT_MAX && (int) @filemtime($dir) >= $staleBefore) {
            return;
        }

        $handle = @opendir($dir);

        if ($handle === false) {
            return;
        }

        $empty = true;

        while (($entry = readdir($handle)) !== false) {
            if ($entry !== '.' && $entry !== '..') {
                $empty = false;
                break;
            }
        }

        closedir($handle);

        if ($empty) {
            @rmdir($dir);
        }
    }

    /** @return list<string> */
    private function subdirectories(string $dir): array
    {
        $out = [];

        try {
            foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var \SplFileInfo $entry */
                if ($entry->isDir() && ! $entry->isLink()) {
                    $out[] = $entry->getPathname();
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $out;
    }

    /** @return list<string> regular files directly in $dir */
    private function filesIn(string $dir): array
    {
        $out = [];

        try {
            foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var \SplFileInfo $entry */
                if (! $entry->isLink() && $entry->isFile()) {
                    $out[] = $entry->getPathname();
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $out;
    }

    private function treeSize(string $dir): int
    {
        $bytes = 0;

        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                if (! $entry->isLink() && $entry->isFile()) {
                    $bytes += (int) $entry->getSize();
                }
            }
        } catch (Throwable) {
            // Best effort: only for the report.
        }

        return $bytes;
    }

    /** Delete a directory tree without following links. */
    private function removeTree(string $dir): bool
    {
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                if ($entry->isDir() && ! $entry->isLink()) {
                    @rmdir($entry->getPathname());
                } else {
                    @unlink($entry->getPathname());
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return @rmdir($dir) || ! is_dir($dir);
    }

    private function partPath(BlobStore $blobs, UploadSession $session): ?string
    {
        try {
            // Without creating the directory (uploadDir() would).
            return $blobs->tmpRoot().'/uploads/'.(int) $session->user_id.'/'.$session->id.'.part';
        } catch (Throwable) {
            return null;
        }
    }

    private function countPart(?string $path, string $label): void
    {
        if ($path !== null && is_file($path)) {
            $this->counts[$label]++;
            $this->freedBytes += (int) @filesize($path);
        }
    }

    private function countBlob(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            $disk = File::storage();

            if ($disk->exists($path)
                && ! File::query()->where('disk_path', $path)->exists()
                && ! FileVersion::query()->where('disk_path', $path)->exists()) {
                $this->counts['blobs never attached']++;
                $this->freedBytes += (int) $disk->size($path);
            }
        } catch (Throwable) {
            // Only a report.
        }
    }

    private function countThumb(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            if (! File::query()->where('thumb_path', $path)->exists() && File::thumbStorage()->exists($path)) {
                $this->counts['session thumbnails']++;
                $this->freedBytes += (int) File::thumbStorage()->size($path);
            }
        } catch (Throwable) {
            // Only a report.
        }
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : number_format($value, 1)).' '.$units[$unit];
    }
}
