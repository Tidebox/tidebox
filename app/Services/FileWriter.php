<?php

namespace App\Services;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Models\File;
use App\Models\User;
use App\Support\FileName;
use App\Support\QuotaGuard;
use App\Support\StoredBlob;
use App\Support\StoreMutationLock;
use App\Support\UniqueName;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The one way content becomes a file: browser uploads, the editor, WebDAV,
 * the importer and public uploads all end here.
 *
 * Content arrives as a finished blob (store), as a stream that is stored
 * first (writeStream), or as new content for a known file (overwrite). What
 * happens when the name is taken is the caller's explicit choice (see
 * WriteOptions). Every path re-validates the folder and the name, checks
 * the quota, and runs the statements that can hit the unique-name index
 * inside FileTree::guarded().
 *
 * Who owns the new blob:
 *  - on success it belongs to the file, except for the outcomes "skipped"
 *    and "unchanged", where it is deleted (and so is the thumbnail that
 *    came with it);
 *  - when store() or overwrite() with a StoredBlob throw, the blob and the
 *    thumbnail are still the caller's (an upload keeps them for a retry);
 *  - when writeStream() or overwrite() with a stream throw, the blob they
 *    made themselves is already deleted.
 *
 * Writers hold the shared store-mutation lock from the moment a blob is
 * in the store until its row is committed.
 *
 * Quota and disk space (see QuotaGuard and BlobStore::putStream()):
 *  - a stream is cut off as soon as it holds more than the quota still
 *    allows or than the disks can take above their reserve, whether or not
 *    its length was announced (QuotaExceeded / DiskFull, nothing kept);
 *  - the last quota check and the row that consumes the space run under
 *    the user's quota lock, with the usage counted from the rows, so two
 *    concurrent writes can never both slip under the quota.
 */
class FileWriter
{
    /** How often a name taken by a concurrent write is looked at again. */
    private const ATTEMPTS = 5;

    public function __construct(private FileTree $tree, private BlobStore $blobs) {}

    /**
     * Put a blob that is already in the store into a folder (null = root).
     *
     * @throws InvalidFileName
     * @throws InvalidParent
     * @throws NameConflict policy fail, or replace over a folder ("type_conflict")
     * @throws QuotaExceeded
     */
    public function store(User|int $user, ?string $parentId, string $name, StoredBlob $blob, WriteOptions $options = new WriteOptions): WriteResult
    {
        $userId = $this->userId($user);

        return StoreMutationLock::shared(fn () => $this->attach($userId, $parentId, $name, $blob, $options));
    }

    /**
     * Store everything the stream still holds as a file in a folder. When
     * $options->expectedSize is set and the stream held another number of
     * bytes, nothing is kept and IncompleteUpload is thrown.
     *
     * @param  resource  $stream
     *
     * @throws InvalidFileName
     * @throws InvalidParent
     * @throws NameConflict
     * @throws QuotaExceeded
     * @throws DiskFull
     * @throws IncompleteUpload
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     */
    public function writeStream(User|int $user, ?string $parentId, string $name, $stream, WriteOptions $options = new WriteOptions): WriteResult
    {
        $userId = $this->userId($user);

        // Refuse before reading a byte what can be refused already.
        $name = FileName::clean($name);
        $parent = $this->tree->resolveFolder($parentId, $userId);
        $parentId = $parent?->id;

        $existing = $this->tree->liveChild($userId, $parentId, $name);

        if ($existing !== null && $options->onConflict === WriteOptions::FAIL) {
            throw new NameConflict;
        }

        if ($existing !== null && $options->onConflict === WriteOptions::REPLACE && $existing->type !== 'file') {
            throw new NameConflict('type_conflict');
        }

        // Nothing to store: the stream is not even read.
        if ($existing !== null && $options->onConflict === WriteOptions::SKIP) {
            DB::afterCommit(fn () => $this->discardThumb($options->thumbPath));

            return new WriteResult($existing, WriteResult::SKIPPED);
        }

        if ($options->expectedSize !== null) {
            $this->assertQuota($userId, $this->quotaDelta($existing, $options->expectedSize, $options));
        }

        $replacing = $existing !== null && $options->onConflict === WriteOptions::REPLACE ? $existing : null;
        $allowance = $this->allowance($userId, $replacing, $options->coalesce);

        return StoreMutationLock::shared(function () use ($userId, $parentId, $name, $stream, $options, $allowance) {
            $blob = $this->blobs->putStream($stream, $userId, $allowance);

            try {
                if ($options->expectedSize !== null && $blob->size !== $options->expectedSize) {
                    throw new IncompleteUpload($options->expectedSize, $blob->size);
                }

                return $this->attach($userId, $parentId, $name, $blob, $options);
            } catch (Throwable $e) {
                File::discardUnreferencedBlobs([$blob->path]);

                throw $e;
            }
        });
    }

    /**
     * New content for an existing live file, whatever its name. The old
     * content becomes a version (see File::replaceContents()); identical
     * content is "unchanged". $options->onConflict is not used.
     *
     * @param  resource|StoredBlob  $source
     *
     * @throws InvalidSource when the file is a folder, in the trash or gone
     * @throws QuotaExceeded
     * @throws DiskFull
     * @throws IncompleteUpload
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     */
    public function overwrite(File $file, $source, WriteOptions $options = new WriteOptions): WriteResult
    {
        if ($file->type !== 'file' || $file->is_trashed) {
            throw new InvalidSource;
        }

        if (! is_resource($source) && ! $source instanceof StoredBlob) {
            throw new InvalidArgumentException('overwrite() needs a stream or a StoredBlob.');
        }

        $userId = (int) $file->user_id;

        if (is_resource($source) && $options->expectedSize !== null) {
            $this->assertQuota($userId, $file->quotaDeltaForReplace($options->expectedSize, $options->coalesce));
        }

        $allowance = is_resource($source) ? $this->allowance($userId, $file, $options->coalesce) : null;

        return StoreMutationLock::shared(function () use ($file, $source, $options, $userId, $allowance) {
            $owned = is_resource($source);
            $blob = $owned ? $this->blobs->putStream($source, $userId, $allowance) : $source;

            try {
                if ($owned && $options->expectedSize !== null && $blob->size !== $options->expectedSize) {
                    throw new IncompleteUpload($options->expectedSize, $blob->size);
                }

                $sha256 = $this->sha256Of($blob);
                $mime = $options->mime ?? $blob->mime ?? $this->mimeOf($blob, (string) $file->name);

                $result = $this->replaceInto($file, $blob, $sha256, $mime, $options->modifiedAt ?? now(), $options, false);

                if ($result === null) {
                    // Trashed or deleted while the bytes arrived.
                    throw new InvalidSource;
                }

                File::flushUsage($userId);

                return $result;
            } catch (Throwable $e) {
                if ($owned) {
                    File::discardUnreferencedBlobs([$blob->path]);
                }

                throw $e;
            }
        });
    }

    /**
     * How many bytes the user's usage grows when $size bytes are written
     * with these options and $existing is the live item with that name.
     */
    public function quotaDelta(?File $existing, int $size, WriteOptions $options): int
    {
        if ($existing === null) {
            return $size;
        }

        return match ($options->onConflict) {
            WriteOptions::SKIP, WriteOptions::FAIL => 0,
            WriteOptions::REPLACE => $existing->type === 'file'
                ? $existing->quotaDeltaForReplace($size, $options->coalesce)
                : 0,
            default => $size,
        };
    }

    /**
     * The early check, from the cached usage: refuses what cannot fit
     * before a byte is read. The binding check is made again under the
     * quota lock when the row is written.
     *
     * $reservedOwn / $reservedAll: bytes promised to open upload sessions
     * of this account / of every account (see QuotaGuard::assert()).
     *
     * @throws QuotaExceeded
     */
    public function assertQuota(int $userId, int $deltaBytes, int $reservedOwn = 0, int $reservedAll = 0): void
    {
        QuotaGuard::assertCached($userId, $deltaBytes, $reservedOwn, $reservedAll);
    }

    /**
     * How many bytes new content may have under the quota: what is left
     * of it, plus the size of the content it replaces when that content is
     * discarded instead of kept as a version. Null without a quota.
     */
    public function allowance(int $userId, ?File $replacing, bool $coalesce): ?int
    {
        $left = QuotaGuard::remaining($userId);

        if ($left === null) {
            return null;
        }

        if ($replacing !== null && $replacing->type === 'file' && ! $replacing->keepsVersionOnReplace($coalesce)) {
            $left += max(0, (int) $replacing->size);
        }

        return $left;
    }

    /**
     * The common part of store() and writeStream(): the blob is in the
     * store and the caller holds the store-mutation lock.
     */
    private function attach(int $userId, ?string $parentId, string $name, StoredBlob $blob, WriteOptions $options): WriteResult
    {
        $name = FileName::clean($name);
        $parent = $this->tree->resolveFolder($parentId, $userId);
        $parentId = $parent?->id;

        $sha256 = $this->sha256Of($blob);
        $mime = $options->mime ?? $blob->mime ?? $this->mimeOf($blob, $name);
        $modifiedAt = $options->modifiedAt ?? now();

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $existing = $this->tree->liveChild($userId, $parentId, $name);

            if ($existing === null) {
                try {
                    $file = $this->create($userId, $parentId, $name, $blob, $sha256, $mime, $modifiedAt, $options);
                } catch (NameConflict) {
                    // Someone else took the name between the look-up and the
                    // INSERT: look again and apply the policy to what is there.
                    continue;
                }

                File::flushUsage($userId);

                return new WriteResult($file, WriteResult::CREATED);
            }

            switch ($options->onConflict) {
                case WriteOptions::SKIP:
                    $this->discardNew($blob, $options->thumbPath);

                    return new WriteResult($existing, WriteResult::SKIPPED);

                case WriteOptions::FAIL:
                    throw new NameConflict;
                case WriteOptions::REPLACE:
                    if ($existing->type !== 'file') {
                        throw new NameConflict('type_conflict');
                    }

                    $result = $this->replaceInto($existing, $blob, $sha256, $mime, $modifiedAt, $options, true);

                    if ($result === null) {
                        // Renamed, moved or trashed in the meantime.
                        continue 2;
                    }

                    File::flushUsage($userId);

                    return $result;

                case WriteOptions::KEEP_BOTH:
                    $free = UniqueName::inFolder($userId, $parentId, $name);

                    try {
                        $file = $this->create($userId, $parentId, $free, $blob, $sha256, $mime, $modifiedAt, $options);
                    } catch (NameConflict) {
                        continue 2;
                    }

                    File::flushUsage($userId);

                    return new WriteResult($file, $free === $name ? WriteResult::CREATED : WriteResult::RENAMED);
            }
        }

        throw new NameConflict;
    }

    /**
     * A new file row, in its own guarded transaction, after the final quota
     * check under the user's quota lock.
     *
     * @throws NameConflict when the name was taken concurrently
     * @throws QuotaExceeded
     */
    private function create(
        int $userId,
        ?string $parentId,
        string $name,
        StoredBlob $blob,
        ?string $sha256,
        string $mime,
        CarbonInterface $modifiedAt,
        WriteOptions $options,
    ): File {
        return QuotaGuard::run($userId, function () use ($userId, $parentId, $name, $blob, $sha256, $mime, $modifiedAt, $options): File {
            QuotaGuard::assert($userId, $blob->size);

            return $this->tree->guarded(fn () => File::create([
                'user_id' => $userId,
                'parent_id' => $parentId,
                'name' => $name,
                'type' => 'file',
                'mime_type' => $mime,
                'size' => $blob->size,
                'disk_path' => $blob->path,
                'thumb_path' => $options->thumbPath,
                'sha256' => $sha256,
                'modified_at' => $modifiedAt,
                'coalescable' => $options->coalesce,
                'is_trashed' => false,
                ...($options->takenAt === null ? [] : ['taken_at' => $options->takenAt]),
            ]));
        });
    }

    /**
     * Make the blob the content of $existing. Null when the row is no
     * longer a live file (in that place, when $samePlace): the caller looks
     * again.
     *
     * @throws QuotaExceeded
     */
    private function replaceInto(
        File $existing,
        StoredBlob $blob,
        ?string $sha256,
        string $mime,
        CarbonInterface $modifiedAt,
        WriteOptions $options,
        bool $samePlace,
    ): ?WriteResult {
        $unchanged = $sha256 !== null
            && $existing->sha256 !== null
            && hash_equals(strtolower((string) $existing->sha256), $sha256)
            && (int) $existing->size === $blob->size
            && (string) $existing->disk_path !== '';

        if (! $unchanged) {
            // Early and cheap; the binding check follows under the lock.
            $this->assertQuota((int) $existing->user_id, $existing->quotaDeltaForReplace($blob->size, $options->coalesce));
        }

        $file = DB::transaction(function () use ($existing, $blob, $sha256, $mime, $modifiedAt, $options, $samePlace, $unchanged) {
            // The user row before the file row: the order every writer
            // keeps. Unchanged content adds no bytes: no quota lock.
            if (! $unchanged) {
                QuotaGuard::lock((int) $existing->user_id);
            }

            /** @var File|null $row */
            $row = File::query()->whereKey($existing->getKey())->lockForUpdate()->first();

            if ($row === null || $row->is_trashed || $row->type !== 'file') {
                return null;
            }

            if ($samePlace && ($row->parent_id !== $existing->parent_id || $row->name !== $existing->name)) {
                return null;
            }

            if ($unchanged) {
                $changes = ['modified_at' => $modifiedAt];

                // A thumbnail is welcome when the file has none yet.
                if ($row->thumb_path === null && $options->thumbPath !== null) {
                    $changes['thumb_path'] = $options->thumbPath;
                }

                $row->forceFill($changes)->save();

                return $row;
            }

            QuotaGuard::assert((int) $row->user_id, $row->quotaDeltaForReplace($blob->size, $options->coalesce));

            $row->replaceContents($blob->path, $blob->size, $mime, $options->thumbPath, $sha256, $modifiedAt, $options->coalesce);

            return $row;
        });

        if ($file === null) {
            return null;
        }

        $existing->setRawAttributes($file->getAttributes(), true);

        if ($unchanged) {
            $keptThumb = $file->thumb_path === $options->thumbPath ? null : $options->thumbPath;
            $this->discardNew($blob, $keptThumb);

            return new WriteResult($existing, WriteResult::UNCHANGED);
        }

        return new WriteResult($existing, WriteResult::REPLACED);
    }

    /**
     * Throw away a blob (and thumbnail) that no row took, once the
     * surrounding transaction has committed. Never deletes something a row
     * refers to.
     */
    private function discardNew(StoredBlob $blob, ?string $thumbPath): void
    {
        DB::afterCommit(function () use ($blob, $thumbPath) {
            File::discardUnreferencedBlobs([$blob->path]);
            $this->discardThumb($thumbPath);
        });
    }

    /** Delete a thumbnail that no file refers to. */
    private function discardThumb(?string $thumbPath): void
    {
        if ($thumbPath === null || $thumbPath === '') {
            return;
        }

        try {
            if (! File::query()->where('thumb_path', $thumbPath)->exists()) {
                File::thumbStorage()->delete($thumbPath);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The SHA-256 of a blob: as handed over, or read from a local disk. */
    private function sha256Of(StoredBlob $blob): ?string
    {
        if ($blob->sha256 !== null) {
            return strtolower($blob->sha256);
        }

        if (! $this->blobs->isLocal()) {
            return null;
        }

        return $this->blobs->sha256OfFile($this->blobs->absolutePath($blob->path));
    }

    private function mimeOf(StoredBlob $blob, string $name): string
    {
        // On a remote disk only the name can tell.
        $path = $this->blobs->isLocal() ? $this->blobs->absolutePath($blob->path) : '';

        return $this->blobs->detectMime($path, $name);
    }

    private function userId(User|int $user): int
    {
        return $user instanceof User ? (int) $user->getKey() : $user;
    }
}
