<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;

/**
 * When the nightly backup runs (routes/schedule/backup.php), as chosen in
 * Settings > Backups: a time of day in the server's time zone, the one
 * chosen at the first run (tidebox.media_timezone), so "01:30" means
 * half past one where the owner lives, not in UTC.
 */
final class BackupSchedule
{
    public const DEFAULT_TIME = '01:30';

    /** The read-back check: Sundays, this many hours after the backup. */
    public const CHECK_DELAY_HOURS = 3;

    public static function time(): string
    {
        $time = trim((string) config('tidebox.backup.time', self::DEFAULT_TIME));

        return self::validTime($time) ? $time : self::DEFAULT_TIME;
    }

    public static function validTime(string $time): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    public static function timezone(): string
    {
        $zone = trim((string) config('tidebox.media_timezone'));

        return $zone !== '' && in_array($zone, timezone_identifiers_list(), true)
            ? $zone
            : (string) config('app.timezone', 'UTC');
    }

    /** The time of the weekly check, HH:MM. */
    public static function checkTime(): string
    {
        return CarbonImmutable::createFromFormat('H:i', self::time(), self::timezone())
            ->addHours(self::CHECK_DELAY_HOURS)
            ->format('H:i');
    }

    /** The next nightly run. */
    public static function next(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::timezone());
        [$hour, $minute] = array_map('intval', explode(':', self::time()));
        $next = $now->setTime($hour, $minute);

        return $next->lessThanOrEqualTo($now) ? $next->addDay() : $next;
    }
}
