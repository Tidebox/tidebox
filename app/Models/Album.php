<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A photo album: a named set of the owner's photos and videos, taken from
 * any folder. The album only references the files (album_file); they stay
 * where they are, and deleting the album deletes no file.
 *
 * Files in the trash stay in the album table but are never listed, so
 * they come back when restored; a permanently deleted file leaves every
 * album through the foreign key cascade.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property string|null $cover_file_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read File|null $cover
 */
class Album extends Model
{
    use HasUuids;

    /** Longest album name, in characters. */
    public const NAME_MAX = 120;

    protected $fillable = [
        'name',
        'cover_file_id',
    ];

    protected $casts = [
        'user_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The cover chosen by the owner (null: the newest item is used). */
    public function cover(): BelongsTo
    {
        return $this->belongsTo(File::class, 'cover_file_id');
    }

    /**
     * Every file referenced by the album, trashed ones included; use
     * visibleFiles() for what the album shows.
     */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'album_file')
            ->using(AlbumFile::class)
            ->withPivot('added_at');
    }

    /** What the album shows: its photos and videos outside the trash. */
    public function visibleFiles(): BelongsToMany
    {
        return $this->files()
            ->where('files.is_trashed', false)
            ->where('files.type', 'file');
    }

    /** @param  Builder<Album>  $query */
    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('albums.user_id', $userId);
    }
}
