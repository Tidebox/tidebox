<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The recovery key: the password of every restic repository this server
 * writes, generated here once and kept by the owner.
 *
 * It is 200 random bits written as 40 characters of an unambiguous base32
 * alphabet (no 0/O, 1/I/L, U), in ten groups of four: easy to read off a
 * printed sheet and to type back on a new computer, where normalise()
 * forgives spaces, missing dashes and lower case.
 *
 * Stored in server_settings ("backup_recovery_key") encrypted with APP_KEY.
 * Without it no snapshot can be opened, which is why the owner downloads it
 * when the first destination is added; Tidebox never sends it anywhere.
 */
final class RecoveryKey
{
    private const SETTING = 'backup_recovery_key';

    /** When the owner last downloaded or looked at the key (Settings > Backups). */
    private const SEEN = 'backup_recovery_key_seen';

    private const ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';

    private const GROUPS = 10;

    private const GROUP_LENGTH = 4;

    /** The key, or null when none was made yet. */
    public static function get(): ?string
    {
        $stored = DB::table('server_settings')->where('key', self::SETTING)->value('value');

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        $encrypted = json_decode($stored, true);

        return is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
    }

    public static function exists(): bool
    {
        return DB::table('server_settings')->where('key', self::SETTING)->exists();
    }

    /**
     * The key, made now when there is none.
     *
     * @return array{key: string, created: bool}
     */
    public static function ensure(): array
    {
        $existing = self::get();

        if ($existing !== null) {
            return ['key' => $existing, 'created' => false];
        }

        $key = self::generate();
        $now = now();

        // insertOrIgnore: two first destinations added at the same moment
        // keep one key, the one stored first.
        DB::table('server_settings')->insertOrIgnore([
            'key' => self::SETTING,
            'value' => json_encode(Crypt::encryptString($key)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stored = self::get();

        return ['key' => $stored ?? $key, 'created' => $stored === $key];
    }

    /** When the owner downloaded the key or looked at it in Settings > Backups, or null. */
    public static function seenAt(): ?string
    {
        $stored = DB::table('server_settings')->where('key', self::SEEN)->value('value');
        $at = is_string($stored) ? json_decode($stored, true) : null;

        return is_string($at) && $at !== '' ? $at : null;
    }

    public static function markSeen(): void
    {
        $now = now();

        DB::table('server_settings')->upsert(
            [['key' => self::SEEN, 'value' => json_encode($now->toIso8601String()), 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_at'],
        );
    }

    public static function generate(): string
    {
        $alphabet = self::ALPHABET;
        $chars = '';

        for ($i = 0; $i < self::GROUPS * self::GROUP_LENGTH; $i++) {
            $chars .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return implode('-', str_split($chars, self::GROUP_LENGTH));
    }

    /** A key typed by a person, in the form restic was given it; null when it cannot be one. */
    public static function normalise(string $typed): ?string
    {
        $chars = strtoupper((string) preg_replace('/[\s\-_.]+/', '', $typed));

        if (strlen($chars) !== self::GROUPS * self::GROUP_LENGTH
            || strspn($chars, self::ALPHABET) !== strlen($chars)) {
            return null;
        }

        return implode('-', str_split($chars, self::GROUP_LENGTH));
    }

    /**
     * The text of tidebox-recovery-key.txt.
     */
    public static function sheet(string $key, string $serverUrl): string
    {
        return implode("\n", [
            'Tidebox recovery key',
            '',
            $key,
            '',
            'Server: '.$serverUrl,
            'Made on: '.now('UTC')->format('Y-m-d'),
            '',
            'This key opens the backups of this Tidebox server. Without it they',
            'cannot be read, by you or by anyone else. Keep it away from the server:',
            'printed, in a password manager, or on another device.',
            '',
            'To restore the whole server on a new computer with Docker, run:',
            '  curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore',
            'It asks where the backups are, then for this key.',
            '',
        ]);
    }
}
