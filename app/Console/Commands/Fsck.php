<?php

namespace App\Console\Commands;

use App\Exceptions\Files\StoreUnavailable;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\BlobStore;
use App\Services\ThumbnailGenerator;
use App\Support\ExcludingDirectoryIterator;
use App\Support\StoreMutationLock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Verifies the blob store against the database.
 *
 *  - Always (--quick, the default): every blob of a file or a version
 *    exists and has the size the row says. A thumbnail whose file is gone
 *    is unlinked from its row (the nightly backfill makes a new one), and
 *    preview renditions of blobs no row refers to any more are deleted
 *    (permanent deletes are bulk statements without model events).
 *  - --checksums: every blob is read again and compared with its SHA-256.
 *  - --orphans: the user directories of the local blob and thumbnail disks
 *    ("cloudspace/{uid}/...") are walked against every path a row refers
 *    to (files.disk_path, files.thumb_path, file_versions.disk_path,
 *    upload_sessions.blob_path and thumb_path).
 *  - --delete-orphans: orphans older than a day are moved into a
 *    quarantine directory next to the blobs ("fsck-quarantine/{time}/"),
 *    where `tidebox:prune-uploads` deletes them after QUARANTINE_DAYS.
 *    Never scheduled.
 *
 * The age of an orphan is its ctime, not its mtime: a blob adopted by a
 * rename or a hard link keeps the old mtime of its source but gets a fresh
 * ctime. Orphans younger than a day are only counted; they are most
 * likely blobs whose row is being written right now.
 *
 * Deleting orphans takes the store-mutation lock exclusively (writers hold
 * it shared from storing a blob until its row is committed), refuses while
 * an upload session was active in the last day or an import runs, and
 * checks every candidate against the database again under the lock.
 *
 * The result is printed as a table (or JSON with --json) and written to
 * "{tidebox.backup.path}/last-check.json" for the Backups page. Exit
 * code 1 on any missing, mismatched, corrupt or unreadable blob.
 */
class Fsck extends Command
{
    protected $signature = 'tidebox:fsck
        {--quick : Check that every blob exists with the right size (the default)}
        {--checksums : Also read every blob and compare it with its SHA-256 (reads the whole store)}
        {--orphans : Also list files in the store that no row refers to (local disks only)}
        {--delete-orphans : Move orphans older than 24 hours into quarantine (implies --orphans)}
        {--allow-mass-delete : With --delete-orphans: go on even when orphans are a large part of the store}
        {--json : Print the result as JSON}';

    protected $description = 'Verify the blob store: missing, truncated and corrupt blobs, dangling thumbnails, orphans';

    /** Directory, in the root of a local blob disk, that removed orphans are moved to. */
    public const QUARANTINE_DIR = 'fsck-quarantine';

    /** Quarantined orphans are deleted for good after this many days (by tidebox:prune-uploads). */
    public const QUARANTINE_DAYS = 7;

    /** The import holds this cache lock for its whole run. */
    public const IMPORT_LOCK = 'cloudspace:import'; // internal lock name, kept from before the rename

    /** Orphans younger than this (ctime) are never removed. */
    private const ORPHAN_MIN_AGE_HOURS = 24;

    /** Renditions younger than this are never removed (a job may be writing one). */
    private const RENDITION_GRACE_SECONDS = 3600;

    /** How long --delete-orphans waits for running writers. */
    private const LOCK_WAIT_SECONDS = 30;

    /** Problems and orphans listed in the result (the counts are always complete). */
    private const LIST_MAX = 1000;

    /** Rows shown in the console tables. */
    private const SHOW_MAX = 50;

    private const CHUNK = 500;

    private BlobStore $blobs;

    private bool $json = false;

    private ?ProgressBar $bar = null;

    /** @var array<string, int> */
    private array $counts = [
        'files' => 0,
        'versions' => 0,
        'bytes' => 0,
        'missing' => 0,
        'size_mismatch' => 0,
        'corrupt' => 0,
        'unreadable' => 0,
        'invalid_path' => 0,
        'hashed' => 0,
        'unhashed' => 0,
        'changed_meanwhile' => 0,
        'thumbs_checked' => 0,
        'thumbs_missing' => 0,
        'thumbs_unlinked' => 0,
        'renditions_removed' => 0,
        'orphans' => 0,
        'orphan_bytes' => 0,
        'young_unreferenced' => 0,
        'orphans_quarantined' => 0,
        'errors' => 0,
    ];

    /** @var list<array<string, mixed>> */
    private array $problems = [];

    /** @var list<array{root: string, path: string, size: int, ctime: int, mtime: int}> */
    private array $orphans = [];

    /** @var list<string> */
    private array $notes = [];

    private int $walked = 0;

    /** @var array{requested: bool, done: bool, refused: string|null, quarantine: list<string>} */
    private array $deletion = ['requested' => false, 'done' => false, 'refused' => null, 'quarantine' => []];

    public function handle(BlobStore $blobs): int
    {
        $this->blobs = $blobs;
        $this->json = (bool) $this->option('json');

        $checksums = (bool) $this->option('checksums');
        $delete = (bool) $this->option('delete-orphans');
        $orphans = $delete || (bool) $this->option('orphans');
        $this->deletion['requested'] = $delete;

        $started = CarbonImmutable::now();
        $error = $this->storeError();

        if ($error === null) {
            $this->say('Checking the blobs of files and versions'.($checksums ? ' and their checksums' : '').'…');
            $this->checkBlobs($checksums);
            $this->checkRenditions();

            if ($orphans) {
                $this->findOrphans();

                if ($delete) {
                    $this->deleteOrphans();
                }
            }
        }

        $integrity = $this->counts['missing'] + $this->counts['size_mismatch'] + $this->counts['corrupt']
            + $this->counts['unreadable'] + $this->counts['invalid_path'];

        $exit = $error !== null || $integrity > 0 || ($delete && $this->deletion['refused'] !== null)
            ? self::FAILURE
            : self::SUCCESS;

        $result = [
            'version' => 1,
            'ok' => $error === null && $integrity === 0,
            'error' => $error,
            'started_at' => $started->toIso8601String(),
            'finished_at' => CarbonImmutable::now()->toIso8601String(),
            'duration_seconds' => (int) round(CarbonImmutable::now()->diffInSeconds($started, true)),
            'mode' => [
                'quick' => true,
                'checksums' => $checksums,
                'orphans' => $orphans,
                'delete_orphans' => $delete,
            ],
            'store' => $this->storeInfo(),
            'counts' => $this->counts,
            'problems' => $this->problems,
            'problems_truncated' => count($this->problems) < $integrity,
            'orphans' => array_slice($this->orphans, 0, self::LIST_MAX),
            'orphans_truncated' => count($this->orphans) > self::LIST_MAX,
            'deletion' => $this->deletion,
            'notes' => $this->notes,
            'exit_code' => $exit,
        ];

        $this->writeLastCheck($result);

        if ($this->json) {
            $this->output->writeln(
                (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                OutputInterface::OUTPUT_RAW,
            );
        } else {
            $this->report($result);
        }

        return $exit;
    }

    // ── Store ───────────────────────────────────────────────────────────────

    /** Why the store cannot be checked at all, or null. */
    private function storeError(): ?string
    {
        try {
            $this->blobs->assertAvailable();
        } catch (StoreUnavailable) {
            $this->notes[] = 'The store sentinel '.BlobStore::SENTINEL.' is missing from the blob root: the volume is probably not mounted.';

            return 'store_unavailable';
        } catch (Throwable $e) {
            report($e);
            $this->notes[] = 'The blob store cannot be reached: '.$e->getMessage();

            return 'store_unavailable';
        }

        $root = $this->localRoot($this->blobs->disk());

        if ($root !== null && ! is_dir($root)) {
            $this->notes[] = "The blob root {$root} does not exist.";

            return 'store_unavailable';
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function storeInfo(): array
    {
        $blobDisk = $this->blobs->disk();
        $thumbDisk = File::thumbStorage();

        return [
            'disk' => (string) config('tidebox.disk'),
            'root' => $this->localRoot($blobDisk),
            'local' => $this->localRoot($blobDisk) !== null,
            'thumb_root' => $this->localRoot($thumbDisk),
        ];
    }

    /** Absolute root of a local disk without the trailing slash, null for any other disk. */
    private function localRoot(Filesystem $disk): ?string
    {
        if ($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return rtrim($disk->path(''), '/');
        }

        return null;
    }

    /**
     * Roots of the local disks that hold blobs and thumbnails, each once.
     *
     * @return list<string>
     */
    public static function localRoots(): array
    {
        $roots = [];

        foreach ([File::storage(), File::thumbStorage()] as $disk) {
            if ($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
                $root = rtrim($disk->path(''), '/');
                $roots[realpath($root) ?: $root] = $root;
            }
        }

        return array_values($roots);
    }

    // ── Blobs of files and versions ─────────────────────────────────────────

    private function checkBlobs(bool $checksums): void
    {
        $files = File::query()->where('type', 'file')->whereNotNull('disk_path');
        $versions = FileVersion::query();

        $total = (clone $files)->count() + (clone $versions)->count();
        $this->startBar($total);

        $blobDisk = $this->blobs->disk();
        $blobRoot = $this->localRoot($blobDisk);
        $thumbDisk = File::thumbStorage();
        $thumbRoot = $this->localRoot($thumbDisk);

        /** @var list<array{id: string, thumb_path: string}> $danglingThumbs */
        $danglingThumbs = [];

        $files->select(['id', 'user_id', 'name', 'disk_path', 'size', 'sha256', 'thumb_path'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($checksums, $blobDisk, $blobRoot, $thumbDisk, $thumbRoot, &$danglingThumbs): void {
                foreach ($rows as $row) {
                    $this->counts['files']++;
                    $this->checkOne('file', $row, $checksums, $blobDisk, $blobRoot);

                    $thumb = $row->thumb_path;

                    if (is_string($thumb) && $thumb !== '') {
                        $this->counts['thumbs_checked']++;

                        try {
                            if ($this->stat($thumbDisk, $thumbRoot, $thumb) === null) {
                                $this->counts['thumbs_missing']++;
                                $danglingThumbs[] = ['id' => (string) $row->id, 'thumb_path' => $thumb];
                            }
                        } catch (Throwable $e) {
                            report($e);
                            $this->counts['errors']++;
                        }
                    }

                    $this->bar?->advance();
                }
            });

        $versions->select(['id', 'file_id', 'version', 'disk_path', 'size', 'sha256'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($checksums, $blobDisk, $blobRoot): void {
                foreach ($rows as $row) {
                    $this->counts['versions']++;
                    $this->checkOne('version', $row, $checksums, $blobDisk, $blobRoot);
                    $this->bar?->advance();
                }
            });

        $this->finishBar();

        $checked = $this->counts['files'] + $this->counts['versions'];

        if ($checked >= 10 && $this->counts['missing'] === $checked) {
            $this->notes[] = 'Every blob is missing: the storage volume is probably not mounted, or TIDEBOX_ROOT points to the wrong directory.';
        }

        $this->unlinkDanglingThumbs($danglingThumbs);
    }

    /**
     * Check the blob of one file or version row.
     *
     * @param  File|FileVersion  $row
     */
    private function checkOne(string $kind, $row, bool $checksums, Filesystem $disk, ?string $root): void
    {
        $path = (string) $row->disk_path;
        $expected = $row->size === null ? null : (int) $row->size;

        if (! $this->isSafePath($path)) {
            $this->problem($kind, $row, 'invalid_path', $expected, null);

            return;
        }

        try {
            $size = $this->stat($disk, $root, $path);
        } catch (Throwable $e) {
            report($e);
            $this->problem($kind, $row, 'unreadable', $expected, null, $e->getMessage());

            return;
        }

        if ($size === null) {
            $this->problem($kind, $row, 'missing', $expected, null);

            return;
        }

        $this->counts['bytes'] += $size;

        if ($expected !== null && $expected !== $size) {
            $this->problem($kind, $row, 'size_mismatch', $expected, $size);

            return;
        }

        if (! $checksums) {
            return;
        }

        $recorded = is_string($row->sha256) && $row->sha256 !== '' ? strtolower($row->sha256) : null;

        if ($recorded === null) {
            $this->counts['unhashed']++;

            return;
        }

        try {
            $actual = $root !== null
                ? $this->blobs->sha256OfFile($root.'/'.ltrim($path, '/'))
                : $this->hashStream($disk->readStream($path));
        } catch (Throwable $e) {
            report($e);
            $this->problem($kind, $row, 'unreadable', $expected, $size, $e->getMessage());

            return;
        }

        $this->counts['hashed']++;

        if (! hash_equals($recorded, $actual)) {
            $this->problem($kind, $row, 'corrupt', $expected, $size, "sha256 {$actual}, recorded {$recorded}");
        }
    }

    /**
     * Record a problem, unless the row changed while we looked (its content
     * was replaced or it was deleted: then the old blob going away is
     * normal).
     *
     * @param  File|FileVersion  $row
     */
    private function problem(string $kind, $row, string $problem, ?int $expected, ?int $actual, ?string $detail = null): void
    {
        $model = $kind === 'file' ? File::class : FileVersion::class;

        try {
            $still = $model::query()
                ->whereKey($row->id)
                ->where('disk_path', $row->disk_path)
                ->exists();
        } catch (Throwable $e) {
            report($e);
            $still = true;
        }

        if (! $still) {
            $this->counts['changed_meanwhile']++;

            return;
        }

        $this->counts[$problem]++;

        $entry = [
            'kind' => $kind,
            'problem' => $problem,
            'file_id' => $kind === 'file' ? (string) $row->id : (string) $row->file_id,
            'version_id' => $kind === 'version' ? (string) $row->id : null,
            'version' => $kind === 'version' ? (int) $row->version : null,
            'user_id' => $kind === 'file' ? (int) $row->user_id : null,
            'name' => $kind === 'file' ? (string) $row->name : null,
            'path' => (string) $row->disk_path,
            'expected_size' => $expected,
            'actual_size' => $actual,
            'detail' => $detail,
        ];

        if ($kind === 'version') {
            try {
                $file = File::query()->whereKey($row->file_id)->first(['id', 'user_id', 'name']);
                $entry['user_id'] = $file !== null ? (int) $file->user_id : null;
                $entry['name'] = $file?->name;
            } catch (Throwable) {
                // Only for the report.
            }
        }

        if (count($this->problems) < self::LIST_MAX) {
            $this->problems[] = $entry;
        }

        if (! $this->json) {
            $this->bar?->clear();
            $this->line('<fg=red>'.OutputFormatter::escape($this->describeProblem($entry)).'</>');
            $this->bar?->display();
        }
    }

    /**
     * Take thumbnails whose file is gone off their rows, so the backfill
     * makes new ones. Skipped when most thumbnails are missing at once:
     * that is an unmounted or misconfigured thumbnail disk, not damage.
     *
     * @param  list<array{id: string, thumb_path: string}>  $dangling
     */
    private function unlinkDanglingThumbs(array $dangling): void
    {
        if ($dangling === []) {
            return;
        }

        $checked = $this->counts['thumbs_checked'];

        if ($checked >= 20 && count($dangling) * 2 > $checked) {
            $this->notes[] = sprintf(
                '%d of %d thumbnails are missing: the thumbnail disk looks unavailable, so no row was changed.',
                count($dangling),
                $checked,
            );

            return;
        }

        $thumbDisk = File::thumbStorage();
        $thumbRoot = $this->localRoot($thumbDisk);

        foreach ($dangling as $item) {
            try {
                // Still missing, and the row still points at it.
                if ($this->stat($thumbDisk, $thumbRoot, $item['thumb_path']) !== null) {
                    continue;
                }

                $this->counts['thumbs_unlinked'] += File::query()
                    ->whereKey($item['id'])
                    ->where('thumb_path', $item['thumb_path'])
                    ->toBase()
                    ->update(['thumb_path' => null]);
            } catch (Throwable $e) {
                report($e);
                $this->counts['errors']++;
            }
        }
    }

    // ── Preview renditions ──────────────────────────────────────────────────

    /**
     * Delete renditions (and their ".none" markers) of blobs that no file
     * or version refers to any more. A rendition of a blob that a row
     * still refers to stays, even when that blob is missing: it may be the
     * last picture of the content.
     */
    private function checkRenditions(): void
    {
        $disk = File::thumbStorage();
        $cutoff = time() - self::RENDITION_GRACE_SECONDS;

        try {
            if (! $disk->directoryExists('previews')) {
                return;
            }

            $userDirs = $disk->directories('previews');
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->notes[] = 'The preview renditions could not be listed: '.$e->getMessage();

            return;
        }

        foreach ($userDirs as $userDir) {
            $userId = basename($userDir);

            if (! ctype_digit($userId)) {
                continue;
            }

            try {
                $expected = $this->expectedRenditions((int) $userId);

                foreach ($disk->allFiles($userDir) as $path) {
                    $key = match (true) {
                        str_ends_with($path, '.webp') => $path,
                        str_ends_with($path, '.none') => substr($path, 0, -strlen('.none')).'.webp',
                        default => null,
                    };

                    if ($key !== null && isset($expected[$key])) {
                        continue;
                    }

                    if ($disk->lastModified($path) > $cutoff) {
                        continue;
                    }

                    $disk->delete($path);
                    $this->counts['renditions_removed']++;
                }
            } catch (Throwable $e) {
                report($e);
                $this->counts['errors']++;
                $this->notes[] = "Renditions of user {$userId} could not be checked: ".$e->getMessage();
            }
        }
    }

    /** @return array<string, true> rendition paths the user's files and versions may have */
    private function expectedRenditions(int $userId): array
    {
        $expected = [];

        DB::table('files')
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->whereNotNull('disk_path')
            ->select(['id', 'disk_path'])
            ->lazyById(5000)
            ->each(function ($row) use (&$expected, $userId): void {
                $expected[ThumbnailGenerator::renditionPathFor($userId, (string) $row->disk_path)] = true;
            });

        DB::table('file_versions')
            ->join('files', 'files.id', '=', 'file_versions.file_id')
            ->where('files.user_id', $userId)
            ->select(['file_versions.id', 'file_versions.disk_path'])
            ->lazyById(5000, 'file_versions.id', 'id')
            ->each(function ($row) use (&$expected, $userId): void {
                $expected[ThumbnailGenerator::renditionPathFor($userId, (string) $row->disk_path)] = true;
            });

        return $expected;
    }

    // ── Orphans ─────────────────────────────────────────────────────────────

    /** Walk the user directories of the local disks for files no row refers to. */
    private function findOrphans(): void
    {
        $roots = self::localRoots();

        if ($roots === []) {
            $this->notes[] = 'The blob and thumbnail disks are not local: orphans cannot be listed.';

            return;
        }

        $this->say('Looking for orphans…');

        $referenced = $this->referencedPaths();
        $cutoff = time() - self::ORPHAN_MIN_AGE_HOURS * 3600;
        $excluded = $this->excludedDirectories($roots);

        foreach ($roots as $root) {
            $base = $root.'/cloudspace';

            if (! is_dir($base) || is_link($base)) {
                continue;
            }

            try {
                $entries = new RecursiveIteratorIterator(
                    new ExcludingDirectoryIterator($base, $excluded),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                );

                /** @var SplFileInfo $entry */
                foreach ($entries as $entry) {
                    if ($entry->isLink() || ! $entry->isFile()) {
                        continue;
                    }

                    $absolute = $entry->getPathname();
                    $relative = substr($absolute, strlen($root) + 1);
                    $this->walked++;

                    if (isset($referenced[$relative])) {
                        continue;
                    }

                    clearstatcache(true, $absolute);
                    $stat = @lstat($absolute);

                    if ($stat === false) {
                        continue;
                    }

                    if ((int) $stat['ctime'] >= $cutoff) {
                        $this->counts['young_unreferenced']++;

                        continue;
                    }

                    $this->counts['orphans']++;
                    $this->counts['orphan_bytes'] += (int) $stat['size'];
                    $this->orphans[] = [
                        'root' => $root,
                        'path' => $relative,
                        'size' => (int) $stat['size'],
                        'ctime' => (int) $stat['ctime'],
                        'mtime' => (int) $stat['mtime'],
                    ];
                }
            } catch (Throwable $e) {
                report($e);
                $this->counts['errors']++;
                $this->notes[] = "Walking {$base} failed: ".$e->getMessage();
            }
        }
    }

    /**
     * Every path a row refers to, as a set.
     *
     * @return array<string, true>
     */
    private function referencedPaths(): array
    {
        $set = [];

        $add = function (string $table, string $column) use (&$set): void {
            DB::table($table)
                ->whereNotNull($column)
                ->select(['id', $column])
                ->lazyById(5000)
                ->each(function ($row) use (&$set, $column): void {
                    $path = ltrim((string) $row->{$column}, '/');

                    if ($path !== '') {
                        $set[$path] = true;
                    }
                });
        };

        $add('files', 'disk_path');
        $add('files', 'thumb_path');
        $add('file_versions', 'disk_path');
        $add('upload_sessions', 'blob_path');
        $add('upload_sessions', 'thumb_path');

        return $set;
    }

    /**
     * Directories the walk never enters: the scratch directory and the
     * quarantine, should either sit inside a blob root.
     *
     * @param  list<string>  $roots
     * @return list<string> real paths
     */
    private function excludedDirectories(array $roots): array
    {
        $excluded = [];

        try {
            $tmp = realpath($this->blobs->tmpRoot());

            if ($tmp !== false) {
                $excluded[] = $tmp;
            }
        } catch (Throwable) {
            // Not configured.
        }

        foreach ($roots as $root) {
            $quarantine = realpath($root.'/'.self::QUARANTINE_DIR);

            if ($quarantine !== false) {
                $excluded[] = $quarantine;
            }
        }

        return $excluded;
    }

    /**
     * Move the old orphans into quarantine, under every safeguard.
     */
    private function deleteOrphans(): void
    {
        if ($this->counts['orphans'] === 0) {
            $this->deletion['done'] = true;

            return;
        }

        if ($refusal = $this->deletionRefusal()) {
            $this->deletion['refused'] = $refusal;

            return;
        }

        if ($this->counts['orphans'] > 50
            && $this->walked < $this->counts['orphans'] * 10
            && ! $this->option('allow-mass-delete')) {
            $this->deletion['refused'] = 'mass_delete';
            $this->notes[] = sprintf(
                '%d of %d files in the store are orphans. That looks like the wrong database or blob root rather than leftovers; nothing was moved. Check the configuration, then use --allow-mass-delete if it is really meant.',
                $this->counts['orphans'],
                $this->walked,
            );

            return;
        }

        $importLock = Cache::lock(self::IMPORT_LOCK, 6 * 3600);

        if (! $importLock->get()) {
            $this->deletion['refused'] = 'import_running';
            $this->notes[] = 'An import is running; orphans are not removed meanwhile.';

            return;
        }

        $entered = false;

        try {
            StoreMutationLock::exclusive(function () use (&$entered): void {
                $entered = true;

                // Sessions may have started while we walked.
                if ($refusal = $this->deletionRefusal()) {
                    $this->deletion['refused'] = $refusal;

                    return;
                }

                $this->quarantineOrphans();
                $this->deletion['done'] = true;
            }, self::LOCK_WAIT_SECONDS);
        } catch (StoreUnavailable $e) {
            if ($entered) {
                report($e);
                $this->counts['errors']++;
                $this->notes[] = 'Removing orphans stopped: '.$e->getMessage();
            } else {
                $this->deletion['refused'] = 'store_busy';
                $this->notes[] = 'Writers are storing blobs right now (the store-mutation lock is held); orphans were not removed. Try again later.';
            }
        } finally {
            $importLock->release();
        }
    }

    /** Why orphans must not be removed now, or null. */
    private function deletionRefusal(): ?string
    {
        $since = CarbonImmutable::now()->subHours(self::ORPHAN_MIN_AGE_HOURS);

        if (DB::table('upload_sessions')->where('updated_at', '>', $since)->exists()) {
            $this->notes[] = 'An upload session was active in the last 24 hours; orphans are only removed when uploads have been quiet for a day (tidebox:prune-uploads removes old sessions).';

            return 'recent_uploads';
        }

        return null;
    }

    /** Under the exclusive lock: check each orphan once more and move it away. */
    private function quarantineOrphans(): void
    {
        $stamp = CarbonImmutable::now('UTC')->format('Ymd-His');
        $cutoff = time() - self::ORPHAN_MIN_AGE_HOURS * 3600;

        foreach (array_chunk($this->orphans, self::CHUNK) as $chunk) {
            $paths = array_map(fn (array $orphan) => $orphan['path'], $chunk);
            $stillReferenced = $this->referencedAmong($paths);

            foreach ($chunk as $orphan) {
                if (isset($stillReferenced[$orphan['path']])) {
                    continue;
                }

                $source = $orphan['root'].'/'.$orphan['path'];
                clearstatcache(true, $source);
                $stat = @lstat($source);

                // Gone, replaced by something else, or touched meanwhile.
                if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || (int) $stat['ctime'] >= $cutoff) {
                    continue;
                }

                $batch = $orphan['root'].'/'.self::QUARANTINE_DIR.'/'.$stamp;
                $target = $batch.'/'.$orphan['path'];

                if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0750, true) && ! is_dir(dirname($target))) {
                    $this->counts['errors']++;
                    $this->notes[] = 'Cannot create the quarantine directory '.dirname($target).'.';

                    return;
                }

                if (file_exists($target) || ! @rename($source, $target)) {
                    $this->counts['errors']++;

                    continue;
                }

                $this->counts['orphans_quarantined']++;

                if (! in_array($batch, $this->deletion['quarantine'], true)) {
                    $this->deletion['quarantine'][] = $batch;
                }
            }
        }
    }

    /**
     * Which of these paths a row refers to right now.
     *
     * @param  list<string>  $paths
     * @return array<string, true>
     */
    private function referencedAmong(array $paths): array
    {
        $found = [];

        foreach ([['files', 'disk_path'], ['files', 'thumb_path'], ['file_versions', 'disk_path'], ['upload_sessions', 'blob_path'], ['upload_sessions', 'thumb_path']] as [$table, $column]) {
            // Both spellings, should a row carry a leading slash.
            $candidates = array_merge($paths, array_map(fn (string $p) => '/'.$p, $paths));

            foreach (DB::table($table)->whereIn($column, $candidates)->pluck($column) as $path) {
                $found[ltrim((string) $path, '/')] = true;
            }
        }

        return $found;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Size of a file on a disk, null when it does not exist.
     *
     * @throws Throwable when the disk cannot be asked
     */
    private function stat(Filesystem $disk, ?string $root, string $path): ?int
    {
        if ($root !== null) {
            $absolute = $root.'/'.ltrim($path, '/');
            clearstatcache(true, $absolute);
            $stat = @stat($absolute);

            return $stat !== false && ($stat['mode'] & 0170000) === 0100000 ? (int) $stat['size'] : null;
        }

        return $disk->exists($path) ? (int) $disk->size($path) : null;
    }

    private function isSafePath(string $path): bool
    {
        $clean = str_replace('\\', '/', $path);

        return $clean !== '' && ! str_contains($clean, "\0") && ! in_array('..', explode('/', $clean), true);
    }

    /**
     * @param  resource|null  $stream
     */
    private function hashStream($stream): string
    {
        if (! is_resource($stream)) {
            throw new \RuntimeException('The blob cannot be read.');
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    /** @param array<string, mixed> $result */
    private function writeLastCheck(array $result): void
    {
        $dir = rtrim((string) config('tidebox.backup.path'), '/');

        if ($dir === '') {
            return;
        }

        try {
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Cannot create {$dir}.");
            }

            $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            if ($json === false) {
                throw new \RuntimeException('The result cannot be encoded.');
            }

            $tmp = $dir.'/.last-check.json.'.bin2hex(random_bytes(4));

            if (@file_put_contents($tmp, $json."\n") === false) {
                throw new \RuntimeException("Cannot write {$tmp}.");
            }

            @chmod($tmp, 0640);

            if (! @rename($tmp, $dir.'/last-check.json')) {
                @unlink($tmp);

                throw new \RuntimeException("Cannot move the result into {$dir}/last-check.json.");
            }
        } catch (Throwable $e) {
            report($e);
            $this->notes[] = 'last-check.json was not written: '.$e->getMessage();

            if (! $this->json) {
                $this->warn('last-check.json was not written: '.OutputFormatter::escape($e->getMessage()));
            }
        }
    }

    /** @param array<string, mixed> $result */
    private function report(array $result): void
    {
        $c = $this->counts;

        $rows = [
            ['Files checked', number_format($c['files'])],
            ['Versions checked', number_format($c['versions'])],
            ['Bytes in checked blobs', $this->formatBytes($c['bytes'])],
            ['Missing blobs', $c['missing']],
            ['Size mismatches', $c['size_mismatch']],
            ['Unreadable blobs', $c['unreadable']],
            ['Invalid paths', $c['invalid_path']],
        ];

        if ($result['mode']['checksums']) {
            $rows[] = ['Checksums verified', number_format($c['hashed'])];
            $rows[] = ['Corrupt (checksum differs)', $c['corrupt']];
            $rows[] = ['Without a checksum (run tidebox:checksum)', $c['unhashed']];
        }

        $rows[] = ['Changed while checking (ignored)', $c['changed_meanwhile']];
        $rows[] = ['Thumbnails missing / unlinked from their row', $c['thumbs_missing'].' / '.$c['thumbs_unlinked']];
        $rows[] = ['Renditions of deleted content removed', $c['renditions_removed']];

        if ($result['mode']['orphans']) {
            $rows[] = ['Files walked in the store', number_format($this->walked)];
            $rows[] = ['Orphans older than a day', $c['orphans'].' ('.$this->formatBytes($c['orphan_bytes']).')'];
            $rows[] = ['Unreferenced but younger than a day (ignored)', $c['young_unreferenced']];
        }

        if ($result['mode']['delete_orphans']) {
            $rows[] = ['Orphans moved to quarantine', $c['orphans_quarantined']];
        }

        $rows[] = ['Errors', $c['errors']];

        $this->newLine();
        $this->table(['Check', 'Result'], $rows);

        if ($this->problems !== []) {
            $this->newLine();
            $this->error('Problems:');
            $this->table(
                ['Problem', 'File id', 'Name', 'Path', 'Expected', 'Actual'],
                array_map(fn (array $p) => [
                    $p['problem'].($p['kind'] === 'version' ? ' (version '.$p['version'].')' : ''),
                    $p['file_id'],
                    OutputFormatter::escape((string) ($p['name'] ?? '')),
                    OutputFormatter::escape((string) $p['path']),
                    $p['expected_size'] ?? '?',
                    $p['actual_size'] ?? '-',
                ], array_slice($this->problems, 0, self::SHOW_MAX)),
            );

            if (count($this->problems) > self::SHOW_MAX) {
                $this->line('… and more: see --json or last-check.json.');
            }
        }

        if ($this->orphans !== [] && ! $result['mode']['delete_orphans']) {
            $this->newLine();
            $this->line('Orphans (no row refers to them):');
            $this->table(
                ['Path', 'Size', 'Changed (ctime)'],
                array_map(fn (array $o) => [
                    OutputFormatter::escape($o['path']),
                    $this->formatBytes($o['size']),
                    date('Y-m-d H:i', $o['ctime']),
                ], array_slice($this->orphans, 0, self::SHOW_MAX)),
            );

            if (count($this->orphans) > self::SHOW_MAX) {
                $this->line('… and more: see --json or last-check.json.');
            }

            $this->line('To remove them: php artisan tidebox:fsck --delete-orphans (they go to quarantine for '.self::QUARANTINE_DAYS.' days first).');
        }

        foreach ($this->deletion['quarantine'] as $batch) {
            $this->info('Quarantined in '.OutputFormatter::escape($batch).'. To undo, move the files back to the same path below the store root; they are deleted for good after '.self::QUARANTINE_DAYS.' days.');
        }

        foreach ($this->notes as $note) {
            $this->warn(OutputFormatter::escape($note));
        }

        if ($result['error'] !== null) {
            $this->error('The store could not be checked ('.$result['error'].').');
        } elseif ($result['ok']) {
            $this->info('The store is consistent with the database.');
        } else {
            $this->error('The store has problems: see above.');
        }
    }

    /** @param array<string, mixed> $p */
    private function describeProblem(array $p): string
    {
        $what = $p['kind'] === 'version'
            ? 'Version '.$p['version'].' of file '.$p['file_id']
            : 'File '.$p['file_id'];

        $name = $p['name'] !== null ? ' "'.$p['name'].'"' : '';

        return match ($p['problem']) {
            'missing' => "{$what}{$name}: blob missing ({$p['path']})",
            'size_mismatch' => "{$what}{$name}: {$p['actual_size']} bytes on disk, {$p['expected_size']} expected ({$p['path']})",
            'corrupt' => "{$what}{$name}: checksum differs ({$p['path']})",
            'invalid_path' => "{$what}{$name}: invalid blob path ({$p['path']})",
            default => "{$what}{$name}: blob unreadable ({$p['path']}): {$p['detail']}",
        };
    }

    private function say(string $message): void
    {
        if (! $this->json) {
            $this->line($message);
        }
    }

    private function startBar(int $total): void
    {
        if ($this->json || $total === 0 || ! $this->output->isDecorated()) {
            return;
        }

        $this->bar = $this->output->createProgressBar($total);
        $this->bar->start();
    }

    private function finishBar(): void
    {
        if ($this->bar !== null) {
            $this->bar->finish();
            $this->newLine();
            $this->bar = null;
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
