<?php

namespace App\Models;

use App\Support\UserAgentSummary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One quick sign-in attempt: a signed-out browser asks to be signed in, a
 * signed-in phone (web page or paired app) approves or denies it.
 *
 *   pending  --approve-->  approved  --browser polls-->  consumed
 *      |  \--deny------->  denied
 *      \--2 minutes----->  expired
 *
 * The secret (43 base64url characters, 256 bits) only exists in the QR
 * code; the table keeps its SHA-256. The request is bound to the browser
 * session that created it: that session holds a random key whose hash is
 * session_hash, and only it may poll or consume the request.
 *
 * user_id is the account the browser will be signed in to. It is set when
 * the request is opened if the login page already had an e-mail typed in
 * that belongs to an account (the request is then "bound": only that
 * account can see it in the app's pending list and approve it), otherwise
 * it stays null until an account approves. Either way, once approved it
 * is the approving account.
 *
 * @property string $id
 * @property string $secret_hash
 * @property string $session_hash
 * @property int $match_number
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string $status
 * @property int|null $user_id
 * @property string|null $approved_by_device_id
 * @property int $failed_matches
 * @property Carbon|null $decided_at
 * @property Carbon|null $consumed_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read Device|null $approvedByDevice
 */
class LoginRequest extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const CONSUMED = 'consumed';

    public const EXPIRED = 'expired';

    /** How long a request can be approved, in seconds. */
    public const TTL = 120;

    /**
     * How long after expiry an approved request can still be picked up by
     * its browser, in seconds: an approval in the last second must not be
     * lost because the next poll comes two seconds later.
     */
    public const CONSUME_GRACE = 60;

    /**
     * Wrong match numbers accepted when the app also holds the secret (it
     * scanned the QR code and sends the number as an extra check) before
     * the request is denied.
     */
    public const MAX_FAILED_MATCHES = 3;

    /**
     * Wrong match numbers accepted when the app approves by id, from the
     * pending list, without the secret: the number is then the only proof
     * that the user sees the browser, so a single wrong guess (1 in 90)
     * ends the request.
     */
    public const MAX_FAILED_MATCHES_BY_ID = 1;

    /** Requests waiting at the same time, all browsers together. */
    public const MAX_PENDING = 200;

    /** Rows are deleted this many days after they expired. */
    public const RETENTION_DAYS = 30;

    protected $hidden = [
        'secret_hash',
        'session_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'match_number' => 'integer',
            'user_id' => 'integer',
            'failed_matches' => 'integer',
            'decided_at' => 'datetime',
            'consumed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    // ── Relationships ───────────────────────────────────────────────────────

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function approvedByDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'approved_by_device_id');
    }

    /**
     * Requests that can still be approved.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', self::PENDING)->where('expires_at', '>', now());
    }

    /**
     * Requests an account may see without the secret: those bound to it
     * and, while the installation has exactly one account, those bound to
     * nobody yet. With more accounts an unbound request could be anyone's:
     * only its secret (QR code, /q/ link) reaches it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        if (! self::unboundShared()) {
            return $query->where('user_id', $userId);
        }

        return $query->where(function (Builder $query) use ($userId): void {
            $query->whereNull('user_id')->orWhere('user_id', $userId);
        });
    }

    /** Whether the request belongs to (or will sign in) an account other than this one. */
    public function isForAnotherAccount(int $userId): bool
    {
        return $this->user_id !== null && (int) $this->user_id !== $userId;
    }

    /**
     * Whether an account may reach the request by id (pending list, approve
     * or deny without the secret): the same rule as scopeVisibleTo().
     */
    public function isVisibleTo(int $userId): bool
    {
        if ($this->user_id === null) {
            return self::unboundShared();
        }

        return (int) $this->user_id === $userId;
    }

    /**
     * Whether requests bound to nobody are shown to every paired device:
     * only while the installation has exactly one account (the old
     * single-owner behaviour).
     */
    public static function unboundShared(): bool
    {
        return User::query()->count() === 1;
    }

    // ── Secrets ─────────────────────────────────────────────────────────────

    public static function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Whether a string has the shape of a secret (checked before any query). */
    public static function isSecret(?string $value): bool
    {
        return $value !== null && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value) === 1;
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function findBySecret(?string $secret): ?self
    {
        if (! self::isSecret($secret)) {
            return null;
        }

        return self::query()->where('secret_hash', self::hashSecret((string) $secret))->first();
    }

    // ── State ───────────────────────────────────────────────────────────────

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }

    /**
     * The status as the user should see it: a pending request past its
     * expiry is expired even before anything wrote that down, and so is an
     * approved one the browser did not pick up in time.
     */
    public function effectiveStatus(): string
    {
        if ($this->status === self::PENDING && $this->isExpired()) {
            return self::EXPIRED;
        }

        if ($this->status === self::APPROVED && ! $this->canBeConsumed()) {
            return self::EXPIRED;
        }

        return $this->status;
    }

    public function canBeConsumed(): bool
    {
        return $this->status === self::APPROVED
            && $this->expires_at->copy()->addSeconds(self::CONSUME_GRACE)->gt(now());
    }

    public function secondsLeft(): int
    {
        return max(0, (int) ceil(now()->diffInSeconds($this->expires_at, false)));
    }

    /**
     * The little the pending list may say about a request before the app
     * proved it sees the browser (secret or correct match number): how old
     * it is and the browser family, never the IP, the system or the full
     * User-Agent.
     *
     * @return array<string, mixed>
     */
    public function summary(int $viewerId): array
    {
        $created = $this->created_at ?? now();

        return [
            'id' => $this->id,
            'browser_family' => UserAgentSummary::family($this->user_agent),
            'for_this_account' => $this->user_id !== null && (int) $this->user_id === $viewerId,
            'age_seconds' => max(0, (int) floor($created->diffInSeconds(now(), false))),
            'created_at' => $this->created_at?->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'expires_in' => $this->secondsLeft(),
        ];
    }

    /**
     * Who is asking, for the approval screens. The match number is left out
     * on purpose: callers add it only where showing it is safe.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'ip' => $this->ip,
            'browser' => UserAgentSummary::browser($this->user_agent),
            'system' => UserAgentSummary::system($this->user_agent),
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at?->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'expires_in' => $this->secondsLeft(),
        ];
    }
}
