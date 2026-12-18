<?php

namespace App\Models;

use App\Support\FilePaths;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A phone (or, later, the native app) paired with an account through
 * Settings > Connections > Devices.
 *
 * The device authenticates API calls with a bearer token: "csd_" followed
 * by 43 base64url characters (256 random bits). Only the SHA-256 of the
 * whole token is stored, so it is handed out exactly once, in the pairing
 * response. Revoking a device keeps the row (revoked_at) so the app can be
 * told it was signed out, and deletes the WebDAV app password issued with
 * it.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property string $platform one of PLATFORMS
 * @property string $token_hash
 * @property int|null $app_password_id
 * @property Carbon|null $last_used_at
 * @property string|null $last_ip
 * @property Carbon|null $revoked_at
 * @property array<string, mixed>|null $settings
 * @property string|null $backup_folder_id
 * @property Carbon|null $settings_updated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read AppPassword|null $appPassword
 */
class Device extends Model
{
    use HasUuids;

    public const TOKEN_PREFIX = 'csd_';

    /**
     * Platforms the pairing call accepts: phones, and the desktop client
     * (by operating system, or just "desktop").
     */
    public const PLATFORMS = ['android', 'ios', 'windows', 'macos', 'linux', 'desktop', 'other'];

    public const NAME_MAX = 60;

    /** Active (not revoked) devices one account may have. */
    public const MAX_PER_USER = 20;

    /** last_used_* is refreshed at most this often, in seconds. */
    public const USED_INTERVAL = 60;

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
            'app_password_id' => 'integer',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'settings' => 'array',
            'settings_updated_at' => 'datetime',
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
     * @return BelongsTo<AppPassword, $this>
     */
    public function appPassword(): BelongsTo
    {
        return $this->belongsTo(AppPassword::class);
    }

    /**
     * The camera backup folder the app chose (null when none, or when it
     * was deleted for good: the key is nulled on delete).
     *
     * @return BelongsTo<File, $this>
     */
    public function backupFolder(): BelongsTo
    {
        return $this->belongsTo(File::class, 'backup_folder_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    // ── Tokens ──────────────────────────────────────────────────────────────

    /**
     * Create a device for the user.
     *
     * @return array{0: self, 1: string} the stored device and its bearer
     *                                   token, which cannot be recovered
     *                                   afterwards
     */
    public static function issue(User $user, string $name, string $platform, ?AppPassword $appPassword = null): array
    {
        $token = self::TOKEN_PREFIX.self::base64url(random_bytes(32));

        $device = new self;
        $device->user_id = (int) $user->getKey();
        $device->name = $name;
        $device->platform = in_array($platform, self::PLATFORMS, true) ? $platform : 'other';
        $device->token_hash = self::hashToken($token);
        $device->app_password_id = $appPassword?->getKey();
        $device->save();

        return [$device, $token];
    }

    /**
     * The device a bearer token belongs to, revoked or not, or null. One
     * lookup on the unique token_hash index; anything that does not have
     * the shape of a token is rejected without a query.
     */
    public static function findByToken(?string $token): ?self
    {
        if ($token === null || preg_match('/\A'.self::TOKEN_PREFIX.'[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
            return null;
        }

        return self::query()->where('token_hash', self::hashToken($token))->first();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    // ── State ───────────────────────────────────────────────────────────────

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Revoke the device: its token is refused from the next request on, and
     * the WebDAV app password issued with it is deleted. Idempotent.
     */
    public function revoke(): void
    {
        DB::transaction(function (): void {
            /** @var self|null $fresh */
            $fresh = self::query()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return;
            }

            if ($fresh->app_password_id !== null) {
                AppPassword::query()
                    ->whereKey($fresh->app_password_id)
                    ->where('user_id', $fresh->user_id)
                    ->delete();
            }

            $fresh->forceFill([
                'revoked_at' => $fresh->revoked_at ?? now(),
                'app_password_id' => null,
            ])->save();

            $this->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Remember when and from where the device was last seen. An app polls
     * often, so the row is written at most once every USED_INTERVAL
     * seconds; updated_at is left alone.
     */
    public function markUsed(?string $ip): void
    {
        if ($this->last_used_at !== null && $this->last_used_at->gt(now()->subSeconds(self::USED_INTERVAL))) {
            return;
        }

        $ip = $ip === null ? null : trim($ip);

        $this->timestamps = false;

        try {
            $this->forceFill([
                'last_used_at' => now(),
                'last_ip' => $ip === null || $ip === '' ? null : substr($ip, 0, 45),
            ])->saveQuietly();
        } finally {
            $this->timestamps = true;
        }
    }

    /**
     * The settings the app keeps on the server, as GET
     * /api/v1/devices/current/settings shows them: the stored document,
     * with camera_backup.folder_id, folder_path and folder_status worked
     * out from the backup folder column.
     *
     * folder_status: ok, trashed (the folder is in the trash), missing
     * (it was deleted for good; folder_id is then null), or null when no
     * folder was ever chosen.
     *
     * @return array<string, mixed>
     */
    public function settingsSummary(): array
    {
        $settings = is_array($this->settings) ? $this->settings : [];
        $backup = is_array($settings['camera_backup'] ?? null) ? $settings['camera_backup'] : null;
        $chosen = is_string($backup['folder_id'] ?? null) ? $backup['folder_id'] : null;

        if ($backup === null && $this->backup_folder_id === null) {
            return $settings;
        }

        $backup ??= [];
        $folder = $this->backup_folder_id === null ? null : $this->backupFolder()->first(['id', 'user_id', 'parent_id', 'name', 'type', 'is_trashed']);

        $backup['folder_id'] = $folder?->id;
        $backup['folder_path'] = $folder === null ? null : FilePaths::ofFolder((string) $folder->id);
        $backup['folder_status'] = match (true) {
            $folder !== null => $folder->is_trashed ? 'trashed' : 'ok',
            $chosen !== null => 'missing',
            default => null,
        };

        $settings['camera_backup'] = $backup;

        return $settings;
    }

    /**
     * What the settings page and the API show about a device.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'platform' => $this->platform,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_ip' => $this->last_ip,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
        ];
    }
}
