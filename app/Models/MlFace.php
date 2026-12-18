<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A face found in a photo by the ML task "faces", see
 * App\Services\Ml\MlFaces.
 *
 * @property int $id
 * @property string $file_id
 * @property int $user_id
 * @property int|null $person_id
 * @property bool $manual placed by the owner: grouping never moves it
 * @property int $box_x
 * @property int $box_y
 * @property int $box_w
 * @property int $box_h
 * @property int $picture_w
 * @property int $picture_h
 * @property float $score
 * @property float $sharpness
 * @property string $model
 * @property string $vector base64 float32, L2-normalised
 * @property string|null $crop base64 WebP of the face
 */
class MlFace extends Model
{
    protected $table = 'ml_faces';

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['vector', 'crop'];

    protected function casts(): array
    {
        return [
            'manual' => 'boolean',
            'score' => 'float',
            'sharpness' => 'float',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MlPerson, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(MlPerson::class, 'person_id');
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
