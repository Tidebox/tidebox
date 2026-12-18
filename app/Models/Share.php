<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A public link to one file or folder.
 *
 * permission: 'view' (no download button), 'download', or 'upload' (folders
 * only: visitors may add files but never see the folder's content).
 * password holds a bcrypt hash and never leaves the server. access_count
 * counts visits of the link page, uploads_count the files visitors stored
 * through an upload link.
 */
class Share extends Model
{
    use HasFactory, HasUuids;

    public const PERMISSIONS = ['view', 'download', 'upload'];

    protected $fillable = [
        'file_id',
        'token',
        'permission',
        'password',
        'expires_at',
        'access_count',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'access_count' => 'integer',
        'uploads_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Share $share) {
            if (empty($share->token)) {
                $share->token = Str::random(48);
            }
        });
    }

    // ── Scopes ──────────────────────────────────────────────────────────────

    /** Shares that still work: no expiry date, or one in the future. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('expires_at')
            ->orWhere('expires_at', '>', now()));
    }

    /** Shares of files that belong to the given user. */
    public function scopeOwnedBy(Builder $query, User|int|string|null $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->whereHas('file', fn (Builder $q) => $q->where('user_id', $userId));
    }

    // ── Relationships ───────────────────────────────────────────────────────

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** Uploads visitors opened through this link (upload links only). */
    public function uploadSessions(): HasMany
    {
        return $this->hasMany(UploadSession::class);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isPasswordProtected(): bool
    {
        return $this->password !== null;
    }

    /** Visitors may only add files; the folder's content stays hidden. */
    public function isUploadOnly(): bool
    {
        return $this->permission === 'upload';
    }

    /**
     * The address to hand out: on the dedicated share origin when one is
     * configured (tidebox.share_base_url), else on the application's own.
     */
    public function publicUrl(): string
    {
        $base = config('tidebox.share_base_url');
        $base = is_string($base) && trim($base) !== '' ? trim($base) : url('/');

        return rtrim($base, '/').'/s/'.$this->token;
    }

    /**
     * A short fingerprint of the current password, stored in the visitor's
     * session when they unlock the link. Changing or removing the password
     * changes (or voids) the fingerprint, so sessions unlocked with the old
     * password are locked out again. Null for a link without a password.
     */
    public function unlockFingerprint(): ?string
    {
        if ($this->password === null) {
            return null;
        }

        return substr(hash_hmac('sha256', (string) $this->password, (string) config('app.key')), 0, 16);
    }
}
