<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Where the recovery of files from a backup stands, per account: what the
 * backup service is reading ("reading": the list of backups, or the files
 * of one) and what it is recovering ("recovery"). Kept in the cache for the
 * page, which polls it; the files themselves never depend on it.
 *
 * Every request has a token. A job goes on only while its token is the
 * current one, so a request replaced by a newer one ends quietly.
 */
final class RecoveryState
{
    public const READING = 'reading';

    public const RECOVERY = 'recovery';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    private const KEEP = 7 * 86400;

    /** Seconds without a sign of life after which a stopped service is assumed. */
    private const SILENT = 45;

    /**
     * A new request, in place of the one before.
     *
     * @param  array<string, mixed>  $values
     * @return string its token
     */
    public static function begin(string $what, int $userId, array $values): string
    {
        $token = Str::random(24);
        self::put($what, $userId, $values + ['id' => Str::random(16), 'token' => $token, 'state' => self::QUEUED, 'code' => null, 'error' => null, 'since' => now()->toIso8601String()]);

        return $token;
    }

    /**
     * The state, as the page may see it, or null. What was left "running"
     * by a service that stopped is reported as failed, also when the service
     * is back and busy with something else.
     *
     * @param  array{state: string, progress: array<string, mixed>|null}  $activity  BackupActivity::now()
     * @return array<string, mixed>|null
     */
    public static function get(string $what, int $userId, array $activity): ?array
    {
        $state = self::raw($what, $userId);

        if ($state === null) {
            return null;
        }

        $elsewhere = $activity['state'] === 'idle'
            || ($state['state'] === self::RUNNING && ($activity['progress']['kind'] ?? null) !== 'recover');

        if (self::active($state) && $elsewhere && time() - (int) ($state['beat'] ?? 0) > self::SILENT) {
            // Should its job be alive after all, it ends at its next report.
            self::stop($what, $userId);
            $state = self::raw($what, $userId) ?? $state;
        }

        unset($state['beat']);

        return $state;
    }

    /**
     * Note how a request goes on. False when it is not the current one any
     * more: its job has to stop.
     *
     * @param  array<string, mixed>  $values
     */
    public static function update(string $what, int $userId, string $token, array $values): bool
    {
        $state = self::raw($what, $userId);

        if ($state === null || ($state['token'] ?? null) !== $token) {
            return false;
        }

        self::put($what, $userId, $values + $state);

        return true;
    }

    /**
     * Stop what goes on: the job loses its token and ends at its next
     * report. What it did so far stays in the state.
     */
    public static function stop(string $what, int $userId): void
    {
        $state = self::raw($what, $userId);

        if (self::active($state)) {
            self::put($what, $userId, ['token' => null, 'stopped' => $state['token'], 'state' => self::FAILED, 'code' => ResticException::CANCELLED] + $state);
        }
    }

    /**
     * Note how far a request got that ends early, stopped or failed: the
     * page tells what came back until then.
     *
     * @param  array<string, mixed>  $values
     */
    public static function conclude(string $what, int $userId, string $token, array $values): void
    {
        $state = self::raw($what, $userId);

        if ($state !== null && in_array($token, [$state['token'] ?? null, $state['stopped'] ?? null], true)) {
            self::put($what, $userId, array_diff_key($values, ['state' => 0, 'code' => 0]) + $state);
        }
    }

    public static function forget(string $what, int $userId): void
    {
        Cache::forget(self::key($what, $userId));
    }

    /** @param  array<string, mixed>|null  $state */
    public static function active(?array $state): bool
    {
        return in_array($state['state'] ?? null, [self::QUEUED, self::RUNNING], true);
    }

    /** @return array<string, mixed>|null */
    private static function raw(string $what, int $userId): ?array
    {
        $state = Cache::get(self::key($what, $userId));

        return is_array($state) ? $state : null;
    }

    /** @param  array<string, mixed>  $state */
    private static function put(string $what, int $userId, array $state): void
    {
        Cache::put(self::key($what, $userId), ['beat' => time()] + $state, self::KEEP);
    }

    private static function key(string $what, int $userId): string
    {
        return 'cloudspace:backup-'.$what.':'.$userId;
    }
}
