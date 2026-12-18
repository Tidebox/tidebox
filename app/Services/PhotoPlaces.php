<?php

namespace App\Services;

use App\Models\File;
use App\Services\Geo\ReverseGeocoder;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where the owner's photos were taken: the places (cities grouped by
 * country, with a cover and a count) and the points of the map. Both read
 * media_metadata (docs/photo-metadata.md) and skip the trash.
 */
class PhotoPlaces
{
    /** Most points the map receives (newest first). */
    public const POINTS_MAX = 100000;

    public function __construct(
        private readonly PhotoTimeline $timeline,
        private readonly ReverseGeocoder $geocoder,
    ) {}

    /**
     * Countries (most photos first), each with its cities (most photos
     * first). A city is {id, name, region, count, cover, album_key}.
     *
     * @param  (callable(File): array<string, mixed>)|null  $cover  presents a cover (default: AutoAlbums::webCover)
     * @return list<array<string, mixed>>
     */
    public function places(int $userId, ?string $locale = null, ?callable $cover = null): array
    {
        $present = $cover ?? AutoAlbums::webCover(...);
        $italian = PhotoFields::italian($locale);
        $lang = $italian ? 'it' : 'en';

        $ranked = $this->located($userId)
            ->whereNotNull('media_metadata.place_id')
            ->toBase()
            ->select([
                'files.id', 'media_metadata.place_id', 'media_metadata.place_country',
                'media_metadata.place_city', 'media_metadata.place_city_it',
                'media_metadata.place_region', 'media_metadata.place_region_it',
            ])
            ->selectRaw('count(*) over (partition by media_metadata.place_id) as place_count')
            ->selectRaw('row_number() over (partition by media_metadata.place_id order by '
                .'case when files.thumb_path is null then 1 else 0 end, files.taken_at desc, files.id desc) as cover_rank');

        $rows = DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('cover_rank', 1)
            ->get();

        $covers = File::query()
            ->whereIn('id', $rows->pluck('id')->all())
            ->get(['id', 'type', 'mime_type', 'size', 'disk_path', 'thumb_path'])
            ->keyBy('id');

        $countries = [];

        foreach ($rows as $row) {
            $code = (string) $row->place_country;
            $file = $covers[(string) $row->id] ?? null;

            $countries[$code] ??= [
                'code' => $code,
                'name' => $this->geocoder->countryName($code, $lang),
                'count' => 0,
                'album_key' => 'country_'.$code,
                'cities' => [],
            ];
            $countries[$code]['count'] += (int) $row->place_count;
            $countries[$code]['cities'][] = [
                'id' => (int) $row->place_id,
                'name' => $italian ? ($row->place_city_it ?? $row->place_city) : $row->place_city,
                'region' => $italian ? ($row->place_region_it ?? $row->place_region) : $row->place_region,
                'count' => (int) $row->place_count,
                'album_key' => 'city_'.$row->place_id,
                'cover' => $file === null ? null : $present($file),
            ];
        }

        foreach ($countries as &$country) {
            usort($country['cities'], fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);
            $country['cover'] = $country['cities'][0]['cover'] ?? null;
        }

        unset($country);

        $list = array_values($countries);
        usort($list, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $list;
    }

    /**
     * The centre of each place on the map: the mean position of its photos,
     * keyed by place id. The Places page draws one pin per city with it.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public function centres(int $userId): array
    {
        $rows = $this->located($userId)
            ->whereNotNull('media_metadata.place_id')
            ->toBase()
            ->groupBy('media_metadata.place_id')
            ->select('media_metadata.place_id')
            ->selectRaw('avg(media_metadata.gps_lat) as lat, avg(media_metadata.gps_lng) as lng')
            ->get();

        $centres = [];

        foreach ($rows as $row) {
            $centres[(int) $row->place_id] = [round((float) $row->lat, 5), round((float) $row->lng, 5)];
        }

        return $centres;
    }

    /**
     * Every geotagged photo and video for the map, as compact rows
     * [id, lat, lng, thumb version or null, 1 for a video else 0], newest
     * first. The client builds /files/{id}/thumb?v={version}.
     *
     * @return list<array{0: string, 1: float, 2: float, 3: ?string, 4: int}>
     */
    public function points(int $userId): array
    {
        $rows = $this->located($userId)
            ->orderByDesc('files.taken_at')
            ->orderByDesc('files.id')
            ->limit(self::POINTS_MAX)
            ->toBase()
            ->get(['files.id', 'files.thumb_path', 'files.mime_type', 'media_metadata.gps_lat', 'media_metadata.gps_lng']);

        $points = [];

        foreach ($rows as $row) {
            $points[] = [
                (string) $row->id,
                round((float) $row->gps_lat, 5),
                round((float) $row->gps_lng, 5),
                $row->thumb_path !== null ? File::thumbVersion((string) $row->thumb_path) : null,
                str_starts_with(strtolower((string) $row->mime_type), 'video/') ? 1 : 0,
            ];
        }

        return $points;
    }

    /**
     * Gallery rows (with their metadata) among the given ids, newest first:
     * the photos of a map cluster.
     *
     * @param  list<string>  $ids
     * @return Collection<int, File>
     */
    public function items(int $userId, array $ids): Collection
    {
        return $this->timeline->dated($this->timeline->query($userId))
            ->whereIn('files.id', $ids)
            ->with('mediaMeta')
            ->get();
    }

    /** @return Builder<File> */
    private function located(int $userId): Builder
    {
        return $this->timeline->query($userId)
            ->whereNotNull('files.taken_at')
            ->join('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->whereNotNull('media_metadata.gps_lat')
            ->whereNotNull('media_metadata.gps_lng');
    }
}
