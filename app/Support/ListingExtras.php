<?php

namespace App\Support;

use App\Models\File;
use App\Models\MediaMeta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the grid of the file manager shows besides the row itself:
 *
 *   child_count  on folders: how many items (not in the trash) are
 *                directly inside, photos and videos left out (the Files
 *                view does not list them) unless $withMedia (the folders
 *                shared by another account list everything)
 *   duration     on videos: length in seconds from media_metadata, null
 *                while the video has not been inspected yet
 *
 * Both are set as plain attributes (App\Http\Resources\FileData sends them
 * when present). One grouped query per 1000 folders and one lookup per
 * 1000 videos, whatever the size of the listing: the counts walk the
 * parent_id index and the durations the primary key of media_metadata.
 */
final class ListingExtras
{
    /** Ids per query, well under the bind-parameter limits of every driver. */
    private const CHUNK = 1000;

    /**
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection the same collection
     */
    public static function for(Collection $files, bool $withMedia = false): Collection
    {
        if ($files->isEmpty()) {
            return $files;
        }

        $folders = $files->filter(fn (File $file) => $file->type === 'folder');
        $videos = $files->filter(fn (File $file) => $file->type === 'file'
            && str_starts_with((string) $file->mime_type, 'video/'));

        $counts = self::childCounts($folders->pluck('id')->all(), $withMedia);

        foreach ($folders as $folder) {
            $folder->setAttribute('child_count', $counts[strtolower((string) $folder->id)] ?? 0);
        }

        $durations = self::durations($videos->pluck('id')->all());

        foreach ($videos as $video) {
            $video->setAttribute('duration', $durations[strtolower((string) $video->id)] ?? null);
        }

        return $files;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, int> folder id (lower case) => items but photos and videos
     */
    private static function childCounts(array $ids, bool $withMedia): array
    {
        $counts = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = File::query()
                ->whereIn('parent_id', $chunk)
                ->notTrashed()
                ->when(! $withMedia, fn ($query) => $query->withoutMedia())
                ->groupBy('parent_id')
                ->select('parent_id', DB::raw('count(*) as aggregate'))
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $counts[strtolower((string) $row->parent_id)] = (int) $row->aggregate;
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, float> file id (lower case) => seconds
     */
    private static function durations(array $ids): array
    {
        $durations = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = MediaMeta::query()
                ->whereIn('file_id', $chunk)
                ->whereNotNull('duration')
                ->toBase()
                ->get(['file_id', 'duration']);

            foreach ($rows as $row) {
                $durations[strtolower((string) $row->file_id)] = (float) $row->duration;
            }
        }

        return $durations;
    }
}
