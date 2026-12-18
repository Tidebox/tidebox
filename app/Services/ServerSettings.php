<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings of the whole server chosen in the browser (first-run wizard),
 * stored in server_settings and laid over the configuration read from the
 * environment. A setting never saved keeps its env value (and default).
 *
 * apply() runs when the application boots and before every queued job, so
 * web requests, artisan commands and a long-running worker all see the
 * saved values. Without the table (before the migration) nothing changes.
 */
final class ServerSettings
{
    private const CACHE_KEY = 'cloudspace:server-settings';

    /** Setting name => configuration key it overrides. */
    public const KEYS = [
        'media_timezone' => 'tidebox.media_timezone',
        'trash_retention_days' => 'tidebox.trash_retention_days',
        'versions_keep' => 'tidebox.versions_keep',
        // Settings > Storage: the space given to Tidebox (bytes).
        'storage_quota' => 'tidebox.storage_quota',
    ];

    public static function apply(): void
    {
        try {
            /** @var array<string, string> $stored */
            $stored = Cache::rememberForever(
                self::CACHE_KEY,
                fn (): array => DB::table('server_settings')->pluck('value', 'key')->all(),
            );
        } catch (Throwable) {
            return;
        }

        foreach (self::KEYS as $name => $configKey) {
            if (array_key_exists($name, $stored)) {
                config([$configKey => json_decode($stored[$name], true)]);
            }
        }
    }

    /**
     * Save some settings (names from KEYS; others are ignored) and apply
     * them to this process at once.
     *
     * @param  array<string, string|int|bool>  $values
     */
    public static function save(array $values): void
    {
        $now = now();
        $rows = [];

        foreach ($values as $name => $value) {
            if (array_key_exists($name, self::KEYS)) {
                $rows[] = ['key' => $name, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now];
            }
        }

        if ($rows === []) {
            return;
        }

        DB::table('server_settings')->upsert($rows, ['key'], ['value', 'updated_at']);
        Cache::forget(self::CACHE_KEY);
        self::apply();
    }
}
