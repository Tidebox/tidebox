<?php

namespace App\Services\Alerts;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupActivity;
use App\Services\BackupService;
use Carbon\CarbonImmutable;

/**
 * Backups and the integrity of the stored files, from the same state
 * Settings > Backups shows (BackupService::status()).
 *
 * Only what is set up is watched. A destination that is off or was removed
 * gives no reading, which ends its problem without an e-mail.
 */
final class BackupReadings
{
    public function __construct(private readonly BackupService $backups) {}

    /** @return list<Reading> */
    public function read(): array
    {
        $status = $this->backups->status();
        $enabled = array_values(array_filter($status['destinations'], static fn (array $d): bool => $d['enabled']));
        $readings = [];

        foreach ($enabled as $destination) {
            array_push($readings, ...$this->destination($destination));
        }

        // With a destination the dump is a step of the backup, and its
        // failure is already the failure of every destination.
        if ($enabled === [] && ($dump = $this->dump($status)) !== null) {
            $readings[] = $dump;
        }

        $external = $status['external'];

        if ($external['state'] !== 'unconfigured') {
            $readings[] = $external['state'] === 'ok'
                ? Reading::ok('external', 'external')
                : Reading::problem('external', 'external', ['last_ok_at' => $external['at']]);
        }

        $check = $status['check'];
        $readings[] = match ($check['state']) {
            'problems' => Reading::problem('integrity', 'integrity', ['count' => $check['integrity'], 'at' => $check['at']]),
            'ok' => Reading::ok('integrity', 'integrity'),
            default => Reading::unknown('integrity', 'integrity'),
        };

        return $readings;
    }

    /**
     * @param  array<string, mixed>  $destination
     * @return list<Reading>
     */
    private function destination(array $destination): array
    {
        $key = 'backup:'.$destination['id'];
        $data = ['name' => $destination['name'], 'last_ok_at' => $destination['last_ok_at']];

        $backup = match ($destination['state']) {
            'failed' => Reading::problem($key, 'backup_failed', $data + [
                'at' => $destination['last_run']['started_at'] ?? null,
                'reason' => $destination['last_run']['error_code'] ?? null,
                'detail' => $destination['last_run']['error'] ?? null,
            ]),
            // A first backup can take longer than the limit: it is not late
            // while it is being made.
            'stale' => $this->running((int) $destination['id'])
                ? Reading::unknown($key, 'backup_stale')
                : Reading::problem($key, 'backup_stale', $data),
            'ok', 'warning' => Reading::ok($key, 'backup_failed', $data),
            default => Reading::unknown($key, 'backup_failed'),
        };

        $checkKey = 'backup-check:'.$destination['id'];
        $check = match ($destination['check']['state']) {
            'damaged' => Reading::problem($checkKey, 'backup_damaged', [
                'name' => $destination['name'],
                'at' => $destination['check']['at'],
                'detail' => $destination['check']['error'],
            ]),
            'ok', 'warning' => Reading::ok($checkKey, 'backup_damaged', ['name' => $destination['name']]),
            default => Reading::unknown($checkKey, 'backup_damaged'),
        };

        return [$backup, $check];
    }

    /**
     * The nightly database dump of a server without destinations, or null
     * when nothing makes one.
     *
     * @param  array<string, mixed>  $status
     */
    private function dump(array $status): ?Reading
    {
        $dump = $status['dump'];
        $data = [
            'last_ok_at' => $dump['last_ok_at'],
            // Not where a backup job of the host copies the files.
            'files_unsaved' => $status['external']['state'] === 'unconfigured',
        ];

        return match ($dump['state']) {
            'failed' => Reading::problem('dump', 'dump_failed', $data + [
                'at' => $dump['last_run']['finished_at'] ?? $dump['last_run']['started_at'] ?? null,
                'detail' => is_string($dump['last_run']['error'] ?? null) ? $dump['last_run']['error'] : null,
            ]),
            'stale' => Reading::problem('dump', 'dump_stale', $data),
            'ok' => Reading::ok('dump', 'dump_failed'),
            // None yet: a problem only where Tidebox makes them and had the
            // time to (not on the day it was installed).
            default => config('tidebox.backup.schedule') && $this->installedFor($status['stale_after_hours'])
                ? Reading::problem('dump', 'dump_stale', $data)
                : null,
        };
    }

    private function running(int $destinationId): bool
    {
        return BackupActivity::now()['state'] === 'running'
            && BackupRun::query()
                ->where('destination_id', $destinationId)
                ->where('kind', BackupRun::BACKUP)
                ->where('status', BackupRun::RUNNING)
                ->exists();
    }

    private function installedFor(int $hours): bool
    {
        $first = User::query()->min('created_at');

        return $first !== null && CarbonImmutable::parse($first)->lessThan(CarbonImmutable::now()->subHours($hours));
    }
}
