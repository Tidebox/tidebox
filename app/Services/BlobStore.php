<?php

namespace App\Services;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Models\File;
use App\Support\StoredBlob;
use finfo;
use HashContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LogicException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * The one place that puts bytes into the blob store and takes them out.
 *
 * A blob is an immutable file at "cloudspace/{user id}/{2 hex}/{40 random
 * characters}" on the cloudspace disk. Every write gets a new path, so a
 * path identifies one content for ever; blobs written before the shard
 * level existed ("cloudspace/{user id}/{40 random characters}") stay valid.
 *
 * Content is first written to a scratch file under tidebox.tmp_path,
 * hashed on the way, synced to disk and only then moved into the store.
 * A blob returned by this class is complete and durable, but nothing refers
 * to it yet: the caller attaches it to a row, or deletes it.
 *
 * The service keeps no state.
 */
class BlobStore
{
    /** Marker file in the blob root proving that the storage volume is mounted. */
    public const SENTINEL = '.cloudspace-store';

    /** Bytes read, hashed and written per step. */
    private const BLOCK = 1024 * 1024;

    /** How many bytes a stream may write between two measurements of the free disk space. */
    private const DISK_RECHECK = 256 * 1024 * 1024;

    /** What libmagic answers when it has nothing to go on. */
    private const UNKNOWN_TYPES = [
        'application/octet-stream',
        'application/x-empty',
        'inode/x-empty',
        'binary/octet-stream',
    ];

    /** Generic containers: the name says which format is inside. */
    private const CONTAINER_TYPES = [
        'application/zip',
        'application/x-zip',
        'application/x-zip-compressed',
        'application/cdfv2',
        'application/x-ole-storage',
        'application/vnd.ms-office',
    ];

    /** Media containers that hold audio as well as video. */
    private const MEDIA_CONTAINER_TYPES = [
        'video/mp4',
        'application/mp4',
        'application/ogg',
        'video/ogg',
        'video/webm',
        'video/x-matroska',
        'video/3gpp',
        'video/quicktime',
    ];

    /** Types outside text/* that are text all the same. */
    private const TEXT_TYPES = [
        'application/json',
        'application/x-ndjson',
        'application/xml',
        'application/javascript',
        'application/x-javascript',
        'application/ecmascript',
        'application/typescript',
        'application/yaml',
        'application/x-yaml',
        'application/toml',
        'application/sql',
        'application/x-sql',
        'application/x-sh',
        'application/x-shellscript',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-ruby',
        'application/x-perl',
        'application/x-awk',
        'application/x-tex',
        'application/x-srt',
        'application/x-subrip',
        'application/x-wine-extension-ini',
        'application/x-setupscript',
    ];

    /**
     * Extensions whose first entry in the generic table is not the type
     * browsers and the rest of the application expect.
     */
    private const EXTENSION_TYPES = [
        'mkv' => 'video/x-matroska',
        'mp4' => 'video/mp4',
        'avi' => 'video/x-msvideo',
        '3gp' => 'video/3gpp',
        'mts' => 'video/mp2t',
        'm2ts' => 'video/mp2t',
        'ico' => 'image/x-icon',
        'heif' => 'image/heif',
        'psd' => 'image/vnd.adobe.photoshop',
        'gz' => 'application/gzip',
        'jar' => 'application/java-archive',
        'mjs' => 'text/javascript',
        'cjs' => 'text/javascript',
        'rs' => 'text/rust',
        'ics' => 'text/calendar',
        'vcf' => 'text/vcard',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'stl' => 'model/stl',
        'obj' => 'model/obj',
        'jsonl' => 'application/x-ndjson',
        'vue' => 'text/x-vue',
        'svelte' => 'text/x-svelte',
    ];

    /** The filesystem that holds the blobs. */
    public function disk(): Filesystem
    {
        return File::storage();
    }

    /** Whether the blobs are plain files on this machine (rename, fsync and absolute paths work). */
    public function isLocal(): bool
    {
        $disk = $this->disk();

        return $disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter;
    }

    /**
     * Where a blob is on this machine.
     *
     * @throws LogicException when the store is not on a local disk
     * @throws InvalidArgumentException when the path could leave the store
     */
    public function absolutePath(string $path): string
    {
        if (! $this->isLocal()) {
            throw new LogicException('The blob store is not on a local disk; it has no absolute paths.');
        }

        return $this->root().'/'.$this->cleanPath($path);
    }

    /** A path no blob has yet, for a blob of that user. */
    public function newPath(int $userId): string
    {
        return sprintf('cloudspace/%d/%s/%s', $userId, bin2hex(random_bytes(1)), Str::random(40));
    }

    /**
     * The scratch directory (tidebox.tmp_path), without creating it.
     *
     * @throws StorageWriteFailed when it is not configured
     */
    public function tmpRoot(): string
    {
        $root = rtrim((string) config('tidebox.tmp_path'), '/');

        if ($root === '') {
            throw new StorageWriteFailed('tidebox.tmp_path is not configured.');
        }

        return $root;
    }

    /**
     * A new, empty scratch file that only this caller knows about. The
     * caller writes it and either hands it to adoptLocalFile() or unlinks it.
     *
     * @throws StorageWriteFailed
     */
    public function tmpFile(string $prefix = 'blob'): string
    {
        $dir = $this->ensureDirectory($this->tmpRoot());
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', $prefix) ?: 'blob';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = $dir.'/'.$prefix.'-'.Str::random(32).'.tmp';

            // "x" fails when the name exists: never reuse someone's file.
            $handle = @fopen($path, 'xb');

            if ($handle !== false) {
                fclose($handle);

                return $path;
            }
        }

        throw new StorageWriteFailed("Cannot create a scratch file in {$dir}.");
    }

    /**
     * Directory for the part files of that user's resumable uploads.
     *
     * @throws StorageWriteFailed
     */
    public function uploadDir(int $userId): string
    {
        return $this->ensureDirectory($this->tmpRoot().'/uploads/'.$userId);
    }

    /**
     * Directory for the part files of that user's first-generation chunked uploads.
     *
     * @throws StorageWriteFailed
     */
    public function chunkDir(int $userId): string
    {
        return $this->ensureDirectory($this->tmpRoot().'/chunks/'.$userId);
    }

    /**
     * Store everything that can still be read from the stream as a new blob
     * of that user. The stream is read from its current position and is not
     * closed.
     *
     * The bytes are counted while they arrive, so a body of unknown length
     * (chunked transfer, a stream without Content-Length) cannot grow past
     * what may be stored:
     *
     *  - $maxBytes is what the user's quota still allows for this content
     *    (null = no quota applies); one byte more and QuotaExceeded is
     *    thrown;
     *  - the scratch and the blob filesystems keep their reserve
     *    (tidebox.min_free_disk_bytes); the free space is measured before
     *    the first byte and again every few hundred MiB, and one byte past
     *    it throws DiskFull.
     *
     * Either way the copy stops at once and the partial scratch file is
     * deleted: nothing is left behind.
     *
     * @param  resource  $stream
     *
     * @throws QuotaExceeded
     * @throws DiskFull
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     */
    public function putStream($stream, int $userId, ?int $maxBytes = null): StoredBlob
    {
        if (! is_resource($stream)) {
            throw new InvalidArgumentException('putStream() needs a readable stream.');
        }

        $this->assertAvailable();

        $tmp = $this->tmpFile('put');

        try {
            $out = $this->open($tmp, 'wb');

            try {
                $hash = hash_init('sha256');
                $this->pump($stream, $out, $hash, $this->limiter($maxBytes));
                $this->sync($out, $tmp);
            } finally {
                fclose($out);
            }

            return $this->adoptLocalFile($tmp, $userId, hash_final($hash));
        } catch (Throwable $e) {
            @unlink($tmp);

            throw $e;
        }
    }

    /**
     * Store a string as a new blob of that user. $maxBytes and the disk
     * reserve are checked before anything is written (see putStream()).
     *
     * @throws QuotaExceeded
     * @throws DiskFull
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     */
    public function putString(string $contents, int $userId, ?int $maxBytes = null): StoredBlob
    {
        $this->assertAvailable();

        $this->limiter($maxBytes)(strlen($contents));

        $tmp = $this->tmpFile('put');

        try {
            $out = $this->open($tmp, 'wb');

            try {
                $this->write($out, $contents);
                $this->sync($out, $tmp);
            } finally {
                fclose($out);
            }

            return $this->adoptLocalFile($tmp, $userId, hash('sha256', $contents));
        } catch (Throwable $e) {
            @unlink($tmp);

            throw $e;
        }
    }

    /**
     * How many bytes a new blob may have before a filesystem it passes
     * through (the scratch directory, and the blob disk when it is another
     * local filesystem) would drop below the reserve. Null when nothing
     * can be measured (a remote blob disk and an unmeasurable scratch
     * directory).
     *
     * $written bytes of this write are already on the scratch filesystem:
     * they count as room this write has.
     */
    public function writableBytes(int $written = 0): ?int
    {
        $reserve = max(0, (int) config('tidebox.min_free_disk_bytes'));

        try {
            $scratch = $this->existingDirectory($this->tmpRoot());
        } catch (Throwable) {
            $scratch = null;
        }

        $blobRoot = null;

        if ($this->isLocal()) {
            try {
                $blobRoot = $this->existingDirectory($this->root());
            } catch (Throwable) {
                $blobRoot = null;
            }
        }

        $budgets = [];

        if ($scratch !== null && ($free = @disk_free_space($scratch)) !== false) {
            $budgets[] = $written + (int) $free - $reserve;
        }

        if ($blobRoot !== null && ($scratch === null || ! $this->sameDevice($scratch, $blobRoot))
            && ($free = @disk_free_space($blobRoot)) !== false) {
            // Another filesystem: the blob is copied there whole at the end.
            $budgets[] = (int) $free - $reserve;
        }

        return $budgets === [] ? null : max(0, min($budgets));
    }

    /**
     * A check for the running total of a write: QuotaExceeded past
     * $maxBytes, DiskFull past the room the disks have (measured now and
     * again every DISK_RECHECK bytes).
     *
     * @return callable(int): void
     */
    private function limiter(?int $maxBytes): callable
    {
        $budget = $this->writableBytes();
        $nextMeasure = self::DISK_RECHECK;

        return function (int $total) use ($maxBytes, &$budget, &$nextMeasure): void {
            if ($maxBytes !== null && $total > $maxBytes) {
                throw new QuotaExceeded($total);
            }

            if ($total >= $nextMeasure) {
                // Other writers use the disk too: look again now and then.
                $nextMeasure = $total + self::DISK_RECHECK;
                $budget = $this->writableBytes(max(0, $total - self::BLOCK)) ?? $budget;
            }

            if ($budget !== null && $total > $budget) {
                throw new DiskFull;
            }
        };
    }

    /** The directory itself, or its nearest existing parent (on the same filesystem). */
    private function existingDirectory(string $dir): ?string
    {
        $dir = rtrim($dir, '/');

        while ($dir !== '' && ! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return $dir !== '' && is_dir($dir) ? $dir : null;
    }

    /**
     * Move a finished file of this machine into the store as a new blob of
     * that user. On the same filesystem the file itself becomes the blob
     * (a hard link or a rename, no bytes are copied); otherwise it is
     * copied, verified, synced and then removed.
     *
     * The source is gone when this returns. When it throws, the source is
     * still there and nothing was added to the store.
     *
     * $sha256 is the hash of the file when the caller already computed it;
     * when the bytes are copied it is checked against what was really read.
     *
     * $path is the blob path to use, for a caller that has to record where
     * the blob will be before it exists (a resumable upload writes it into
     * its session first, so a crash in between leaves a findable blob). It
     * must come from newPath() for the same user and must not exist yet.
     *
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     */
    public function adoptLocalFile(string $absPath, int $userId, ?string $sha256 = null, ?string $path = null): StoredBlob
    {
        if ($path !== null && preg_match('#\Acloudspace/'.$userId.'/[0-9a-f]{2}/[A-Za-z0-9]{40}\z#', $path) !== 1) {
            throw new InvalidArgumentException('The blob path was not made by newPath() for this user.');
        }

        if ($sha256 !== null) {
            $sha256 = strtolower($sha256);

            if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
                throw new InvalidArgumentException('The given SHA-256 is not 64 hexadecimal characters.');
            }
        }

        $this->assertAvailable();

        clearstatcache(true, $absPath);

        if (is_link($absPath) || ! is_file($absPath)) {
            throw new StorageWriteFailed("Not a regular file: {$absPath}");
        }

        $size = filesize($absPath);

        if ($size === false) {
            throw new StorageWriteFailed("Cannot read the size of {$absPath}");
        }

        $in = $this->open($absPath, 'rb');

        try {
            $path = $this->isLocal()
                ? $this->adoptOnLocalDisk($in, $absPath, $size, $userId, $sha256, $path)
                : $this->adoptOnRemoteDisk($in, $absPath, $size, $userId, $sha256, $path);
        } finally {
            is_resource($in) && fclose($in);
        }

        // The blob is complete and synced; a source that cannot be removed
        // is only clutter in the scratch directory.
        if (file_exists($absPath) && ! @unlink($absPath)) {
            report(new StorageWriteFailed("Stored as {$path}, but the source {$absPath} could not be removed."));
        }

        return new StoredBlob($path, $size, $sha256);
    }

    /**
     * Delete blobs. Missing ones are fine; a failure is reported and
     * skipped, because a leftover blob costs only disk space.
     *
     * The caller is responsible for the paths no longer being referenced
     * by any row.
     */
    public function delete(?string ...$paths): void
    {
        $disk = $this->disk();

        foreach (array_unique(array_filter($paths, fn (?string $path) => $path !== null && $path !== '')) as $path) {
            try {
                $disk->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Lower-case hex SHA-256 of a file of this machine.
     *
     * @throws StorageWriteFailed
     */
    public function sha256OfFile(string $absPath): string
    {
        $in = $this->open($absPath, 'rb');

        try {
            return $this->hashStream($in, $absPath);
        } finally {
            fclose($in);
        }
    }

    /**
     * The media type to store for a file, from its first bytes, its name
     * and what the client said, in that order of trust:
     *
     *  - a recognisable binary format wins over the name ("holiday.txt"
     *    that is a JPEG is image/jpeg);
     *  - for generic containers the name decides (a zip named "a.docx" is a
     *    Word document), as it does between audio and video in one container;
     *  - text is typed by its extension, because sniffing text guesses
     *    ("notes.md" is text/markdown, not C source);
     *  - the client's type is used only when nothing else is known.
     *
     * Never empty; "application/octet-stream" when nothing is known.
     */
    public function detectMime(string $absPath, string $name, ?string $clientMime = null): string
    {
        $magic = $this->sniff($absPath);
        $client = $this->cleanMime($clientMime);

        if ($client !== null && in_array($client, self::UNKNOWN_TYPES, true)) {
            $client = null;
        }

        $extension = $this->extensionOf($name);
        $textual = $magic !== null && $this->isTextual($magic);
        // An empty file is as much text as anything else.
        $empty = $magic === 'application/x-empty' || $magic === 'inode/x-empty';
        $byName = $this->typeOfExtension($extension, $textual || $empty);

        if ($magic === null || in_array($magic, self::UNKNOWN_TYPES, true)) {
            return $byName ?? $client ?? 'application/octet-stream';
        }

        if ($textual) {
            if ($byName === null) {
                return $magic;
            }

            if ($this->isTextual($byName)) {
                return $byName;
            }

            // The name claims a binary format but the content is text.
            // "text/plain" and "text/x-…" are guesses; anything else
            // (text/rtf, text/html, text/calendar) was really recognised.
            return $magic === 'text/plain' || str_starts_with($magic, 'text/x-') ? 'text/plain' : $magic;
        }

        if (in_array($magic, self::CONTAINER_TYPES, true)) {
            return $byName !== null && preg_match('#\A(text|image|audio|video)/#', $byName) !== 1 ? $byName : $magic;
        }

        if (in_array($magic, self::MEDIA_CONTAINER_TYPES, true)) {
            return $byName !== null && preg_match('#\A(audio|video)/#', $byName) === 1 ? $byName : $magic;
        }

        return $magic;
    }

    /**
     * Refuse to go on when the storage volume is not there.
     *
     * With tidebox.require_store_sentinel the blob root must contain the
     * marker file ".cloudspace-store". An unmounted volume leaves an empty
     * mount point behind; without this check uploads would silently land on
     * the system disk and disappear from view when the volume comes back.
     *
     * @throws StoreUnavailable
     */
    public function assertAvailable(): void
    {
        if (! config('tidebox.require_store_sentinel')) {
            return;
        }

        try {
            $present = $this->isLocal()
                ? is_file($this->root().'/'.self::SENTINEL)
                : $this->disk()->exists(self::SENTINEL);
        } catch (Throwable $e) {
            throw new StoreUnavailable(previous: $e);
        }

        if (! $present) {
            throw new StoreUnavailable;
        }
    }

    /**
     * @param  resource  $in
     */
    private function adoptOnLocalDisk($in, string $absPath, int $size, int $userId, ?string &$sha256, ?string $wanted = null): string
    {
        [$path, $target] = $this->reserve($userId, $wanted);

        if ($this->linkOrRename($in, $absPath, $target, $sha256)) {
            // PHP creates upload temp files readable by their owner only;
            // blobs get the same mode as the ones the disk driver writes.
            @chmod($target, 0666 & ~umask());
            $this->syncDirectory(dirname($target));

            return $path;
        }

        // Another filesystem: copy, verify, sync. The source is removed by
        // the caller only after this succeeded.
        try {
            $out = $this->open($target, 'xb');

            try {
                $hash = hash_init('sha256');
                $copied = $this->pump($in, $out, $hash);
                $this->sync($out, $target);
            } finally {
                fclose($out);
            }

            $actual = hash_final($hash);

            if ($copied !== $size) {
                throw new StorageWriteFailed("Copied {$copied} of {$size} bytes of {$absPath}.");
            }

            if ($sha256 !== null && ! hash_equals($sha256, $actual)) {
                throw new StorageWriteFailed("The copy of {$absPath} does not match its checksum.");
            }
        } catch (Throwable $e) {
            @unlink($target);

            throw $e;
        }

        $sha256 = $actual;
        $this->syncDirectory(dirname($target));

        return $path;
    }

    /**
     * Give the file its blob name without copying a byte. False when that
     * is not possible (another filesystem): the caller copies instead.
     *
     * A hard link is tried first because it either works or fails: PHP's
     * rename() answers a cross-filesystem move by quietly copying, without
     * syncing. The caller removes the source name afterwards.
     *
     * @param  resource  $in
     */
    private function linkOrRename($in, string $absPath, string $target, ?string &$sha256): bool
    {
        if (! $this->sameDevice($absPath, dirname($target))) {
            return false;
        }

        $sha256 ??= $this->hashStream($in, $absPath);

        // The bytes must be on the disk before the name that makes them a
        // blob exists.
        $this->sync($in, $absPath);

        error_clear_last();

        if (@link($absPath, $target)) {
            return true;
        }

        // Same device number, yet not one filesystem (a bind mount or a
        // subvolume): only a copy gets the bytes across.
        $crossDevice = stripos((string) (error_get_last()['message'] ?? ''), 'cross-device') !== false;

        // No hard links here (some filesystems, or a source owned by
        // someone else): a rename within one filesystem is just as good.
        if (! $crossDevice && ! file_exists($target) && @rename($absPath, $target)) {
            return true;
        }

        if (! rewind($in)) {
            throw new StorageWriteFailed("Cannot rewind {$absPath}.");
        }

        return false;
    }

    /**
     * @param  resource  $in
     */
    private function adoptOnRemoteDisk($in, string $absPath, int $size, int $userId, ?string &$sha256, ?string $wanted = null): string
    {
        if ($sha256 === null) {
            $sha256 = $this->hashStream($in, $absPath);

            if (! rewind($in)) {
                throw new StorageWriteFailed("Cannot rewind {$absPath}.");
            }
        }

        $path = $wanted ?? $this->newPath($userId);
        $disk = $this->disk();

        if ($wanted !== null && $disk->exists($path)) {
            throw new StorageWriteFailed("The blob path {$path} is already taken.");
        }

        try {
            // The disk throws on failure when configured with "throw"; a
            // false return is the other way a driver says no.
            if ($disk->writeStream($path, $in) === false) {
                throw new StorageWriteFailed("The disk refused to store {$absPath}.");
            }

            if ((int) $disk->size($path) !== $size) {
                throw new StorageWriteFailed("The stored copy of {$absPath} has the wrong size.");
            }
        } catch (Throwable $e) {
            $this->delete($path);

            throw $e instanceof StorageWriteFailed ? $e : new StorageWriteFailed("Cannot store {$absPath}: {$e->getMessage()}", $e);
        }

        return $path;
    }

    /**
     * A free blob path on the local disk with its shard directory in place:
     * $wanted when given (and still free), otherwise a new one.
     *
     * @return array{0: string, 1: string} the disk path and its absolute form
     */
    private function reserve(int $userId, ?string $wanted = null): array
    {
        for ($attempt = 0; $attempt < ($wanted === null ? 5 : 1); $attempt++) {
            $path = $wanted ?? $this->newPath($userId);
            $target = $this->root().'/'.$path;

            try {
                // Through the disk, so the directory gets the permissions
                // the disk is configured with.
                $this->disk()->makeDirectory(dirname($path));
            } catch (Throwable $e) {
                throw new StorageWriteFailed('Cannot create the directory '.dirname($target).'.', $e);
            }

            if (! is_dir(dirname($target))) {
                throw new StorageWriteFailed('Cannot create the directory '.dirname($target).'.');
            }

            clearstatcache(true, $target);

            if (! file_exists($target) && ! is_link($target)) {
                return [$path, $target];
            }
        }

        throw new StorageWriteFailed($wanted === null ? 'Cannot find a free blob path.' : "The blob path {$wanted} is already taken.");
    }

    /** Absolute root of the local blob disk, without a trailing slash. */
    private function root(): string
    {
        return rtrim($this->disk()->path(''), '/');
    }

    private function cleanPath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '' || str_contains($path, "\0") || in_array('..', explode('/', $path), true)) {
            throw new InvalidArgumentException('Not a path inside the blob store.');
        }

        return $path;
    }

    /** Whether both are on one device, so that no copy is needed. */
    protected function sameDevice(string $file, string $directory): bool
    {
        $a = @stat($file);
        $b = @stat($directory);

        return $a !== false && $b !== false && $a['dev'] === $b['dev'];
    }

    private function ensureDirectory(string $dir): string
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new StorageWriteFailed("Cannot create the directory {$dir}.");
        }

        return $dir;
    }

    /**
     * @return resource
     */
    private function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);

        if ($handle === false) {
            throw new StorageWriteFailed("Cannot open {$path} ({$mode}).");
        }

        return $handle;
    }

    /**
     * Copy the rest of $in to $out in blocks, hashing what passes through.
     * Returns the number of bytes copied. $check sees the running total
     * before each block is written and stops the copy by throwing.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @param  (callable(int): void)|null  $check
     */
    private function pump($in, $out, ?HashContext $hash = null, ?callable $check = null): int
    {
        $total = 0;
        $idle = 0;

        while (true) {
            $block = fread($in, self::BLOCK);

            if ($block === false) {
                throw new StorageWriteFailed('Reading the source failed.');
            }

            if ($block === '') {
                if (feof($in)) {
                    break;
                }

                // Nothing arrived but the source is not finished (a slow
                // or timed-out network stream). Storing what we have would
                // silently truncate the file.
                if ((stream_get_meta_data($in)['timed_out'] ?? false) || ++$idle > 50) {
                    throw new StorageWriteFailed('The source stopped before its end.');
                }

                usleep(100_000);

                continue;
            }

            $idle = 0;

            if ($check !== null) {
                $check($total + strlen($block));
            }

            if ($hash !== null) {
                hash_update($hash, $block);
            }

            $this->write($out, $block);
            $total += strlen($block);
        }

        return $total;
    }

    /**
     * Write all of $data; a short write is retried, a failed one throws.
     *
     * @param  resource  $out
     */
    private function write($out, string $data): void
    {
        $length = strlen($data);
        $offset = 0;

        while ($offset < $length) {
            $written = @fwrite($out, $offset === 0 ? $data : substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new StorageWriteFailed('Writing failed (is the disk full?).');
            }

            $offset += $written;
        }
    }

    /**
     * Flush PHP's buffer and ask the kernel to put the file on the disk.
     *
     * @param  resource  $handle
     */
    private function sync($handle, string $path): void
    {
        if (fflush($handle) && (fsync($handle) || $this->syncOnWindows($path))) {
            return;
        }

        throw new StorageWriteFailed("Cannot sync {$path} to disk.");
    }

    /**
     * Windows only (local development, docs: CLAUDE.md "Option B"): its
     * fsync (_commit) refuses a handle opened for reading, which Linux
     * accepts. The file is reopened for writing, without changing a byte,
     * just to flush it. Never used on Linux.
     */
    private function syncOnWindows(string $path): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }

        $writable = @fopen($path, 'r+b');

        if ($writable === false) {
            return false;
        }

        $synced = fsync($writable);
        fclose($writable);

        return $synced;
    }

    /** Make a new directory entry durable. Best effort: not every filesystem allows it. */
    private function syncDirectory(string $dir): void
    {
        $handle = @fopen($dir, 'r');

        if ($handle !== false) {
            @fsync($handle);
            fclose($handle);
        }
    }

    /**
     * @param  resource  $in
     */
    private function hashStream($in, string $path): string
    {
        $hash = hash_init('sha256');

        while (! feof($in)) {
            $block = fread($in, self::BLOCK);

            if ($block === false) {
                throw new StorageWriteFailed("Reading {$path} failed.");
            }

            hash_update($hash, $block);
        }

        return hash_final($hash);
    }

    /** The type libmagic reads from the first bytes, or null when it cannot tell. */
    private function sniff(string $absPath): ?string
    {
        if (! class_exists(finfo::class) || ! is_file($absPath)) {
            return null;
        }

        try {
            $type = @(new finfo(FILEINFO_MIME_TYPE))->file($absPath);
        } catch (Throwable) {
            return null;
        }

        return $this->cleanMime(is_string($type) ? $type : null);
    }

    /** A syntactically valid, lower-case "type/subtype" without parameters, or null. */
    private function cleanMime(?string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime, 2)[0]));

        if ($mime === '' || strlen($mime) > 127) {
            return null;
        }

        return preg_match('#\A[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*\z#', $mime) === 1 ? $mime : null;
    }

    /** Lower-case extension; "" for none and for dot files such as ".gitignore". */
    private function extensionOf(string $name): string
    {
        $dot = strrpos($name, '.');

        if ($dot === false || $dot === 0 || $dot === strlen($name) - 1) {
            return '';
        }

        $extension = strtolower(substr($name, $dot + 1));

        return preg_match('/\A[a-z0-9_+-]{1,16}\z/', $extension) === 1 ? $extension : '';
    }

    private function typeOfExtension(string $extension, bool $contentIsText): ?string
    {
        if ($extension === '') {
            return null;
        }

        // ".ts" is TypeScript source and MPEG transport stream video.
        if ($extension === 'ts') {
            return $contentIsText ? 'application/typescript' : 'video/mp2t';
        }

        if (isset(self::EXTENSION_TYPES[$extension])) {
            return self::EXTENSION_TYPES[$extension];
        }

        return $this->cleanMime(MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null);
    }

    private function isTextual(string $mime): bool
    {
        return str_starts_with($mime, 'text/')
            || str_starts_with($mime, 'message/')
            || str_ends_with($mime, '+xml')
            || str_ends_with($mime, '+json')
            || in_array($mime, self::TEXT_TYPES, true);
    }
}
