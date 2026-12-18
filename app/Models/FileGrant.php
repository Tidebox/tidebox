<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A file or folder of one account shared with another account of the same
 * server (App\Services\Sharing\FileAccess decides what it allows). The
 * shared tree stays the owner's; the row says who may see it and whether
 * they may also change it.
 *
 * @property string $id
 * @property string $file_id
 * @property int $owner_id
 * @property int $grantee_id
 * @property string $permission view | edit
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FileGrant extends Model
{
    use HasUuids;

    public const VIEW = 'view';

    public const EDIT = 'edit';

    public const PERMISSIONS = [self::VIEW, self::EDIT];

    protected $fillable = [
        'file_id',
        'owner_id',
        'grantee_id',
        'permission',
        'created_by',
    ];

    protected $casts = [
        'owner_id' => 'integer',
        'grantee_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function grantee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grantee_id');
    }
}
