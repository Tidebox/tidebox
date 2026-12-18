<?php

namespace App\Models;

use Database\Factories\AppPasswordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A revocable secret one device or program uses instead of the account
 * password (WebDAV Basic auth). The account password, two-factor codes and
 * passkeys are never involved.
 *
 * The secret is 25 characters from a-z and 2-7 (5 bits each, 125 bits),
 * shown as five groups of five: "abcde-fghij-klmno-pqrst-uvwxy". Only the
 * SHA-256 of its canonical form (lower case, no dashes or spaces) is kept,
 * so the secret can be shown exactly once.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property string $hint
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property string|null $last_used_agent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AppPassword extends Model
{
    /** @use HasFactory<AppPasswordFactory> */
    use HasFactory;

    /** The 32 symbols a secret is made of (the RFC 4648 base32 alphabet, lower case). */
    public const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    public const LENGTH = 25;

    public const GROUP = 5;

    /** How many app passwords one account may have. */
    public const MAX_PER_USER = 20;

    public const NAME_MAX = 60;

    /** last_used_* is refreshed at most this often, in seconds. */
    public const USED_INTERVAL = 300;

    protected $fillable = [
        'name',
    ];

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
            'last_used_at' => 'datetime',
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

    // ── Secrets ─────────────────────────────────────────────────────────────

    /**
     * Create an app password for the user.
     *
     * @return array{0: self, 1: string} the stored model and the secret in
     *                                   its display form; the secret cannot
     *                                   be recovered afterwards
     */
    public static function issue(User $user, string $name): array
    {
        $secret = self::generateSecret();

        $appPassword = new self;
        $appPassword->name = $name;
        $appPassword->user_id = $user->getKey();
        $appPassword->token_hash = self::hashSecret($secret);
        $appPassword->hint = substr($secret, 0, self::GROUP);
        $appPassword->save();

        return [$appPassword, self::format($secret)];
    }

    /**
     * The app password a typed secret belongs to, or null. Dashes, spaces
     * and letter case are ignored. One lookup on the unique token_hash
     * index; anything that cannot be a secret (the account password, for
     * instance) is rejected without a query.
     */
    public static function findByPlain(?string $plain): ?self
    {
        $secret = self::canonical($plain);

        if ($secret === null) {
            return null;
        }

        return self::query()->where('token_hash', self::hashSecret($secret))->first();
    }

    /**
     * Lower case without dashes or white space, or null when the result is
     * not 25 characters of the secret alphabet.
     */
    public static function canonical(?string $plain): ?string
    {
        if ($plain === null || strlen($plain) > 4 * self::LENGTH) {
            return null;
        }

        $secret = strtolower((string) preg_replace('/[\s\-]+/', '', $plain));

        return preg_match('/\A[a-z2-7]{'.self::LENGTH.'}\z/', $secret) === 1 ? $secret : null;
    }

    /** "abcdefghij..." to "abcde-fghij-...". */
    public static function format(string $secret): string
    {
        return implode('-', str_split($secret, self::GROUP));
    }

    private static function generateSecret(): string
    {
        $secret = '';
        $last = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < self::LENGTH; $i++) {
            $secret .= self::ALPHABET[random_int(0, $last)];
        }

        return $secret;
    }

    private static function hashSecret(string $canonical): string
    {
        return hash('sha256', $canonical);
    }

    // ── Usage ───────────────────────────────────────────────────────────────

    /**
     * Remember when and from where the password was last used. A syncing
     * client sends many requests per second, so the row is written at most
     * once every USED_INTERVAL seconds. updated_at is left alone.
     */
    public function markUsed(?string $ip = null, ?string $userAgent = null): void
    {
        if ($this->last_used_at !== null && $this->last_used_at->gt(now()->subSeconds(self::USED_INTERVAL))) {
            return;
        }

        $ip = $ip === null ? null : trim($ip);
        $userAgent = $userAgent === null ? null : self::cleanAgent($userAgent);

        $this->timestamps = false;

        try {
            $this->forceFill([
                'last_used_at' => now(),
                'last_used_ip' => $ip === null || $ip === '' ? null : substr($ip, 0, 45),
                'last_used_agent' => $userAgent === '' ? null : $userAgent,
            ])->saveQuietly();
        } finally {
            $this->timestamps = true;
        }
    }

    /** A client-supplied header: keep it printable, valid UTF-8 and short. */
    private static function cleanAgent(string $userAgent): string
    {
        $userAgent = mb_scrub($userAgent, 'UTF-8');
        $userAgent = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $userAgent);

        return mb_substr(trim($userAgent), 0, 255);
    }
}
