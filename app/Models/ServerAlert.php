<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A problem of the server the admin is told about by e-mail, while it
 * lasts (App\Services\Alerts\AlertCenter). One row per problem:
 *
 *  - notified_at null: the e-mail about it has not gone out yet;
 *  - closed_at set: it is over, and the e-mail saying so has not gone out.
 *
 * The row is deleted once there is nothing left to say.
 *
 * @property int $id
 * @property string $key
 * @property string $kind
 * @property array<string, mixed> $data
 * @property Carbon $opened_at
 * @property Carbon|null $notified_at
 * @property Carbon|null $closed_at
 */
class ServerAlert extends Model
{
    protected $fillable = ['key', 'kind', 'data', 'opened_at', 'notified_at', 'closed_at'];

    protected $casts = [
        'data' => 'array',
        'opened_at' => 'datetime',
        'notified_at' => 'datetime',
        'closed_at' => 'datetime',
    ];
}
