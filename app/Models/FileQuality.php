<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Measured quality of a photo (App\Services\Duplicates\PhotoQuality).
 *
 * @property string $file_id
 * @property int $user_id
 * @property string|null $source_path
 * @property string|null $source preview, original or thumb
 * @property float|null $sharpness
 * @property float|null $brightness 0..1
 * @property float|null $dark fraction of crushed blacks
 * @property float|null $bright fraction of blown whites
 * @property float|null $contrast 0..1
 * @property int|null $score 0..100
 * @property string|null $error
 */
class FileQuality extends Model
{
    protected $table = 'file_quality';

    protected $primaryKey = 'file_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sharpness' => 'float',
            'brightness' => 'float',
            'dark' => 'float',
            'bright' => 'float',
            'contrast' => 'float',
            'score' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
