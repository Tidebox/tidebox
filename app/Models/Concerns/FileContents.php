<?php

namespace App\Models\Concerns;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\MediaFacts;
use App\Support\WriteActor;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Content of App\Models\File: where the bytes live, and how they are
 * replaced and versioned.
 *
 * @mixin File
 */
trait FileContents
{
    /** The filesystem that holds user blobs. */
    public static function storage(): Filesystem
    {
        return Storage::disk(config('tidebox.disk', 'cloudspace'));
    }

    /** The filesystem that holds thumbnails (the blob disk unless configured). */
    public static function thumbStorage(): Filesystem
    {
        return Storage::disk(config('tidebox.thumb_disk') ?: config('tidebox.disk', 'cloudspace'));
    }

    /**
     * Validator of the current content, shared by the web, the editor's
     * If-Match and WebDAV. It changes exactly when the content does (every
     * write gets a new blob path) and never on rename, star or move.
     */
    public function etag(): string
    {
        return '"'.md5((string) ($this->disk_path ?? $this->id)).'"';
    }

    /**
     * Point this file at a new blob. What happens to the content it had:
     *
     *  - normally it becomes a version (the version row takes over the old
     *    blob path together with its sha256, modification time and type, so
     *    no bytes are copied), and versions beyond tidebox.versions_keep
     *    are dropped;
     *  - it is discarded when versioning is off, when it was empty (an empty
     *    version is of no use to anybody), or when the write coalesces.
     *
     * Coalescing is for writers that save often (editor, WebDAV). Such a
     * writer passes $coalesce = true, and its previous save is thrown away
     * instead of versioned when all of this holds: the outgoing content was
     * itself written by a coalescing writer (files.coalescable), and a
     * version was already taken less than tidebox.versions_min_interval
     * seconds ago. So a burst of saves leaves one version from before the
     * burst, and content written by an upload is never lost to an editor
     * save that follows it.
     *
     * A write by an account other than the owner (a folder shared with
     * "Can edit", see App\Support\WriteActor) always coalesces, whatever
     * the writer asked: someone the owner shared with can push the owner's
     * older versions out no faster than one per versions_min_interval, the
     * pace of normal editing, however often they save, upload or replace.
     * $asOwner turns that off for a version restore, which takes one
     * version out for the one it adds and must never discard the current
     * content.
     *
     * Blobs that become unreferenced (discarded content, pruned versions,
     * the old thumbnail) are deleted only after the rows are committed, and
     * only when no row refers to them: a failure on the way leaves an unused
     * blob on disk, never a row that points at deleted bytes.
     *
     * @param  string|null  $newMime  null keeps the current type
     * @param  string|null  $newThumb  thumbnail of the new content, if the caller has one
     * @param  string|null  $newSha256  lower-case hex SHA-256 of the new content, when known
     * @param  CarbonInterface|null  $modifiedAt  when the new content was last modified; null means now
     */
    public function replaceContents(
        string $newPath,
        int $newSize,
        ?string $newMime = null,
        ?string $newThumb = null,
        ?string $newSha256 = null,
        ?CarbonInterface $modifiedAt = null,
        bool $coalesce = false,
        bool $asOwner = false,
    ): void {
        if ($this->isFolder()) {
            throw new LogicException('A folder has no content to replace.');
        }

        $coalesce = $coalesce || (! $asOwner && WriteActor::isRecipientOf((int) $this->user_id));

        if ($newPath === '') {
            throw new InvalidArgumentException('The new blob path is empty.');
        }

        // Locks the row for the duration of the swap so two concurrent
        // overwrites of the same file (two tabs, a retried WebDAV PUT) can't
        // both read the same "current" disk_path and each snapshot it as a
        // version — which would leave two FileVersion rows pointing at one
        // blob, and a later prune of either row deleting it out from under
        // the other.
        DB::transaction(function () use ($newPath, $newSize, $newMime, $newThumb, $newSha256, $modifiedAt, $coalesce) {
            /** @var self $current */
            $current = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            $outgoing = $current->disk_path;
            $obsolete = [];

            if (! $outgoing || $outgoing === $newPath) {
                // No previous content, or the row already points at this
                // blob (a repeated call): nothing to keep, nothing to delete.
            } elseif ($current->keepsVersionOnReplace($coalesce)) {
                $latest = (int) $current->versions()->reorder()->max('version');

                $current->versions()->create([
                    'version' => $latest + 1,
                    'disk_path' => $outgoing,
                    'size' => $current->size,
                    'sha256' => $current->sha256,
                    'mime_type' => $current->mime_type,
                    'modified_at' => $current->modified_at ?? $current->updated_at,
                ]);

                $obsolete = $current->pruneVersions((int) config('tidebox.versions_keep'));
            } else {
                $obsolete[] = $outgoing;
            }

            MediaFacts::follow((string) $current->getKey(), $outgoing, $newPath);

            // The old thumbnail no longer matches the new content.
            $oldThumb = $current->thumb_path;

            $current->update([
                'disk_path' => $newPath,
                'size' => $newSize,
                'mime_type' => $newMime ?? $current->mime_type,
                'thumb_path' => $newThumb,
                'thumb_failed_at' => null,
                'sha256' => $newSha256 === null ? null : strtolower($newSha256),
                'modified_at' => $modifiedAt ?? now(),
                'coalescable' => $coalesce,
            ]);

            $this->setRawAttributes($current->getAttributes(), true);
            $this->unsetRelation('versions');

            // Runs once the outermost transaction has committed (right away
            // when this is the outermost one); dropped when it rolls back.
            DB::afterCommit(function () use ($obsolete, $oldThumb, $newPath, $newThumb) {
                static::discardUnreferencedBlobs(array_diff($obsolete, [$newPath]));

                if ($oldThumb !== $newThumb) {
                    static::discardFiles(static::thumbStorage(), [$oldThumb]);
                }
            });
        });

        static::flushUsage((int) $this->user_id);
    }

    /**
     * Whether replacing the content now would keep what the file holds as
     * a version (true) or discard it (false). See replaceContents().
     */
    public function keepsVersionOnReplace(bool $coalesce = false): bool
    {
        if ((int) config('tidebox.versions_keep') <= 0) {
            return false;
        }

        if (! $this->disk_path || (int) $this->size === 0) {
            return false;
        }

        return ! $this->coalescesWith($coalesce);
    }

    /**
     * Make the given version the current content: bytes, sha256, type and
     * modification time come back, and what the file held until now becomes
     * a new version.
     *
     * The version row and the swap are one transaction: if the swap fails
     * the version row comes back and no blob is touched.
     *
     * @throws ModelNotFoundException when the version no longer exists
     */
    public function restoreVersion(FileVersion $version): void
    {
        if ((string) $version->file_id !== (string) $this->getKey()) {
            throw new InvalidArgumentException('The version belongs to another file.');
        }

        DB::transaction(function () use ($version) {
            // Same lock order as replaceContents(): the file row, then its
            // versions. A concurrent overwrite may have pruned the version;
            // read it again under the lock before trusting its blob.
            static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            /** @var FileVersion $row */
            $row = FileVersion::query()
                ->whereKey($version->getKey())
                ->where('file_id', $this->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Detach the blob from the version record before replaceContents
            // prunes, so it cannot be dropped as the oldest version.
            $row->delete();

            $this->replaceContents(
                $row->disk_path,
                (int) $row->size,
                $row->mime_type,
                null,
                $row->sha256,
                $row->modified_at,
                asOwner: true,
            );
        });
    }

    /**
     * Delete one version of this file and, after commit, its blob. A version
     * that is already gone is not an error.
     */
    public function deleteVersion(FileVersion $version): void
    {
        if ((string) $version->file_id !== (string) $this->getKey()) {
            throw new InvalidArgumentException('The version belongs to another file.');
        }

        DB::transaction(function () use ($version) {
            static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            $row = FileVersion::query()
                ->whereKey($version->getKey())
                ->where('file_id', $this->getKey())
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return;
            }

            $path = $row->disk_path;
            $row->delete();

            DB::afterCommit(fn () => static::discardUnreferencedBlobs([$path]));
        });

        $this->unsetRelation('versions');

        static::flushUsage((int) $this->user_id);
    }

    /**
     * Delete the whole version history of this file (the current content
     * stays). Returns how many versions were deleted.
     */
    public function deleteAllVersions(): int
    {
        $deleted = DB::transaction(function () {
            static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            $paths = FileVersion::query()
                ->where('file_id', $this->getKey())
                ->lockForUpdate()
                ->pluck('disk_path')
                ->all();

            if ($paths === []) {
                return 0;
            }

            FileVersion::query()->where('file_id', $this->getKey())->delete();

            DB::afterCommit(fn () => static::discardUnreferencedBlobs($paths));

            return count($paths);
        });

        $this->unsetRelation('versions');

        static::flushUsage((int) $this->user_id);

        return $deleted;
    }

    /** Bytes held by the version history of this file. */
    public function versionsSize(): int
    {
        return (int) FileVersion::query()->where('file_id', $this->getKey())->sum('size');
    }

    /**
     * Delete blobs from the blob disk, except those a file or a version
     * still refers to. For callers that stored a blob and then failed to
     * attach it, and for content that was just replaced.
     *
     * A failure is reported and skipped: a leftover blob costs only disk
     * space, a deleted blob that a row still needs is lost data.
     *
     * @param  array<int, string|null>  $paths
     */
    public static function discardUnreferencedBlobs(array $paths): void
    {
        $paths = array_values(array_unique(array_filter($paths, fn ($path) => is_string($path) && $path !== '')));

        if ($paths === []) {
            return;
        }

        try {
            $referenced = static::query()->whereIn('disk_path', $paths)->pluck('disk_path')
                ->merge(FileVersion::query()->whereIn('disk_path', $paths)->pluck('disk_path'))
                ->unique()
                ->all();
        } catch (Throwable $e) {
            // Without the check nothing is deleted.
            report($e);

            return;
        }

        if ($referenced !== []) {
            Log::warning('Blobs kept because rows still refer to them.', ['paths' => array_values($referenced)]);
        }

        static::discardFiles(static::storage(), array_diff($paths, $referenced));
    }

    /**
     * Whether a coalescing write may throw the current content away: it was
     * written by a coalescing writer and a version was taken recently.
     */
    private function coalescesWith(bool $coalesce): bool
    {
        if (! $coalesce || ! $this->coalescable) {
            return false;
        }

        $interval = (int) config('tidebox.versions_min_interval');

        if ($interval <= 0) {
            return false;
        }

        return FileVersion::query()
            ->where('file_id', $this->getKey())
            ->where('created_at', '>', now()->subSeconds($interval))
            ->exists();
    }

    /**
     * Delete the version rows beyond the newest $keep and return the blob
     * paths they owned (the caller deletes the bytes after commit).
     *
     * @return list<string>
     */
    private function pruneVersions(int $keep): array
    {
        $paths = [];

        foreach ($this->versions()->skip(max(0, $keep))->take(PHP_INT_MAX)->get() as $version) {
            $paths[] = $version->disk_path;
            $version->delete();
        }

        return $paths;
    }

    /**
     * Delete files nothing refers to any more. A failure is reported and
     * skipped: the write that made them obsolete has already succeeded.
     *
     * @param  array<int, string|null>  $paths
     */
    private static function discardFiles(Filesystem $disk, array $paths): void
    {
        foreach (array_unique(array_filter($paths)) as $path) {
            try {
                $disk->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
