<?php

namespace App\Services\Alerts;

use App\Mail\AlertMail;
use App\Models\ServerAlert;
use App\Services\Mail\MailFailed;
use App\Services\Mail\MailServer;
use App\Services\Mail\Outbox;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * E-mails to the admin about problems of the server (docs/email.md).
 *
 * run() (tidebox:alerts, every 15 minutes) compares what is wrong now with
 * what the admin already knows (server_alerts) and sends one e-mail with
 * what changed: a problem once when it appears and once when it is over,
 * never again while it lasts. What appears together goes together.
 *
 * An e-mail that could not be sent leaves the rows as they were, so the
 * next run tries again. Nothing is recorded while no mail server is set
 * up, and what was is forgotten: the first run after that reports what is
 * wrong then, also what an earlier mailbox was told.
 */
final class AlertCenter
{
    private const LOCK = 'cloudspace:alerts';

    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly BackupReadings $backups,
        private readonly SpaceReadings $space,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @return array{state: 'off'|'busy'|'quiet'|'sent'|'failed', problems: int, solved: int, error: ?string}
     */
    public function run(): array
    {
        if (! MailServer::configured()) {
            self::forget();

            return self::result('off');
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return self::result('busy');
        }

        try {
            $this->record($this->readings());

            return $this->report();
        } finally {
            $lock->release();
        }
    }

    /** Start again: everything that is wrong at the next run is new. */
    public static function forget(): void
    {
        ServerAlert::query()->delete();
    }

    /**
     * What every check says now, by group; null for a group that could not
     * be read. A group switched off on the page reads as an empty one.
     *
     * @return array<string, list<Reading>|null>
     */
    public function readings(): array
    {
        $groups = [];

        foreach (['backup' => $this->backups, 'space' => $this->space] as $group => $source) {
            try {
                $groups[$group] = config("tidebox.alerts.{$group}") ? $source->read() : [];
            } catch (Throwable $e) {
                report($e);
                $groups[$group] = null;
            }
        }

        return $groups;
    }

    /** @param  array<string, list<Reading>|null>  $groups */
    private function record(array $groups): void
    {
        $rows = ServerAlert::query()->get()->keyBy('key');
        $readings = collect($groups)->filter()->flatten(1)->keyBy(static fn (Reading $r): string => $r->key);

        foreach ($readings as $key => $reading) {
            /** @var ServerAlert|null $row */
            $row = $rows->get($key);

            if ($reading->state === Reading::PROBLEM) {
                if ($row === null) {
                    ServerAlert::query()->create([
                        'key' => $key,
                        'kind' => $reading->kind,
                        'data' => $reading->data,
                        'opened_at' => now(),
                    ]);
                } else {
                    // Back before anybody was told it was over, or still there.
                    $row->update(['kind' => $reading->kind, 'data' => $reading->data, 'closed_at' => null]);
                }
            } elseif ($reading->state === Reading::OK && $row !== null) {
                // Never told about it: nothing to take back.
                if ($row->notified_at === null) {
                    $row->delete();
                } elseif ($row->closed_at === null) {
                    $row->update(['data' => $reading->data + $row->data, 'closed_at' => now()]);
                }
            }
        }

        // No reading at all: the destination was removed or switched off,
        // or this kind of alert was. The problem is not solved, only no
        // longer watched, so nothing is sent.
        foreach ($rows as $key => $row) {
            if (! $readings->has($key) && ($groups[self::groupOf($key)] ?? null) !== null) {
                $row->delete();
            }
        }
    }

    /** @return array{state: 'quiet'|'sent'|'failed', problems: int, solved: int, error: ?string} */
    private function report(): array
    {
        /** @var Collection<int, ServerAlert> $rows */
        $rows = ServerAlert::query()->orderBy('opened_at')->orderBy('id')->get();
        $solved = $rows->whereNotNull('closed_at')->values();
        $new = $rows->whereNull('closed_at')->whereNull('notified_at')->values();
        $recipients = MailServer::alertRecipients();

        if (($new->isEmpty() && $solved->isEmpty()) || $recipients === []) {
            return self::result('quiet');
        }

        $plain = static fn (ServerAlert $row): array => ['kind' => $row->kind, 'data' => $row->data];

        try {
            $this->outbox->send(
                $recipients,
                new AlertMail($new->map($plain)->all(), $solved->map($plain)->all()),
                config('tidebox.alerts.locale') ?: null,
            );
        } catch (MailFailed $e) {
            Log::warning('An alert could not be sent by e-mail; it is tried again.', ['reason' => $e->reason, 'error' => $e->getMessage()]);

            return self::result('failed', $new->count(), $solved->count(), $e->getMessage());
        }

        ServerAlert::query()->whereKey($new->modelKeys())->update(['notified_at' => now()]);
        ServerAlert::query()->whereKey($solved->modelKeys())->delete();
        Log::info('Alert sent by e-mail.', ['problems' => $new->pluck('key')->all(), 'solved' => $solved->pluck('key')->all()]);

        return self::result('sent', $new->count(), $solved->count());
    }

    private static function groupOf(string $key): string
    {
        return str_starts_with($key, 'space:') ? 'space' : 'backup';
    }

    /** @return array{state: string, problems: int, solved: int, error: ?string} */
    private static function result(string $state, int $problems = 0, int $solved = 0, ?string $error = null): array
    {
        return compact('state', 'problems', 'solved', 'error');
    }
}
