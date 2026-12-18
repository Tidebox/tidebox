<?php

namespace App\Models;

use App\Events\Files\FileCreated;
use App\Events\Files\FileSaving;
use App\Events\Files\FileUpdated;
use App\Models\Concerns\FileContents;
use App\Models\Concerns\FileQuota;
use App\Models\Concerns\FileScopes;
use App\Models\Concerns\FileTreeOps;
use App\Models\Concerns\FileUrls;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A file or a folder of a user. Behaviour lives in the concerns; this class
 * holds only the table setup and the relations.
 *
 * Other code hooks into writes with listeners on the three events below
 * (auto-discovered from app/Listeners). Bulk query-builder writes fire none
 * of them.
 */
class File extends Model
{
    use FileContents, FileQuota, FileScopes, FileTreeOps, FileUrls, HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'parent_id',
        'name',
        'type',
        'mime_type',
        'size',
        'disk_path',
        'thumb_path',
        'sha256',
        'modified_at',
        'taken_at',
        'thumb_failed_at',
        'coalescable',
        'is_starred',
        'is_trashed',
        'trashed_at',
        'color',
        'icon',
    ];

    protected $casts = [
        'is_starred' => 'boolean',
        'is_trashed' => 'boolean',
        'coalescable' => 'boolean',
        'trashed_at' => 'datetime',
        'modified_at' => 'datetime',
        'taken_at' => 'datetime',
        'thumb_failed_at' => 'datetime',
        'size' => 'integer',
        // Set by the database (trigger files_rev), never by the application.
        'rev' => 'integer',
    ];

    protected $dispatchesEvents = [
        'saving' => FileSaving::class,
        'created' => FileCreated::class,
        'updated' => FileUpdated::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(File::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(File::class, 'parent_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(Share::class);
    }

    /** The accounts this item is shared with (people sharing). */
    public function grants(): HasMany
    {
        return $this->hasMany(FileGrant::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(FileVersion::class)->orderByDesc('version');
    }

    /** What the photo or video says about itself (docs/photo-metadata.md). */
    public function mediaMeta(): HasOne
    {
        return $this->hasOne(MediaMeta::class, 'file_id');
    }
}
