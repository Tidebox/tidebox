<?php

namespace App\Services;

use App\Models\File;
use App\Models\MediaFacts;
use App\Models\MediaMeta;
use App\Services\Geo\ReverseGeocoder;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Keeps media_metadata in step with the photos and videos (see
 * docs/photo-metadata.md): reads a file with MediaInspector, places it
 * with ReverseGeocoder and writes its row. Used by the queued
 * App\Jobs\InspectMedia (new content) and tidebox:media-scan (backfill).
 *
 * A row records the blob it was read from (source_path); a file whose
 * blob changed since is "stale" and read again. Writing never touches the
 * files row (no updated_at, no model events).
 */
class MediaInspection
{
    public function __construct(
        private readonly MediaInspector $inspector,
        private readonly ReverseGeocoder $geocoder,
        private readonly BlobStore $blobs,
    ) {}

    /**
     * Inspect one photo or video and write its row. Returns the row, or
     * null when the file is not gallery media or its content is not on
     * this machine (nothing is written then).
     *
     * @param  string|null  $folder  name of the parent folder, when the caller already has it
     */
    public function inspect(File $file, ?string $folder = null): ?MediaMeta
    {
        if (! MediaMetadata::isMedia($file->type, $file->mime_type) || ! is_string($file->disk_path) || $file->disk_path === '') {
            return null;
        }

        try {
            if (! $this->blobs->isLocal()) {
                return null;
            }

            $absolute = $this->blobs->absolutePath($file->disk_path);
        } catch (Throwable) {
            return null;
        }

        if ($folder === null && $file->parent_id !== null) {
            $folder = File::query()->whereKey($file->parent_id)->value('name');
        }

        $info = $this->inspector->inspect($absolute, $file->mime_type, (string) $file->name, is_string($folder) ? $folder : null);

        return $this->write((string) $file->id, (string) $file->disk_path, $info);
    }

    /**
     * Write (insert or replace) the row of a file.
     *
     * @param  array<string, mixed>  $info  from MediaInspector::inspect()
     */
    public function write(string $fileId, ?string $sourcePath, array $info): MediaMeta
    {
        $columns = array_intersect_key($info, array_flip([
            'width', 'height', 'orientation', 'camera_make', 'camera_model', 'lens',
            'focal_length', 'aperture', 'exposure_time', 'iso', 'flash',
            'gps_lat', 'gps_lng', 'gps_alt', 'duration', 'video_codec', 'media_kind',
        ]));

        // A photo without a place has the one that came with it, if any.
        if (($columns['gps_lat'] ?? null) === null || ($columns['gps_lng'] ?? null) === null) {
            $facts = MediaFacts::choose(MediaFacts::query()->where('file_id', $fileId)->get(), $sourcePath);

            if ($facts !== null && $facts->hasPlace()) {
                $columns = [...$columns, 'gps_lat' => $facts->gps_lat, 'gps_lng' => $facts->gps_lng, 'gps_alt' => $facts->gps_alt];
            }
        }

        $row = [
            ...$columns,
            ...$this->place($columns['gps_lat'] ?? null, $columns['gps_lng'] ?? null),
            'source_path' => $sourcePath,
            'inspected_at' => Carbon::now(),
        ];

        MediaMeta::query()->updateOrInsert(['file_id' => $fileId], $row);

        return MediaMeta::query()->findOrFail($fileId);
    }

    /**
     * The place columns of a position (all null without one, or when no
     * place lies within ReverseGeocoder::MAX_KM).
     *
     * @return array<string, mixed>
     */
    public function place(mixed $lat, mixed $lng): array
    {
        $none = [
            'place_id' => null, 'place_city' => null, 'place_city_it' => null,
            'place_region' => null, 'place_region_it' => null, 'place_country' => null,
        ];

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return $none;
        }

        $place = $this->geocoder->lookup((float) $lat, (float) $lng);

        if ($place === null) {
            return $none;
        }

        return [
            'place_id' => $place['id'],
            'place_city' => mb_substr($place['city'], 0, 128),
            'place_city_it' => $place['city_it'] === null ? null : mb_substr($place['city_it'], 0, 128),
            'place_region' => $place['region'] === null ? null : mb_substr($place['region'], 0, 128),
            'place_region_it' => $place['region_it'] === null ? null : mb_substr($place['region_it'], 0, 128),
            'place_country' => $place['country'],
        ];
    }
}
