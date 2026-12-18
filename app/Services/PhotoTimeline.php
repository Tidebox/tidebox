<?php

namespace App\Services;

use App\Models\File;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

/**
 * The gallery: every photo and video of the owner outside the trash,
 * optionally limited to one folder (and the folders below it). Shared by
 * the web gallery (PhotosController) and the mobile API
 * (Api\V1\PhotosController); each pages it in its own way, always by
 * (taken_at desc, id desc) over the rows that have a capture date.
 */
class PhotoTimeline
{
    /**
     * The owner's dated and undated gallery media, limited to a folder
     * when one is given.
     *
     * @return Builder<File>
     */
    public function query(int $userId, ?File $folder = null, bool $subfolders = false): Builder
    {
        $query = File::query()
            ->where('files.user_id', $userId)
            ->media()
            ->notTrashed();

        if ($folder === null) {
            return $query;
        }

        if (! $subfolders) {
            return $query->where('files.parent_id', $folder->id);
        }

        // The folder and every live folder below it, in one recursive
        // query. UNION drops rows already seen and the walk stays inside
        // the owner's rows, so it ends even on a corrupted parent cycle.
        return $query->whereRaw(<<<'SQL'
            files.parent_id in (
                with recursive tree (id) as (
                    select id from files where id = ? and user_id = ?
                    union
                    select f.id
                    from files f
                    join tree t on f.parent_id = t.id
                    where f.user_id = ? and f.type = 'folder' and f.is_trashed = ?
                )
                select id from tree
            )
            SQL, [$folder->id, $userId, $userId, false]);
    }

    /**
     * The type chips of the gallery: all, photo (every picture but
     * screenshots), video, and the media kinds of docs/photo-metadata.md
     * that have a chip of their own.
     */
    public const CHIPS = ['all', 'photo', 'video', 'screenshot', 'selfie', 'panorama', 'raw'];

    /**
     * Limit the query to one type chip; an unknown chip is "all".
     *
     * @param  Builder<File>  $query  from query()
     * @return Builder<File>
     */
    public function chip(Builder $query, ?string $chip): Builder
    {
        return match ($chip) {
            'photo' => $query->whereRaw("lower(files.mime_type) like 'image/%'")
                ->whereNotExists(fn (QueryBuilder $meta) => $meta->select(DB::raw(1))
                    ->from('media_metadata')
                    ->whereColumn('media_metadata.file_id', 'files.id')
                    ->where('media_metadata.media_kind', 'screenshot')),
            'video' => $query->whereRaw("lower(files.mime_type) like 'video/%'"),
            'screenshot', 'selfie', 'panorama', 'raw' => $this->ofKind($query, [$chip]),
            default => $query,
        };
    }

    /**
     * Limit the query to files whose media_metadata row has one of the kinds.
     *
     * @param  Builder<File>  $query
     * @param  list<string>  $kinds
     * @return Builder<File>
     */
    public function ofKind(Builder $query, array $kinds): Builder
    {
        return $query->whereExists(fn (QueryBuilder $meta) => $meta->select(DB::raw(1))
            ->from('media_metadata')
            ->whereColumn('media_metadata.file_id', 'files.id')
            ->whereIn('media_metadata.media_kind', $kinds));
    }

    /**
     * How many dated rows each chip shows.
     *
     * @param  Builder<File>  $query  from query()
     * @return array<string, int>
     */
    public function chipCounts(Builder $query): array
    {
        $dated = (clone $query)->whereNotNull('files.taken_at');

        $kinds = (clone $dated)
            ->join('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->toBase()
            ->selectRaw('media_metadata.media_kind as kind, count(*) as aggregate')
            ->groupBy('media_metadata.media_kind')
            ->pluck('aggregate', 'kind')
            ->map(fn ($n) => (int) $n)
            ->all();

        $videos = (clone $dated)->whereRaw("lower(files.mime_type) like 'video/%'")->count();
        $all = (clone $dated)->count();

        return [
            'all' => $all,
            'photo' => max(0, $all - $videos - ($kinds['screenshot'] ?? 0)),
            'video' => $videos,
            'screenshot' => $kinds['screenshot'] ?? 0,
            'selfie' => $kinds['selfie'] ?? 0,
            'panorama' => $kinds['panorama'] ?? 0,
            'raw' => $kinds['raw'] ?? 0,
        ];
    }

    /**
     * The dated rows in gallery order (newest capture first).
     *
     * @param  Builder<File>  $query  from query()
     * @return Builder<File>
     */
    public function dated(Builder $query): Builder
    {
        return $query
            ->whereNotNull('files.taken_at')
            ->orderByDesc('files.taken_at')
            ->orderByDesc('files.id');
    }

    /**
     * The months of the dated rows, newest first, for the date rail of the
     * gallery: the month ("2026-12", in the media time zone, as the tiles
     * are grouped), its number of rows and the cursor that opens the
     * gallery at its newest row (the page's `cursor` parameter: the first
     * instant of the next month, so nothing of a newer month comes first).
     *
     * @param  Builder<File>  $query  from query() (with a chip applied)
     * @return list<array{month: string, count: int, cursor: string}>
     */
    public function months(Builder $query): array
    {
        $zone = (string) (config('tidebox.media_timezone') ?: config('app.timezone'));
        $driver = $query->getConnection()->getDriverName();

        $month = $driver === 'pgsql'
            ? "to_char((files.taken_at at time zone 'UTC') at time zone ?, 'YYYY-MM')"
            : "strftime('%Y-%m', files.taken_at)";
        $bindings = $driver === 'pgsql' ? [$zone] : [];

        $rows = (clone $query)
            ->whereNotNull('files.taken_at')
            ->toBase()
            ->selectRaw("{$month} as month, count(*) as aggregate", $bindings)
            // By the alias: the same expression twice would carry two
            // bindings, which PostgreSQL does not see as one expression.
            ->groupBy('month')
            ->orderByDesc('month')
            ->get();

        $months = [];

        foreach ($rows as $row) {
            $start = CarbonImmutable::createFromFormat('!Y-m', (string) $row->month, $driver === 'pgsql' ? $zone : 'UTC');

            if ($start === null) {
                continue;
            }

            // Rows are kept in UTC (the app's time zone).
            $end = $start->addMonth()->utc()->format('Y-m-d H:i:s');

            $months[] = [
                'month' => (string) $row->month,
                'count' => (int) $row->aggregate,
                'cursor' => (new Cursor([
                    'files.taken_at' => $end,
                    // No row has an id below the nil UUID: only taken_at counts.
                    'files.id' => '00000000-0000-0000-0000-000000000000',
                ], true))->encode(),
            ];
        }

        return $months;
    }

    /**
     * How many rows have no capture date yet (not listed).
     *
     * @param  Builder<File>  $query  from query()
     */
    public function undated(Builder $query): int
    {
        return $query->whereNull('files.taken_at')->count();
    }
}
