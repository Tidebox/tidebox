<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person: a group of faces (ML task "faces"), see
 * App\Services\Ml\MlFaces.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $name null until the owner names the person
 * @property bool $hidden
 * @property int|null $cover_face_id the face the owner chose as picture
 * @property string|null $vector_sum base64 float32, sum of the face vectors
 */
class MlPerson extends Model
{
    protected $table = 'ml_people';

    protected $guarded = [];

    protected $hidden = ['vector_sum'];

    protected function casts(): array
    {
        return ['hidden' => 'boolean'];
    }

    /** @return HasMany<MlFace, $this> */
    public function faces(): HasMany
    {
        return $this->hasMany(MlFace::class, 'person_id');
    }
}
