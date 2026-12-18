<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One-time pairing codes for Settings > Connections > Devices.
 *
 * A code is 32 characters from a-z and 2-7 (160 bits), valid for five
 * minutes, usable once, and kept in the cache only as its SHA-256. An
 * account has at most one live code: asking for a new one, or closing the
 * pairing dialog, throws the previous one away.
 */
final class DevicePairingCodes
{
    public const TTL = 300;

    public const LENGTH = 32;

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    /**
     * @return array{code: string, expires_at: int} the code and its expiry
     *                                              as a Unix timestamp
     */
    public function issue(User $user): array
    {
        $this->revoke($user);

        $code = '';
        $last = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        $hash = $this->hash($code);
        $expiresAt = now()->addSeconds(self::TTL)->getTimestamp();

        Cache::put($this->codeKey($hash), ['user_id' => (int) $user->getKey(), 'expires_at' => $expiresAt], self::TTL);
        Cache::put($this->userKey($user), $hash, self::TTL);

        return ['code' => $code, 'expires_at' => $expiresAt];
    }

    /** Throw away the account's live code, if any. */
    public function revoke(User $user): void
    {
        $previous = Cache::pull($this->userKey($user));

        if (is_string($previous) && $previous !== '') {
            Cache::forget($this->codeKey($previous));
        }
    }

    /** The account a code belongs to, without using it up; null when it is unknown or expired. */
    public function peek(?string $code): ?int
    {
        $hash = $this->hashTyped($code);

        return $hash === null ? null : $this->userIdFrom(Cache::get($this->codeKey($hash)));
    }

    /**
     * Use a code up. Returns the account it belongs to exactly once: two
     * phones racing with the same code cannot both pair.
     */
    public function consume(?string $code): ?int
    {
        $hash = $this->hashTyped($code);

        if ($hash === null) {
            return null;
        }

        try {
            return Cache::lock('devices:pair-lock:'.$hash, 10)->block(5, function () use ($hash): ?int {
                $userId = $this->userIdFrom(Cache::get($this->codeKey($hash)));

                if ($userId === null) {
                    return null;
                }

                Cache::forget($this->codeKey($hash));

                if (Cache::get('devices:pair-user:'.$userId) === $hash) {
                    Cache::forget('devices:pair-user:'.$userId);
                }

                return $userId;
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /** Lower case without spaces or dashes, or null when it cannot be a code. */
    public static function canonical(?string $code): ?string
    {
        if ($code === null || strlen($code) > 4 * self::LENGTH) {
            return null;
        }

        $code = strtolower((string) preg_replace('/[\s\-]+/', '', $code));

        return preg_match('/\A[a-z2-7]{'.self::LENGTH.'}\z/', $code) === 1 ? $code : null;
    }

    private function hashTyped(?string $code): ?string
    {
        $code = self::canonical($code);

        return $code === null ? null : $this->hash($code);
    }

    private function userIdFrom(mixed $entry): ?int
    {
        if (! is_array($entry) || ! isset($entry['user_id'], $entry['expires_at'])) {
            return null;
        }

        if ((int) $entry['expires_at'] <= now()->getTimestamp()) {
            return null;
        }

        return (int) $entry['user_id'];
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    private function codeKey(string $hash): string
    {
        return 'devices:pair:'.$hash;
    }

    private function userKey(User $user): string
    {
        return 'devices:pair-user:'.$user->getKey();
    }
}
