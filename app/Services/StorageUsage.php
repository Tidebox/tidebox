<?php

namespace App\Services;

use App\Models\File;
use Illuminate\Support\Facades\DB;

/**
 * How a user's space splits into current files, version history and
 * trash, and how much room the disk has: for Settings > Storage, the
 * storage bar of every page and GET /api/v1/storage.
 */
class StorageUsage
{
    /**
     * Bytes and counts per kind of content. Versions of files that are in
     * the trash count as versions.
     *
     * @return array{files: array{bytes: int, count: int}, trash: array{bytes: int, count: int, items: int}, versions: array{bytes: int, count: int, files: int}, total: int}
     */
    public function breakdown(int $userId): array
    {
        $files = ['bytes' => 0, 'count' => 0];
        $trash = ['bytes' => 0, 'count' => 0, 'items' => 0];

        $rows = File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->groupBy('is_trashed')
            ->toBase()
            ->selectRaw('is_trashed, count(*) as aggregate_count, coalesce(sum(size), 0) as aggregate_size')
            ->get();

        foreach ($rows as $row) {
            $bucket = ['bytes' => (int) $row->aggregate_size, 'count' => (int) $row->aggregate_count];

            if ((bool) $row->is_trashed) {
                $trash = [...$trash, ...$bucket];
            } else {
                $files = $bucket;
            }
        }

        // What the trash page lists: deleted folders count once.
        $trash['items'] = File::query()->where('user_id', $userId)->trashRoots()->count();

        $versionTotals = DB::table('file_versions')
            ->join('files', 'files.id', '=', 'file_versions.file_id')
            ->where('files.user_id', $userId)
            ->selectRaw('count(*) as aggregate_count, count(distinct file_versions.file_id) as aggregate_files, coalesce(sum(file_versions.size), 0) as aggregate_size')
            ->first();

        $versions = [
            'bytes' => (int) ($versionTotals->aggregate_size ?? 0),
            'count' => (int) ($versionTotals->aggregate_count ?? 0),
            'files' => (int) ($versionTotals->aggregate_files ?? 0),
        ];

        return [
            'files' => $files,
            'trash' => $trash,
            'versions' => $versions,
            'total' => $files['bytes'] + $trash['bytes'] + $versions['bytes'],
        ];
    }

    /** Live files of the user that have no checksum yet. */
    public function filesWithoutChecksum(int $userId): int
    {
        return File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->notTrashed()
            ->whereNull('sha256')
            ->count();
    }

    /**
     * Bytes free on the filesystem that holds the blobs, or null when that
     * cannot be told (a remote disk).
     */
    public function diskFreeBytes(): ?int
    {
        $root = $this->localRoot();
        $free = $root === null ? false : @disk_free_space($root);

        return $free === false ? null : (int) $free;
    }

    /** Size of the disk that holds the blobs; null on a remote disk. */
    public function diskTotalBytes(): ?int
    {
        $root = $this->localRoot();
        $total = $root === null ? false : @disk_total_space($root);

        return $total === false ? null : (int) $total;
    }

    /**
     * The existing directory to measure the blob disk at, or null when the
     * blobs are not on a local disk. The root may not exist yet on a fresh
     * install: the nearest existing parent is on the same filesystem.
     */
    private function localRoot(): ?string
    {
        $disk = (string) config('tidebox.disk', 'local');
        $root = config("filesystems.disks.{$disk}.root");

        if (config("filesystems.disks.{$disk}.driver") !== 'local' || ! is_string($root) || $root === '') {
            return null;
        }

        while (! is_dir($root) && dirname($root) !== $root) {
            $root = dirname($root);
        }

        return $root;
    }

    /** What the server keeps free on the disk (tidebox.min_free_disk_bytes). */
    public function diskReserve(): int
    {
        return max(0, (int) config('tidebox.min_free_disk_bytes', 2 * 1024 ** 3));
    }
}
