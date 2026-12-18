<?php

namespace App\Models\Concerns;

use App\Exceptions\Files\NameConflict;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileTree;
use App\Support\UniqueName;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Operations of App\Models\File on a node together with its subtree: move
 * to the trash, restore, delete for good.
 *
 * They are written for subtrees of hundreds of thousands of rows: ids come
 * from FileTree (never whole models), statements carry at most
 * FileTree::CHUNK ids, and each operation is one transaction. The bulk
 * statements fire no model events; none of them changes a content column.
 *
 * @mixin File
 */
trait FileTreeOps
{
    /**
     * Move this node and everything below it to the trash.
     *
     * Every row trashed here gets the same timestamp, which is how
     * restoreTree() later tells them from items that were already in the
     * trash: those keep their own timestamp and stay trashed.
     */
    public function trashTree(): void
    {
        $tree = app(FileTree::class);
        // Whole seconds, like the column.
        $stamp = now()->startOfSecond();

        DB::transaction(function () use ($tree, $stamp): void {
            $ids = $tree->descendantIds($this);
            $ids[] = (string) $this->id;

            foreach (array_chunk($ids, FileTree::CHUNK) as $chunk) {
                static::query()
                    ->whereIn('id', $chunk)
                    ->where('is_trashed', false)
                    ->update(['is_trashed' => true, 'trashed_at' => $stamp]);
            }
        });

        $this->syncFromDatabase();
    }

    /**
     * Take this node out of the trash, with the descendants that were
     * trashed together with it. Descendants trashed earlier on their own
     * stay in the trash.
     *
     * The node goes back to its folder, or to the root when that folder is
     * in the trash or gone. When a live item has taken its name in the
     * meantime, it comes back as "name (2)".
     */
    public function restoreTree(): void
    {
        $tree = app(FileTree::class);

        DB::transaction(function () use ($tree): void {
            /** @var File|null $root */
            $root = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($root === null || ! $root->is_trashed) {
                return;
            }

            $userId = (int) $root->user_id;
            // Compared as stored, so the match is exact on every database.
            $stamp = $root->getRawOriginal('trashed_at');
            $parentId = $root->parent_id;

            if ($parentId !== null) {
                $parentAlive = static::query()
                    ->whereKey($parentId)
                    ->where('user_id', $userId)
                    ->where('type', 'folder')
                    ->where('is_trashed', false)
                    ->exists();

                if (! $parentAlive) {
                    $parentId = null;
                }
            }

            for ($attempt = 1; ; $attempt++) {
                $name = UniqueName::inFolder($userId, $parentId, $root->name, (string) $root->id);

                try {
                    $tree->guarded(fn () => $root->update([
                        'is_trashed' => false,
                        'trashed_at' => null,
                        'parent_id' => $parentId,
                        'name' => $name,
                    ]));

                    break;
                } catch (NameConflict $e) {
                    // A concurrent write took the name between the check
                    // and the update: pick the next free one.
                    if ($attempt >= 5) {
                        throw $e;
                    }
                }
            }

            foreach (array_chunk($tree->descendantIds($root), FileTree::CHUNK) as $chunk) {
                $batch = fn () => static::query()
                    ->whereIn('id', $chunk)
                    ->where('is_trashed', true)
                    ->when(
                        $stamp === null,
                        fn ($query) => $query->whereNull('trashed_at'),
                        fn ($query) => $query->where('trashed_at', $stamp),
                    );

                try {
                    $tree->guarded(fn () => $batch()->update(['is_trashed' => false, 'trashed_at' => null]));
                } catch (NameConflict) {
                    // Two items of one folder with the same name and the same
                    // trash time (trashed within one second): restore them
                    // one at a time, renaming the one that clashes.
                    foreach ($batch()->orderBy('id')->get(['id', 'user_id', 'parent_id', 'name']) as $row) {
                        $this->restoreRow($tree, $row);
                    }
                }
            }
        });

        $this->syncFromDatabase();
    }

    /**
     * Permanently delete this node and all its descendants.
     *
     * Rows go first, in one transaction, deepest level first: no row is
     * deleted while it still has children, so the ON DELETE SET NULL of
     * parent_id never has anything to re-home (which, for live rows, could
     * collide with a name in the root). The blobs, thumbnails and version
     * blobs of those rows are deleted only after the commit. A crash in
     * between leaves unreferenced blobs on disk, never a row that points at
     * bytes that are gone.
     */
    public function forceDeleteTree(): void
    {
        $tree = app(FileTree::class);
        $userId = (int) $this->user_id;

        $levels = $tree->descendantLevels($this);
        array_unshift($levels, [(string) $this->id]);

        // Paths to delete are spooled (to a temporary file beyond 2 MiB)
        // instead of being held in memory for a very large tree.
        $spool = fopen('php://temp/maxmemory:2097152', 'w+b');

        if ($spool === false) {
            throw new \RuntimeException('Cannot open a temporary stream for the blob list.');
        }

        DB::transaction(function () use ($levels, $spool): void {
            foreach (array_reverse($levels) as $level) {
                foreach (array_chunk($level, FileTree::CHUNK) as $chunk) {
                    $rows = static::query()
                        ->whereIn('id', $chunk)
                        ->where('type', 'file')
                        ->toBase()
                        ->get(['disk_path', 'thumb_path']);

                    foreach ($rows as $row) {
                        self::spoolPath($spool, 'blob', $row->disk_path);
                        self::spoolPath($spool, 'thumb', $row->thumb_path);
                    }

                    $versions = FileVersion::query()
                        ->whereIn('file_id', $chunk)
                        ->toBase()
                        ->pluck('disk_path');

                    foreach ($versions as $path) {
                        self::spoolPath($spool, 'blob', $path);
                    }

                    // Version and share rows go with their file (cascade).
                    static::query()->whereIn('id', $chunk)->delete();
                }
            }

            // After the outermost commit; right away when this is it.
            DB::afterCommit(function () use ($spool): void {
                self::deleteSpooledBlobs($spool);
            });
        });

        static::flushUsage($userId);
    }

    /** Restore one descendant, under a free name when its own is taken. */
    private function restoreRow(FileTree $tree, File $row): void
    {
        for ($attempt = 1; ; $attempt++) {
            $name = UniqueName::inFolder((int) $row->user_id, $row->parent_id, $row->name, (string) $row->id);

            try {
                $tree->guarded(fn () => static::query()->whereKey($row->id)->update([
                    'is_trashed' => false,
                    'trashed_at' => null,
                    'name' => $name,
                ]));

                return;
            } catch (NameConflict $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    /** Bring this instance in line with what the bulk statements wrote. */
    private function syncFromDatabase(): void
    {
        $fresh = static::query()->whereKey($this->getKey())->first();

        if ($fresh !== null) {
            $this->setRawAttributes($fresh->getAttributes(), true);
        }
    }

    /**
     * @param  resource  $spool
     */
    private static function spoolPath($spool, string $kind, mixed $path): void
    {
        if (is_string($path) && $path !== '') {
            fwrite($spool, json_encode([$kind, $path], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }
    }

    /**
     * Delete the spooled blobs. A blob that cannot be deleted is skipped:
     * its row is gone already, and a leftover costs only disk space until
     * the consistency check removes it.
     *
     * @param  resource  $spool
     */
    private static function deleteSpooledBlobs($spool): void
    {
        $blobs = static::storage();
        $thumbs = static::thumbStorage();
        $failed = 0;

        rewind($spool);

        while (($line = fgets($spool)) !== false) {
            $entry = json_decode($line, true);

            if (! is_array($entry) || count($entry) !== 2 || ! is_string($entry[1])) {
                continue;
            }

            /** @var Filesystem $disk */
            $disk = $entry[0] === 'thumb' ? $thumbs : $blobs;

            try {
                $disk->delete($entry[1]);
            } catch (Throwable $e) {
                // The first failures are reported in full, the rest counted.
                if (++$failed <= 3) {
                    report($e);
                }
            }
        }

        fclose($spool);

        if ($failed > 0) {
            Log::warning('Blobs of deleted files could not be removed and are left on disk.', ['count' => $failed]);
        }
    }
}
