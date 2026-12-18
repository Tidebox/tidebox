<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use Throwable;
use WeakMap;

/**
 * Failure alerts for scheduled work, and the scheduler heartbeat.
 *
 * apply() gives every event of the schedule an onFailure hook (and
 * withoutOverlapping where an event forgot it). A failed task is reported
 * through notify(), which never throws:
 *
 *  1. it is logged as an error (storage/logs, daily in production);
 *  2. when the host notifier (/usr/local/sbin/app-notify.sh) is executable
 *     by the user running the scheduler, it is called directly;
 *  3. otherwise the alert is written to the spool directory
 *     storage/app/alerts/ as one small JSON file. The notifier is root-only
 *     on the production host, so this is the normal path there: the root
 *     health check (deploy/health.sh, every 5 minutes) forwards every
 *     spooled alert to app-notify.sh and deletes it.
 *
 * The heartbeat is a file the scheduler touches every 5 minutes
 * (routes/schedule/heartbeat.php). tidebox:doctor and deploy/health.sh
 * read its modification time: a stale heartbeat means schedule:work is not
 * running or every tick hangs.
 */
final class ScheduleAlerts
{
    /** The host notifier: app-notify.sh "<text>" [section] [origin]. */
    public const NOTIFIER = '/usr/local/sbin/app-notify.sh';

    /** Section the alerts are filed under in the management app. */
    public const SECTION = 'cloudspace';

    /** Spooled alerts beyond this many are dropped (and logged) so a failing task can never fill the disk. */
    public const SPOOL_MAX = 200;

    /** The heartbeat counts as stale after this many minutes. */
    public const HEARTBEAT_STALE_MINUTES = 15;

    /** Lines of task output quoted in an alert. */
    private const OUTPUT_LINES = 15;

    /** Characters of task output quoted in an alert. */
    private const OUTPUT_CHARS = 1500;

    /** @var WeakMap<Event, true>|null events that already carry the hook */
    private static ?WeakMap $hooked = null;

    /**
     * Give every scheduled event a failure alert, once.
     */
    public static function apply(Schedule $schedule): void
    {
        self::$hooked ??= new WeakMap;

        foreach ($schedule->events() as $event) {
            if (isset(self::$hooked[$event])) {
                continue;
            }
            self::$hooked[$event] = true;

            // Belt and braces for the rule "every scheduled command uses
            // withoutOverlapping": a closure without a name cannot have it.
            if (! $event->withoutOverlapping && (! $event instanceof CallbackEvent || $event->description)) {
                $event->withoutOverlapping();
            }

            // The Stringable $output parameter makes Laravel capture the
            // task output (storage/logs/schedule-*.log, rewritten every run).
            $event->onFailure(function (Event $event, Stringable $output): void {
                self::taskFailed($event, (string) $output);
            });
        }
    }

    /**
     * Report a failed scheduled task.
     */
    public static function taskFailed(Event $event, string $output = ''): void
    {
        $name = self::taskName($event);
        $text = "Tidebox: scheduled task failed: {$name} (exit code ".($event->exitCode ?? '?').')';

        $tail = self::tail($output);
        if ($tail !== '') {
            $text .= "\n".$tail;
        }

        self::notify($text, 'cloudspace:schedule:'.Str::slug(str_replace(':', ' ', $name)));
    }

    /**
     * Send an alert to the owner. Never throws.
     *
     * @param  string  $origin  stable label: a newer alert with the same origin replaces the older one on the phone
     */
    public static function notify(string $text, string $origin = 'cloudspace'): void
    {
        try {
            Log::error('[tidebox alert] '.$text, ['origin' => $origin]);
        } catch (Throwable) {
            // Logging must not stop the alert.
        }

        try {
            if (self::callNotifier($text, $origin)) {
                return;
            }
        } catch (Throwable) {
            // Fall through to the spool.
        }

        try {
            self::spool($text, $origin);
        } catch (Throwable $e) {
            try {
                Log::error('[tidebox alert] could not spool the alert: '.$e->getMessage());
            } catch (Throwable) {
                // Nothing left to try.
            }
        }
    }

    /** Directory of alerts waiting for deploy/health.sh. */
    public static function spoolPath(): string
    {
        return storage_path('app/alerts');
    }

    /** File the scheduler touches every 5 minutes. */
    public static function heartbeatPath(): string
    {
        return storage_path('app/scheduler-heartbeat');
    }

    /**
     * Record that the scheduler is alive (atomic replace, so a reader never
     * sees a half-written file).
     */
    public static function beat(): void
    {
        $path = self::heartbeatPath();
        $dir = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }

        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $body = json_encode([
            'at' => CarbonImmutable::now()->toIso8601String(),
            'pid' => getmypid(),
            'host' => gethostname() ?: null,
        ])."\n";

        if (@file_put_contents($tmp, $body) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new \RuntimeException("Cannot write the scheduler heartbeat {$path}.");
        }
    }

    /** When the scheduler last beat, or null when it never did. */
    public static function lastBeat(): ?CarbonImmutable
    {
        $path = self::heartbeatPath();
        clearstatcache(true, $path);
        $time = @filemtime($path);

        return $time === false ? null : CarbonImmutable::createFromTimestamp($time);
    }

    /**
     * A short, stable name of the task: the artisan command line, the
     * event description, or the shell command.
     */
    public static function taskName(Event $event): string
    {
        $command = (string) ($event->command ?? '');

        if ($command !== '' && preg_match("/(?:^|\\s)'?artisan'?\\s+(.+)$/", $command, $m)) {
            return trim($m[1]);
        }

        if (is_string($event->description) && $event->description !== '') {
            return $event->description;
        }

        return $command !== '' ? $command : 'scheduled closure';
    }

    private static function tail(string $output): string
    {
        $output = trim(str_replace("\r", '', $output));
        if ($output === '') {
            return '';
        }

        $lines = array_slice(explode("\n", $output), -self::OUTPUT_LINES);
        $tail = implode("\n", $lines);

        return mb_strlen($tail) > self::OUTPUT_CHARS
            ? '…'.mb_substr($tail, -self::OUTPUT_CHARS)
            : $tail;
    }

    private static function callNotifier(string $text, string $origin): bool
    {
        if (! is_file(self::NOTIFIER) || ! is_executable(self::NOTIFIER)) {
            return false;
        }

        // app-notify.sh always exits 0 (it queues on disk when the app is
        // down); a non-zero code means it could not even start.
        $result = Process::timeout(90)->run([self::NOTIFIER, $text, self::SECTION, $origin]);

        return $result->successful();
    }

    private static function spool(string $text, string $origin): void
    {
        $dir = self::spoolPath();

        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create the alert spool {$dir}.");
        }

        $pending = glob($dir.'/*.json') ?: [];
        if (count($pending) >= self::SPOOL_MAX) {
            Log::warning('[tidebox alert] spool full, alert dropped', ['origin' => $origin]);

            return;
        }

        // Wall-clock microseconds first, so the forwarder sends them in order.
        $name = sprintf('%d-%s.json', (int) (microtime(true) * 1_000_000), bin2hex(random_bytes(4)));
        $tmp = $dir.'/.'.$name.'.tmp';
        $body = json_encode([
            'text' => $text,
            'section' => self::SECTION,
            'origin' => $origin,
            'at' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($body === false || @file_put_contents($tmp, $body."\n") === false) {
            @unlink($tmp);

            throw new \RuntimeException("Cannot write to the alert spool {$dir}.");
        }

        @chmod($tmp, 0640);

        if (! @rename($tmp, $dir.'/'.$name)) {
            @unlink($tmp);

            throw new \RuntimeException("Cannot write to the alert spool {$dir}.");
        }
    }
}
