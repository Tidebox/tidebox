<?php

namespace App\Services;

use App\Models\File;
use App\Models\MediaMeta;
use App\Models\User;
use App\Services\Geo\ReverseGeocoder;
use App\Support\PhotoFields;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatic albums: sets of photos the gallery works out by itself (trips,
 * events, memories, places, years, kinds, cameras). They are never stored
 * as albums; every one has a key that describes its content by itself
 * (docs/photo-metadata.md), so its photos are always a live query and a
 * link survives any rebuild.
 *
 * What is expensive is finding the trips and events: one pass over every
 * dated photo of the owner. That list is cached per user with a signature
 * of the gallery (count, last change, last inspection, home setting);
 * tidebox:auto-albums rebuilds it when the signature moved. The
 * memories ("one year ago today", "on this day") depend on today and are
 * counted on every request (two cheap queries).
 */
class AutoAlbums
{
    /** Bump when the cached shape changes. */
    private const CACHE_VERSION = 3;

    /** Photos farther than this from home are "away". */
    public const AWAY_KM = 50.0;

    /** A trip has at least this many photos... */
    private const TRIP_MIN_PHOTOS = 10;

    /** ...and lasts two days or more, or has this many photos on its one day. */
    private const TRIP_MIN_PHOTOS_ONE_DAY = 15;

    /** An event: this many photos at most EVENT_GAP_MIN apart, within EVENT_MAX_HOURS. */
    private const EVENT_MIN_PHOTOS = 20;

    private const EVENT_GAP_MIN = 45;

    private const EVENT_MAX_HOURS = 8;

    /** At most this many events are listed (newest first). */
    private const EVENTS_MAX = 60;

    /** Places, cameras with at least this many photos get an album. */
    private const GROUP_MIN = 5;

    private const PLACES_MAX = 30;

    private const CAMERAS_MAX = 20;

    /** Kinds that get an album (photo is the whole gallery). */
    private const KIND_ALBUMS = ['video', 'screenshot', 'selfie', 'panorama', 'raw', 'live', 'animated', 'scan'];

    /** Most photos "Save as album" copies into a manual album. */
    public const SAVE_MAX = 20000;

    public function __construct(
        private readonly PhotoTimeline $timeline,
        private readonly ReverseGeocoder $geocoder,
    ) {}

    // ── Cached list ─────────────────────────────────────────────────────

    /**
     * The cached albums of a user (built now when there is no cache).
     *
     * @return array{signature: string, built_at: string, home: ?array<string, mixed>, albums: list<array<string, mixed>>}
     */
    public function cached(int $userId): array
    {
        $cached = Cache::get($this->cacheKey($userId));

        if (is_array($cached) && ($cached['v'] ?? null) === self::CACHE_VERSION) {
            return $cached;
        }

        return $this->rebuild($userId);
    }

    /**
     * Rebuild when the gallery changed since the cached build (or always
     * with $force). Returns whether a build ran.
     */
    public function refresh(int $userId, bool $force = false): bool
    {
        $cached = Cache::get($this->cacheKey($userId));

        if (! $force && is_array($cached) && ($cached['v'] ?? null) === self::CACHE_VERSION
            && ($cached['signature'] ?? null) === $this->signature($userId)) {
            return false;
        }

        $this->rebuild($userId);

        return true;
    }

    public function forget(int $userId): void
    {
        Cache::forget($this->cacheKey($userId));
    }

    /**
     * @return array{signature: string, built_at: string, home: ?array<string, mixed>, albums: list<array<string, mixed>>}
     */
    public function rebuild(int $userId): array
    {
        $signature = $this->signature($userId);
        $home = $this->home($userId);

        $data = [
            'v' => self::CACHE_VERSION,
            'signature' => $signature,
            'built_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'home' => $home,
            'albums' => $this->build($userId, $home),
        ];

        Cache::forever($this->cacheKey($userId), $data);

        return $data;
    }

    /** What the cached list depends on. */
    public function signature(int $userId): string
    {
        $files = $this->media($userId)->toBase()
            ->selectRaw('count(*) as n, max(files.updated_at) as changed, max(files.taken_at) as newest')
            ->first();

        $inspected = MediaMeta::query()
            ->join('files', 'files.id', '=', 'media_metadata.file_id')
            ->where('files.user_id', $userId)
            ->max('media_metadata.inspected_at');

        return sha1(json_encode([
            $files->n ?? 0, $files->changed ?? null, $files->newest ?? null, $inspected,
            $this->settings($userId), CarbonImmutable::now($this->zone())->format('Y'),
        ]) ?: '');
    }

    private function cacheKey(int $userId): string
    {
        return 'auto-albums:'.$userId;
    }

    // ── Home ────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function settings(int $userId): array
    {
        $raw = User::query()->whereKey($userId)->value('photo_settings');
        $data = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($data) ? $data : [];
    }

    /** Choose the home place (a GeoNames id among the owner's places), or null for the automatic one. */
    public function setHome(int $userId, ?int $placeId): void
    {
        $settings = $this->settings($userId);
        $settings['home_place_id'] = $placeId;

        User::query()->whereKey($userId)->toBase()->update(['photo_settings' => json_encode($settings)]);
        $this->forget($userId);
    }

    /**
     * Where the owner lives: the place they chose, else the city with the
     * most photos. Its position is the mean of their photos taken there.
     *
     * @return array{place_id: int, city: ?string, city_it: ?string, country: ?string, lat: float, lng: float, automatic: bool}|null
     */
    public function home(int $userId): ?array
    {
        $chosen = $this->settings($userId)['home_place_id'] ?? null;
        $placeId = is_int($chosen) ? $chosen : null;
        $automatic = $placeId === null;

        if ($placeId === null) {
            $top = $this->geotagged($userId)
                ->whereNotNull('media_metadata.place_id')
                ->toBase()
                ->selectRaw('media_metadata.place_id as place_id, count(*) as n')
                ->groupBy('media_metadata.place_id')
                ->orderByDesc('n')
                ->first();

            $placeId = $top === null ? null : (int) $top->place_id;
        }

        if ($placeId === null) {
            return null;
        }

        $row = $this->geotagged($userId)
            ->where('media_metadata.place_id', $placeId)
            ->toBase()
            ->selectRaw('avg(media_metadata.gps_lat) as lat, avg(media_metadata.gps_lng) as lng, '
                .'max(media_metadata.place_city) as city, max(media_metadata.place_city_it) as city_it, '
                .'max(media_metadata.place_country) as country')
            ->first();

        if ($row === null || $row->lat === null) {
            return null;
        }

        return [
            'place_id' => $placeId,
            'city' => $row->city,
            'city_it' => $row->city_it,
            'country' => $row->country,
            'lat' => (float) $row->lat,
            'lng' => (float) $row->lng,
            'automatic' => $automatic,
        ];
    }

    // ── Build ───────────────────────────────────────────────────────────

    /**
     * One pass over the dated photos, oldest first.
     *
     * @param  array<string, mixed>|null  $home
     * @return list<array<string, mixed>>
     */
    private function build(int $userId, ?array $home): array
    {
        $zone = $this->zone();
        $utc = new DateTimeZone('UTC');
        $days = [];
        $years = [];
        $kinds = [];
        $cities = [];
        $countries = [];
        $cameras = [];
        $names = [];
        $events = [];
        $burst = null;

        $rows = $this->media($userId)
            ->whereNotNull('files.taken_at')
            ->leftJoin('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->orderBy('files.taken_at')
            ->orderBy('files.id')
            ->toBase()
            ->select([
                'files.id', 'files.taken_at', 'files.mime_type', 'files.thumb_path',
                'media_metadata.media_kind', 'media_metadata.gps_lat', 'media_metadata.gps_lng',
                'media_metadata.place_id', 'media_metadata.place_country', 'media_metadata.place_city',
                'media_metadata.place_city_it', 'media_metadata.camera_make', 'media_metadata.camera_model',
            ])
            ->cursor();

        $cover = static function (?array $group, object $row): array {
            $group ??= ['n' => 0, 'cover' => null, 'any' => null];
            $group['n']++;
            $group['any'] = (string) $row->id;

            if ($row->thumb_path !== null) {
                $group['cover'] = (string) $row->id;
            }

            return $group;
        };

        foreach ($rows as $row) {
            // Plain DateTime: tens of thousands of rows, Carbon is slower.
            try {
                $local = (new DateTimeImmutable(substr((string) $row->taken_at, 0, 19), $utc))->setTimezone($zone);
            } catch (Throwable) {
                continue;
            }

            $day = $local->format('Y-m-d');
            $ts = $local->getTimestamp();
            $isVideo = str_starts_with(strtolower((string) $row->mime_type), 'video/');
            $kind = $isVideo ? 'video' : ($row->media_kind ?? null);
            $placeId = $row->place_id !== null ? (int) $row->place_id : null;

            if ($placeId !== null) {
                $names[$placeId] ??= [$row->place_city, $row->place_city_it, $row->place_country];
            }

            // Years, kinds, places, cameras.
            $years[$local->format('Y')] = $cover($years[$local->format('Y')] ?? null, $row);

            if ($kind !== null && in_array($kind, self::KIND_ALBUMS, true)) {
                $kinds[$kind] = $cover($kinds[$kind] ?? null, $row);
            }

            if ($placeId !== null) {
                $cities[$placeId] = $cover($cities[$placeId] ?? null, $row);
            }

            if ($row->place_country !== null) {
                $countries[$row->place_country] = $cover($countries[$row->place_country] ?? null, $row);
            }

            if ($row->camera_make !== null || $row->camera_model !== null) {
                $camera = $row->camera_make."\t".$row->camera_model;
                $cameras[$camera] = $cover($cameras[$camera] ?? null, $row);
            }

            // Days, for the trips.
            $stats = $days[$day] ?? ['n' => 0, 'geo' => 0, 'far' => 0, 'places' => [], 'countries' => [], 'cover' => null, 'far_cover' => null];
            $stats['n']++;

            if ($row->thumb_path !== null) {
                $stats['cover'] ??= (string) $row->id;
            }

            if ($row->gps_lat !== null && $row->gps_lng !== null) {
                $stats['geo']++;
                $far = $home === null
                    || $this->geocoder->distance((float) $row->gps_lat, (float) $row->gps_lng, $home['lat'], $home['lng']) > self::AWAY_KM;

                if ($far) {
                    $stats['far']++;

                    if ($placeId !== null) {
                        $stats['places'][$placeId] = ($stats['places'][$placeId] ?? 0) + 1;
                    }

                    if ($row->place_country !== null) {
                        $stats['countries'][$row->place_country] = ($stats['countries'][$row->place_country] ?? 0) + 1;
                    }

                    if ($row->thumb_path !== null) {
                        $stats['far_cover'] ??= (string) $row->id;
                    }
                }
            }

            $days[$day] = $stats;

            // Bursts, for the events.
            if ($burst !== null && $ts - $burst['last'] <= self::EVENT_GAP_MIN * 60 && $burst['day'] === $day) {
                $burst['last'] = $ts;
                $burst['n']++;
            } else {
                if ($burst !== null) {
                    $events[] = $burst;
                }

                $burst = ['first' => $ts, 'last' => $ts, 'n' => 1, 'day' => $day, 'places' => [], 'cover' => null];
            }

            if ($placeId !== null) {
                $burst['places'][$placeId] = ($burst['places'][$placeId] ?? 0) + 1;
            }

            if ($row->thumb_path !== null && $burst['cover'] === null) {
                $burst['cover'] = (string) $row->id;
            }
        }

        if ($burst !== null) {
            $events[] = $burst;
        }

        $albums = [];
        $trips = $this->trips($days, $home !== null);

        foreach (array_reverse($trips) as $trip) {
            $albums[] = [
                'key' => 'trip_'.$trip['from'].'_'.$trip['to'],
                'type' => 'trip',
                'section' => 'trips',
                'count' => $trip['n'],
                'cover_id' => $trip['cover'],
                'from' => $this->dayStart($trip['from'])->toIso8601String(),
                'to' => $this->dayStart($trip['to'])->addDay()->subSecond()->toIso8601String(),
                'place' => $this->tripPlace($trip, $names),
            ];
        }

        $listed = 0;

        foreach (array_reverse($events) as $event) {
            if ($listed >= self::EVENTS_MAX) {
                break;
            }

            if ($event['n'] < self::EVENT_MIN_PHOTOS || self::EVENT_MAX_HOURS * 3600 < $event['last'] - $event['first']
                || $this->inTrip($event['day'], $trips)) {
                continue;
            }

            arsort($event['places']);
            $placeId = array_key_first($event['places']);

            $albums[] = [
                'key' => 'event_'.$event['first'].'_'.$event['last'],
                'type' => 'event',
                'section' => 'events',
                'count' => $event['n'],
                'cover_id' => $event['cover'],
                'from' => CarbonImmutable::createFromTimestamp($event['first'], 'UTC')->toIso8601String(),
                'to' => CarbonImmutable::createFromTimestamp($event['last'], 'UTC')->toIso8601String(),
                'place' => $placeId === null ? null : $this->placeOf($placeId, $names),
            ];
            $listed++;
        }

        uasort($cities, fn ($a, $b) => $b['n'] <=> $a['n']);

        foreach (array_slice($cities, 0, self::PLACES_MAX, true) as $placeId => $group) {
            if ($group['n'] < self::GROUP_MIN) {
                continue;
            }

            $albums[] = [
                'key' => 'city_'.$placeId,
                'type' => 'city',
                'section' => 'places',
                'count' => $group['n'],
                'cover_id' => $group['cover'] ?? $group['any'],
                'place' => $this->placeOf((int) $placeId, $names),
            ];
        }

        uasort($countries, fn ($a, $b) => $b['n'] <=> $a['n']);

        // Countries are worth an album only when there is more than one.
        if (count($countries) > 1) {
            foreach ($countries as $code => $group) {
                $albums[] = [
                    'key' => 'country_'.$code,
                    'type' => 'country',
                    'section' => 'places',
                    'count' => $group['n'],
                    'cover_id' => $group['cover'] ?? $group['any'],
                    'place' => ['country' => (string) $code],
                ];
            }
        }

        krsort($years);

        foreach ($years as $year => $group) {
            $albums[] = [
                'key' => 'year_'.$year,
                'type' => 'year',
                'section' => 'years',
                'count' => $group['n'],
                'cover_id' => $group['cover'] ?? $group['any'],
                'year' => (int) $year,
            ];
        }

        foreach (self::KIND_ALBUMS as $kind) {
            if (! isset($kinds[$kind])) {
                continue;
            }

            $albums[] = [
                'key' => 'kind_'.$kind,
                'type' => 'kind',
                'section' => 'kinds',
                'count' => $kinds[$kind]['n'],
                'cover_id' => $kinds[$kind]['cover'] ?? $kinds[$kind]['any'],
                'kind' => $kind,
            ];
        }

        uasort($cameras, fn ($a, $b) => $b['n'] <=> $a['n']);

        foreach (array_slice($cameras, 0, self::CAMERAS_MAX, true) as $camera => $group) {
            if ($group['n'] < self::GROUP_MIN) {
                continue;
            }

            [$make, $model] = explode("\t", (string) $camera, 2);

            $albums[] = [
                'key' => 'camera_'.self::encodeCamera($make, $model),
                'type' => 'camera',
                'section' => 'cameras',
                'count' => $group['n'],
                'cover_id' => $group['cover'] ?? $group['any'],
                'camera' => ['make' => $make !== '' ? $make : null, 'model' => $model !== '' ? $model : null],
            ];
        }

        return $albums;
    }

    /**
     * Runs of consecutive "away" days: most geotagged photos of the day far
     * from home. One day without geotagged photos (or without photos) may
     * sit between two away days; a day at home ends the run.
     *
     * @param  array<string, array<string, mixed>>  $days
     * @return list<array{from: string, to: string, n: int, cover: ?string, places: array<int, int>, countries: array<string, int>}>
     */
    private function trips(array $days, bool $hasHome): array
    {
        if (! $hasHome) {
            return [];
        }

        ksort($days);
        $trips = [];
        $run = null;
        $previous = null;

        $close = function (?array $run) use (&$trips): void {
            if ($run === null) {
                return;
            }

            $length = (int) CarbonImmutable::parse($run['from'])->diffInDays(CarbonImmutable::parse($run['to'])) + 1;

            if ($run['n'] >= self::TRIP_MIN_PHOTOS && ($length >= 2 || $run['n'] >= self::TRIP_MIN_PHOTOS_ONE_DAY)) {
                $trips[] = $run;
            }
        };

        foreach ($days as $day => $stats) {
            $away = $stats['geo'] > 0 && $stats['geo'] <= $stats['far'] * 2;
            $atHome = $stats['geo'] > 0 && ! $away;

            if ($run !== null) {
                $gap = (int) CarbonImmutable::parse($previous)->diffInDays(CarbonImmutable::parse($day));

                // A home day, or more than one day without photos, ends it.
                if ($atHome || $gap > 2) {
                    $close($run);
                    $run = null;
                }
            }

            if ($away) {
                $run ??= ['from' => $day, 'to' => $day, 'n' => 0, 'cover' => null, 'places' => [], 'countries' => [], 'pending' => 0];
                $run['to'] = $day;
                $run['n'] += $stats['n'] + $run['pending'];
                $run['pending'] = 0;
                $run['cover'] ??= $stats['far_cover'] ?? $stats['cover'];

                foreach ($stats['places'] as $place => $n) {
                    $run['places'][$place] = ($run['places'][$place] ?? 0) + $n;
                }

                foreach ($stats['countries'] as $code => $n) {
                    $run['countries'][$code] = ($run['countries'][$code] ?? 0) + $n;
                }
            } elseif ($run !== null) {
                // An undecided day: part of the trip only if another away day follows.
                $run['pending'] += $stats['n'];
            }

            $previous = $day;
        }

        $close($run);

        return array_map(function (array $trip) {
            unset($trip['pending']);

            return $trip;
        }, $trips);
    }

    /**
     * The place a trip is named after: the city of most of its far photos,
     * else its country.
     *
     * @param  array<string, mixed>  $trip
     * @param  array<int, array{0: ?string, 1: ?string, 2: ?string}>  $names
     * @return array<string, mixed>|null
     */
    private function tripPlace(array $trip, array $names): ?array
    {
        $total = array_sum($trip['places']);

        if ($total > 0) {
            arsort($trip['places']);
            $top = array_key_first($trip['places']);

            if ($trip['places'][$top] * 2 >= $total) {
                return $this->placeOf((int) $top, $names);
            }
        }

        if ($trip['countries'] !== []) {
            arsort($trip['countries']);

            return ['country' => (string) array_key_first($trip['countries'])];
        }

        return null;
    }

    /**
     * @param  array<int, array{0: ?string, 1: ?string, 2: ?string}>  $names
     * @return array{id: int, city: ?string, city_it: ?string, country: ?string}
     */
    private function placeOf(int $placeId, array $names): array
    {
        [$city, $cityIt, $country] = $names[$placeId] ?? [null, null, null];

        return ['id' => $placeId, 'city' => $city, 'city_it' => $cityIt, 'country' => $country];
    }

    /** @param list<array<string, mixed>> $trips */
    private function inTrip(string $day, array $trips): bool
    {
        foreach ($trips as $trip) {
            if ($day >= $trip['from'] && $day <= $trip['to']) {
                return true;
            }
        }

        return false;
    }

    // ── Presentation ────────────────────────────────────────────────────

    /**
     * Every album to show, in sections, with title and cover, memories
     * first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $userId, ?string $locale = null, ?callable $cover = null): array
    {
        $albums = [...$this->memories($userId), ...$this->cached($userId)['albums']];

        return $this->present($albums, $locale, $cover);
    }

    /**
     * The cover as the web app shows it; the API passes its own.
     *
     * @return array{id: string, kind: string, thumb_url: ?string}
     */
    public static function webCover(File $file): array
    {
        return ['id' => (string) $file->id, 'kind' => Albums::kind($file), 'thumb_url' => $file->thumbUrl()];
    }

    /**
     * Title, subtitle data and cover of album definitions.
     *
     * @param  list<array<string, mixed>>  $albums
     * @param  (callable(File): array<string, mixed>)|null  $cover  presents a cover (default: webCover)
     * @return list<array<string, mixed>>
     */
    public function present(array $albums, ?string $locale = null, ?callable $cover = null): array
    {
        $cover ??= self::webCover(...);
        $ids = array_values(array_unique(array_filter(array_map(fn ($a) => $a['cover_id'] ?? null, $albums))));
        $covers = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (File::query()->whereIn('id', $chunk)->get(['id', 'type', 'mime_type', 'size', 'disk_path', 'thumb_path', 'is_trashed']) as $file) {
                $covers[(string) $file->id] = $file;
            }
        }

        return array_map(function (array $album) use ($covers, $locale, $cover) {
            $file = $covers[$album['cover_id'] ?? ''] ?? null;

            return [
                'key' => $album['key'],
                'type' => $album['type'],
                'section' => $album['section'],
                'title' => $this->title($album, $locale),
                'count' => (int) $album['count'],
                'from' => $album['from'] ?? null,
                'to' => $album['to'] ?? null,
                'cover' => $file === null ? null : $cover($file),
            ];
        }, $albums);
    }

    /** @param array<string, mixed> $album */
    public function title(array $album, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $italian = PhotoFields::italian($locale);
        $lang = $italian ? 'it' : 'en';

        return match ($album['type']) {
            'trip' => $this->tripTitle($album, $lang),
            'event' => $this->eventTitle($album, $lang),
            'year_ago' => (string) trans('photos.year_ago', [], $lang),
            'on_this_day' => (string) trans('photos.on_this_day', [], $lang),
            'city' => $this->placeName($album['place'] ?? null, $lang) ?? '?',
            'country' => $this->geocoder->countryName($album['place']['country'] ?? null, $lang) ?? '?',
            'year' => (string) $album['year'],
            'kind' => (string) trans('photos.kinds.'.$album['kind'], [], $lang),
            'camera' => trim(($album['camera']['make'] ?? '').' '.($album['camera']['model'] ?? '')),
            default => (string) $album['key'],
        };
    }

    /** @param array<string, mixed> $album */
    private function tripTitle(array $album, string $lang): string
    {
        $month = $this->localDate((string) $album['from'])->locale($lang)->translatedFormat('F Y');
        $place = $album['place'] ?? null;
        $name = $this->placeName($place, $lang);

        if ($name === null) {
            return (string) trans('photos.trip', ['month' => $month], $lang);
        }

        // Italian: "a Lisbona" for a city, "in Portogallo" for a country.
        $key = isset($place['city']) && $place['city'] !== null ? 'photos.trip_to_city' : 'photos.trip_to_country';

        return (string) trans($key, ['place' => $name, 'month' => $month], $lang);
    }

    /** @param array<string, mixed> $album */
    private function eventTitle(array $album, string $lang): string
    {
        $date = $this->localDate((string) $album['from'])->locale($lang)->translatedFormat($lang === 'it' ? 'j F Y' : 'F j, Y');
        $name = $this->placeName($album['place'] ?? null, $lang);

        return $name === null
            ? (string) trans('photos.event', ['date' => $date], $lang)
            : (string) trans('photos.event_at', ['place' => $name, 'date' => $date], $lang);
    }

    /** @param array<string, mixed>|null $place */
    private function placeName(?array $place, string $lang): ?string
    {
        if ($place === null) {
            return null;
        }

        $city = $lang === 'it' ? ($place['city_it'] ?? null) ?? ($place['city'] ?? null) : ($place['city'] ?? null);

        return $city ?? $this->geocoder->countryName($place['country'] ?? null, $lang);
    }

    // ── Memories (depend on today) ──────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function memories(int $userId): array
    {
        $today = CarbonImmutable::now($this->zone());
        $albums = [];

        foreach ([
            ['yearago_'.$today->subYear()->format('Y-m-d'), 'year_ago'],
            ['onthisday_'.$today->format('m-d'), 'on_this_day'],
        ] as [$key, $type]) {
            $query = $this->query($userId, $key);

            if ($query === null) {
                continue;
            }

            $count = (clone $query)->count();

            if ($count === 0) {
                continue;
            }

            $cover = (clone $query)->orderByRaw('case when files.thumb_path is null then 1 else 0 end')
                ->orderByDesc('files.taken_at')
                ->value('files.id');

            $albums[] = [
                'key' => $key,
                'type' => $type,
                'section' => 'memories',
                'count' => $count,
                'cover_id' => $cover,
            ];
        }

        return $albums;
    }

    // ── One album ───────────────────────────────────────────────────────

    /**
     * The album a key stands for, with its live count and cover, or null
     * for a key that is malformed or names nothing.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $userId, string $key, ?string $locale = null, ?callable $cover = null): ?array
    {
        $query = $this->query($userId, $key);

        if ($query === null) {
            return null;
        }

        $definition = null;

        foreach ($this->cached($userId)['albums'] as $album) {
            if ($album['key'] === $key) {
                $definition = $album;

                break;
            }
        }

        $definition ??= $this->describe($userId, $key);

        if ($definition === null) {
            return null;
        }

        $definition['count'] = (clone $query)->count();
        $definition['cover_id'] = (clone $query)
            ->orderByRaw('case when files.thumb_path is null then 1 else 0 end')
            ->orderByDesc('files.taken_at')
            ->value('files.id');

        return $this->present([$definition], $locale, $cover)[0];
    }

    /**
     * The definition of a key that is not in the cached list (a memory, a
     * trip from an older build, a small place).
     *
     * @return array<string, mixed>|null
     */
    private function describe(int $userId, string $key): ?array
    {
        [$type, $param] = array_pad(explode('_', $key, 2), 2, '');

        $base = ['key' => $key, 'count' => 0, 'cover_id' => null];

        switch ($type) {
            case 'yearago':
                return [...$base, 'type' => 'year_ago', 'section' => 'memories'];
            case 'onthisday':
                return [...$base, 'type' => 'on_this_day', 'section' => 'memories'];
            case 'year':
                return [...$base, 'type' => 'year', 'section' => 'years', 'year' => (int) $param];
            case 'kind':
                return [...$base, 'type' => 'kind', 'section' => 'kinds', 'kind' => $param];
            case 'country':
                return [...$base, 'type' => 'country', 'section' => 'places', 'place' => ['country' => $param]];
            case 'camera':
                $camera = self::decodeCamera($param);

                return $camera === null ? null : [...$base, 'type' => 'camera', 'section' => 'cameras', 'camera' => $camera];
            case 'city':
                $row = MediaMeta::query()->where('place_id', (int) $param)->first(['place_city', 'place_city_it', 'place_country']);

                return [...$base, 'type' => 'city', 'section' => 'places', 'place' => [
                    'id' => (int) $param, 'city' => $row?->place_city, 'city_it' => $row?->place_city_it, 'country' => $row?->place_country,
                ]];
            case 'trip':
            case 'event':
                [$from, $to] = $this->range($key) ?? [null, null];

                if ($from === null) {
                    return null;
                }

                $top = $this->query($userId, $key)?->join('media_metadata', 'media_metadata.file_id', '=', 'files.id')
                    ->whereNotNull('media_metadata.place_id')
                    ->toBase()
                    ->selectRaw('media_metadata.place_id as id, max(media_metadata.place_city) as city, '
                        .'max(media_metadata.place_city_it) as city_it, max(media_metadata.place_country) as country, count(*) as n')
                    ->groupBy('media_metadata.place_id')
                    ->orderByDesc('n')
                    ->first();

                return [...$base, 'type' => $type, 'section' => $type === 'trip' ? 'trips' : 'events',
                    'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(),
                    'place' => $top === null ? null : ['id' => (int) $top->id, 'city' => $top->city, 'city_it' => $top->city_it, 'country' => $top->country],
                ];
        }

        return null;
    }

    /**
     * The owner's dated photos and videos of an album key, or null for a
     * key that is not well formed.
     *
     * @return Builder<File>|null
     */
    public function query(int $userId, string $key): ?Builder
    {
        if (strlen($key) > 200 || preg_match('/\A[a-z]+_[A-Za-z0-9_\-]+\z/', $key) !== 1) {
            return null;
        }

        [$type, $param] = explode('_', $key, 2);
        $query = $this->media($userId)->whereNotNull('files.taken_at');

        switch ($type) {
            case 'trip':
            case 'event':
            case 'yearago':
            case 'year':
                $range = $this->range($key);

                if ($range === null) {
                    return null;
                }

                return $query->whereBetween('files.taken_at', [$this->db($range[0]), $this->db($range[1])]);

            case 'onthisday':
                if (preg_match('/\A(\d{2})-(\d{2})\z/', $param, $m) !== 1 || ! checkdate((int) $m[1], (int) $m[2], 2024)) {
                    return null;
                }

                $oldest = $this->media($userId)->min('files.taken_at');
                $first = $oldest === null ? (int) date('Y') : CarbonImmutable::parse((string) $oldest, 'UTC')->setTimezone($this->zone())->year;
                $now = CarbonImmutable::now($this->zone())->year;

                return $query->where(function (Builder $days) use ($first, $now, $m): void {
                    $days->whereRaw('1 = 0');

                    for ($year = $first; $year < $now; $year++) {
                        if (! checkdate((int) $m[1], (int) $m[2], $year)) {
                            continue;
                        }

                        $start = $this->dayStart(sprintf('%04d-%s-%s', $year, $m[1], $m[2]));
                        $days->orWhereBetween('files.taken_at', [$this->db($start), $this->db($start->addDay()->subSecond())]);
                    }
                });

            case 'city':
                if (preg_match('/\A\d{1,12}\z/', $param) !== 1) {
                    return null;
                }

                return $this->withMeta($query, fn (QueryBuilder $meta) => $meta->where('media_metadata.place_id', (int) $param));

            case 'country':
                if (preg_match('/\A[A-Z]{2}\z/', $param) !== 1) {
                    return null;
                }

                return $this->withMeta($query, fn (QueryBuilder $meta) => $meta->where('media_metadata.place_country', $param));

            case 'kind':
                if (! in_array($param, MediaMeta::KINDS, true)) {
                    return null;
                }

                return $param === 'video'
                    ? $query->whereRaw("lower(files.mime_type) like 'video/%'")
                    : $this->timeline->ofKind($query, [$param]);

            case 'camera':
                $camera = self::decodeCamera($param);

                if ($camera === null) {
                    return null;
                }

                return $this->withMeta($query, function (QueryBuilder $meta) use ($camera): void {
                    foreach (['make' => 'camera_make', 'model' => 'camera_model'] as $field => $column) {
                        $camera[$field] === null
                            ? $meta->whereNull('media_metadata.'.$column)
                            : $meta->where('media_metadata.'.$column, $camera[$field]);
                    }
                });
        }

        return null;
    }

    /**
     * The UTC range of a time-bound key.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function range(string $key): ?array
    {
        try {
            if (preg_match('/\Atrip_(\d{4}-\d{2}-\d{2})_(\d{4}-\d{2}-\d{2})\z/', $key, $m) === 1) {
                $from = $this->dayStart($m[1]);
                $to = $this->dayStart($m[2])->addDay()->subSecond();

                return $from->lte($to) && $from->diffInDays($to) <= 366 ? [$from, $to] : null;
            }

            if (preg_match('/\Aevent_(\d{1,11})_(\d{1,11})\z/', $key, $m) === 1) {
                $from = CarbonImmutable::createFromTimestamp((int) $m[1], 'UTC');
                $to = CarbonImmutable::createFromTimestamp((int) $m[2], 'UTC');

                return $from->lte($to) && $to->getTimestamp() - $from->getTimestamp() <= 86400 ? [$from, $to] : null;
            }

            if (preg_match('/\Ayearago_(\d{4}-\d{2}-\d{2})\z/', $key, $m) === 1) {
                $from = $this->dayStart($m[1]);

                return [$from, $from->addDay()->subSecond()];
            }

            if (preg_match('/\Ayear_(\d{4})\z/', $key, $m) === 1) {
                $from = $this->dayStart($m[1].'-01-01');

                return [$from, $this->dayStart(((int) $m[1] + 1).'-01-01')->subSecond()];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** @return Builder<File> */
    private function media(int $userId): Builder
    {
        return $this->timeline->query($userId);
    }

    /** @return Builder<File> */
    private function geotagged(int $userId): Builder
    {
        return $this->media($userId)
            ->join('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->whereNotNull('media_metadata.gps_lat')
            ->whereNotNull('media_metadata.gps_lng');
    }

    /**
     * @param  Builder<File>  $query
     * @return Builder<File>
     */
    private function withMeta(Builder $query, callable $where): Builder
    {
        return $query->whereExists(function (QueryBuilder $meta) use ($where): void {
            $meta->select(DB::raw(1))
                ->from('media_metadata')
                ->whereColumn('media_metadata.file_id', 'files.id');
            $where($meta);
        });
    }

    public static function encodeCamera(?string $make, ?string $model): string
    {
        return rtrim(strtr(base64_encode(($make ?? '')."\t".($model ?? '')), '+/', '-_'), '=');
    }

    /** @return array{make: ?string, model: ?string}|null */
    public static function decodeCamera(string $param): ?array
    {
        if ($param === '' || strlen($param) > 300) {
            return null;
        }

        $raw = base64_decode(strtr($param, '-_', '+/'), true);

        if (! is_string($raw) || ! str_contains($raw, "\t") || ! mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }

        [$make, $model] = explode("\t", $raw, 2);

        return ['make' => $make !== '' ? $make : null, 'model' => $model !== '' ? $model : null];
    }

    private function zone(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) config('tidebox.media_timezone', 'UTC') ?: 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /** Local midnight of a Y-m-d day, in UTC. */
    private function dayStart(string $day): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->zone())->utc();
    }

    private function localDate(string $iso): CarbonImmutable
    {
        return CarbonImmutable::parse($iso)->setTimezone($this->zone());
    }

    /** A date as the database stores files.taken_at (UTC, no offset). */
    private function db(CarbonImmutable $date): string
    {
        return $date->utc()->format('Y-m-d H:i:s');
    }
}
