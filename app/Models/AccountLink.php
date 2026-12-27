<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A one-time link an admin creates under Settings > Users and hands out
 * by hand or, with a mail server set up, by e-mail:
 *
 *  - INVITE: /invite/{token} creates a new account with the role and the
 *    personal quota the admin chose; valid INVITE_DAYS days;
 *  - PASSWORD_RESET: /reset/{token} sets a new password for user_id;
 *    valid RESET_HOURS hours. "Forgot password?" makes one too (created_by
 *    null, valid REQUESTED_RESET_MINUTES), only ever sent by e-mail.
 *
 * The token is 32 random bytes in base64url (43 characters). Only its
 * SHA-256 is stored, so the link can be shown once; a lost invite link
 * is replaced by a new one (renew), which voids the old.
 *
 * @property string $id
 * @property string $kind
 * @property string $token_hash
 * @property int|null $user_id
 * @property int|null $created_by
 * @property string|null $email
 * @property string|null $name
 * @property bool $is_admin
 * @property int|null $storage_quota
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
class AccountLink extends Model
{
    use HasUuids;

    public const INVITE = 'invite';

    public const PASSWORD_RESET = 'password_reset';

    /** How long an invite link works. */
    public const INVITE_DAYS = 7;

    /** How long a password reset link works. */
    public const RESET_HOURS = 24;

    /** The same for a link somebody asked for with "Forgot password?". */
    public const REQUESTED_RESET_MINUTES = 60;

    /** Links are deleted this many days after they expired or were used. */
    public const RETENTION_DAYS = 30;

    /** Shape of a token in a route (anything else is a 404 before a query). */
    public const ROUTE_PATTERN = '[A-Za-z0-9_-]{43}';

    protected $hidden = [
        'token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'created_by' => 'integer',
            'is_admin' => 'boolean',
            'storage_quota' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Invites nobody used yet, expired or not (the admin can renew or
     * revoke an expired one until it is pruned).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpenInvites(Builder $query): Builder
    {
        return $query->where('kind', self::INVITE)->whereNull('used_at');
    }

    // ── Tokens ──────────────────────────────────────────────────────────────

    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Whether a string has the shape of a token (checked before any query). */
    public static function isToken(?string $value): bool
    {
        return $value !== null && preg_match('/\A'.self::ROUTE_PATTERN.'\z/', $value) === 1;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The link of that kind behind a token, whatever its state, or null.
     */
    public static function findByToken(string $kind, ?string $token): ?self
    {
        if (! self::isToken($token)) {
            return null;
        }

        return self::query()
            ->where('kind', $kind)
            ->where('token_hash', self::hashToken((string) $token))
            ->first();
    }

    // ── State ───────────────────────────────────────────────────────────────

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }

    /** Neither used nor expired. */
    public function isUsable(): bool
    {
        return $this->used_at === null && ! $this->isExpired();
    }
}
