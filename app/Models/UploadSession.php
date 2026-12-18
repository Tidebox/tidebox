<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One resumable upload: where the file goes, how many bytes the server has
 * and, once complete, which file it became. A session with a share_id was
 * opened by a visitor of an upload-only link (user_id is then the owner of
 * the shared folder, guest_key the visitor's). uploaded_by is set when
 * another account uploads into a folder shared with it for editing
 * (user_id is then the folder's owner). Driven by
 * App\Services\UploadSessionService. device_id / client_key / client_label
 * say which client is uploading (App\Services\UploadSource), for the live
 * activity of the web app.
 *
 * @property string $id
 * @property int $user_id
 * @property string|null $parent_id
 * @property string $name
 * @property string|null $mime
 * @property int $size
 * @property int $received
 * @property Carbon|null $client_modified_at
 * @property string|null $on_conflict
 * @property string|null $hash_state
 * @property string|null $sha256
 * @property string|null $thumb_path
 * @property string|null $blob_path
 * @property string|null $file_id
 * @property string|null $outcome
 * @property Carbon|null $completed_at
 * @property string|null $share_id
 * @property string|null $guest_key
 * @property string|null $device_id
 * @property string|null $client_key
 * @property string|null $client_label
 * @property string|null $error
 * @property int|null $uploaded_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class UploadSession extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'parent_id',
        'name',
        'mime',
        'size',
        'received',
        'client_modified_at',
        'on_conflict',
        'hash_state',
        'sha256',
        'thumb_path',
        'blob_path',
        'file_id',
        'outcome',
        'completed_at',
        'share_id',
        'guest_key',
        'expected_sha256',
        'replace_etag',
        'device_id',
        'client_key',
        'client_label',
        'error',
        'uploaded_by',
    ];

    protected $hidden = ['hash_state', 'guest_key'];

    protected $casts = [
        'user_id' => 'integer',
        'uploaded_by' => 'integer',
        'size' => 'integer',
        'received' => 'integer',
        'client_modified_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** The paired device that opened the upload (null: a browser or a link visitor). */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** The upload-only link a visitor's upload came through (null: the owner's own upload). */
    public function share(): BelongsTo
    {
        return $this->belongsTo(Share::class);
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }

    /** Whether every byte has arrived (the upload may still need finalizing). */
    public function isFullyReceived(): bool
    {
        return (int) $this->received >= (int) $this->size;
    }
}
