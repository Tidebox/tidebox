<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The owner's choices in Settings > Intelligence.
 *
 * @property int $user_id
 * @property list<string>|null $tasks the tasks switched on; null: the defaults
 * @property bool $paused
 */
class MlSetting extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tasks' => 'array',
            'paused' => 'boolean',
        ];
    }
}
