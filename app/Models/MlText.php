<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The text the ML task "ocr" read in a photo, see App\Services\Ml\MlTexts.
 *
 * @property string $file_id
 * @property int $user_id
 * @property string $model
 * @property string $text
 * @property int $lines
 */
class MlText extends Model
{
    protected $table = 'ml_texts';

    protected $primaryKey = 'file_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['file_id', 'user_id', 'model', 'text', 'lines', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'lines' => 'integer'];
    }
}
