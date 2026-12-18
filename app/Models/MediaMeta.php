<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of media_metadata: what a photo or video says about itself and
 * where it was taken (see docs/photo-metadata.md). Written only by
 * App\Services\MediaInspection; read by the gallery presenters.
 *
 * @property string $file_id
 * @property string|null $source_path
 * @property int|null $width
 * @property int|null $height
 * @property int|null $orientation
 * @property string|null $camera_make
 * @property string|null $camera_model
 * @property string|null $lens
 * @property float|null $focal_length
 * @property float|null $aperture
 * @property float|null $exposure_time
 * @property int|null $iso
 * @property bool|null $flash
 * @property float|null $gps_lat
 * @property float|null $gps_lng
 * @property float|null $gps_alt
 * @property float|null $duration
 * @property string|null $video_codec
 * @property string $media_kind
 * @property int|null $place_id
 * @property string|null $place_city
 * @property string|null $place_city_it
 * @property string|null $place_region
 * @property string|null $place_region_it
 * @property string|null $place_country
 */
class MediaMeta extends Model
{
    public const KINDS = ['photo', 'video', 'screenshot', 'selfie', 'panorama', 'raw', 'live', 'animated', 'scan'];

    protected $table = 'media_metadata';

    protected $primaryKey = 'file_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'orientation' => 'integer',
            'focal_length' => 'float',
            'aperture' => 'float',
            'exposure_time' => 'float',
            'iso' => 'integer',
            'flash' => 'boolean',
            'gps_lat' => 'float',
            'gps_lng' => 'float',
            'gps_alt' => 'float',
            'duration' => 'float',
            'place_id' => 'integer',
            'inspected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class, 'file_id');
    }
}
