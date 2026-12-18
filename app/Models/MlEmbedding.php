<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The picture vector of a photo (ML task "clip"), see
 * App\Services\Ml\MlEmbeddings.
 *
 * @property string $file_id
 * @property int $user_id
 * @property string $model
 * @property string $vector
 */
class MlEmbedding extends Model
{
    protected $table = 'ml_embeddings';

    protected $primaryKey = 'file_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['file_id', 'user_id', 'model', 'vector', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
