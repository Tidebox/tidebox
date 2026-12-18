<?php

namespace App\Support;

use App\Models\File;
use App\Models\MediaMeta;
use App\Services\Geo\ReverseGeocoder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * The metadata fields of a photo item, exactly as docs/photo-metadata.md
 * defines them (the lightbox and the mobile app read these names): width,
 * height, media_kind, duration, camera, exposure, gps, place. taken_at is
 * sent by each presenter in its own date format. Unknown values are null.
 */
final class PhotoFields
{
    /**
     * @return array{width: ?int, height: ?int, media_kind: ?string, duration: ?float, camera: ?array<string, ?string>, exposure: ?array<string, mixed>, gps: ?array<string, ?float>, place: ?array<string, ?string>}
     */
    public static function of(File $file, ?string $locale = null): array
    {
        $meta = $file->relationLoaded('mediaMeta') ? $file->getRelation('mediaMeta') : null;

        return self::fromMeta($meta instanceof MediaMeta ? $meta : null, $locale);
    }

    /**
     * @return array{width: ?int, height: ?int, media_kind: ?string, duration: ?float, camera: ?array<string, ?string>, exposure: ?array<string, mixed>, gps: ?array<string, ?float>, place: ?array<string, ?string>}
     */
    public static function fromMeta(?MediaMeta $meta, ?string $locale = null): array
    {
        if ($meta === null) {
            return [
                'width' => null, 'height' => null, 'media_kind' => null, 'duration' => null,
                'camera' => null, 'exposure' => null, 'gps' => null, 'place' => null,
            ];
        }

        $width = $meta->width;
        $height = $meta->height;

        // Orientations 5-8 turn the picture a quarter: the sides swap.
        if ($meta->orientation !== null && $meta->orientation >= 5) {
            [$width, $height] = [$height, $width];
        }

        $camera = [
            'make' => $meta->camera_make,
            'model' => $meta->camera_model,
            'lens' => $meta->lens,
        ];

        $exposure = [
            'focal_length_mm' => $meta->focal_length,
            'aperture' => $meta->aperture,
            'exposure_time' => $meta->exposure_time,
            'iso' => $meta->iso,
            'flash' => $meta->flash,
        ];

        $gps = $meta->gps_lat !== null && $meta->gps_lng !== null
            ? ['lat' => $meta->gps_lat, 'lng' => $meta->gps_lng, 'alt' => $meta->gps_alt]
            : null;

        return [
            'width' => $width,
            'height' => $height,
            'media_kind' => $meta->media_kind,
            'duration' => $meta->duration,
            'camera' => self::allNull($camera) ? null : $camera,
            'exposure' => self::allNull($exposure) ? null : $exposure,
            'gps' => $gps,
            'place' => self::place($meta, $locale),
        ];
    }

    /**
     * @return array{city: ?string, region: ?string, country: ?string, country_code: ?string}|null
     */
    public static function place(MediaMeta $meta, ?string $locale = null): ?array
    {
        if ($meta->place_country === null && $meta->place_city === null) {
            return null;
        }

        $italian = self::italian($locale);

        return [
            'city' => $italian ? ($meta->place_city_it ?? $meta->place_city) : $meta->place_city,
            'region' => $italian ? ($meta->place_region_it ?? $meta->place_region) : $meta->place_region,
            'country' => app(ReverseGeocoder::class)->countryName($meta->place_country, $italian ? 'it' : 'en'),
            'country_code' => $meta->place_country,
        ];
    }

    /**
     * The mobile API has no locale middleware: its photo endpoints name
     * places in the language of Accept-Language (it or en, default en).
     */
    public static function useRequestLocale(Request $request): void
    {
        App::setLocale(self::requestLocale($request));
    }

    /** The language of Accept-Language for place names: it or en (default). */
    public static function requestLocale(Request $request): string
    {
        return $request->getPreferredLanguage(['en', 'it']) ?? 'en';
    }

    /** Whether names are wanted in Italian (the request locale when none is given). */
    public static function italian(?string $locale = null): bool
    {
        return str_starts_with(strtolower($locale ?? App::getLocale()), 'it');
    }

    /** @param array<string, mixed> $values */
    private static function allNull(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null) {
                return false;
            }
        }

        return true;
    }
}
