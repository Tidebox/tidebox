<?php

namespace App\Jobs;

use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A backup or a check, run by the backup service (queue "backup" of the
 * connection "backup", config/queue.php). The nightly schedule dispatches
 * it (routes/schedule/backup.php), and so will "Back up now".
 *
 * One try: a failed run is recorded on backup_runs and tried again the next
 * night, never at once (a full disk or an unplugged one stays so). When
 * another run holds the lock this one ends quietly.
 */
class RunBackup implements ShouldQueue
{
    use Queueable;

    public const BACKUP = 'backup';

    public const CHECK = 'check';

    public int $tries = 1;

    /** A first snapshot of a large library over a slow line can take days. */
    public int $timeout = 604800;

    public bool $failOnTimeout = true;

    /** A job that waited longer than this was queued while nothing took the backup queue. */
    private const STALE_SECONDS = 12 * 3600;

    public int $queuedAt;

    public function __construct(
        public string $kind = self::BACKUP,
        public string $trigger = 'nightly',
        public ?int $destinationId = null,
    ) {
        $this->queuedAt = time();
        $this->onConnection('backup');
        $this->onQueue('backup');
    }

    public function handle(BackupRunner $runner): void
    {
        // Without a backup service the nightly jobs wait in the queue; when
        // one starts later, only the newest backup is worth making, not one
        // per missed night. The missed nights show as a stale backup. The
        // newest is made however long it waited: a long recovery of files
        // may have been in front of it.
        if (time() - $this->queuedAt > self::STALE_SECONDS && $this->newerWaits()) {
            Log::info('An old backup job was skipped.', ['kind' => $this->kind, 'queued_at' => date(DATE_ATOM, $this->queuedAt)]);

            return;
        }

        try {
            if ($this->kind === self::CHECK) {
                $runner->check($this->destinationId, trigger: $this->trigger);
            } else {
                $runner->backup($this->trigger, $this->destinationId);
            }
        } catch (ResticException $e) {
            if ($e->reason === ResticException::BUSY) {
                Log::info('A backup was skipped: another one is running.', ['kind' => $this->kind]);

                return;
            }

            // Already recorded on the runs (and in last-run.json for the dump).
            Log::warning('Backup failed', ['kind' => $this->kind, 'reason' => $e->reason, 'error' => $e->getMessage()]);
        }
    }

    /** Whether a later job in the queue does what this one would. */
    private function newerWaits(): bool
    {
        try {
            $payloads = DB::connection(config('queue.connections.backup.connection'))
                ->table((string) config('queue.connections.backup.table', 'jobs'))
                ->where('queue', (string) config('queue.connections.backup.queue', 'backup'))
                ->whereNull('reserved_at')
                ->pluck('payload');

            foreach ($payloads as $payload) {
                $command = json_decode((string) $payload, true)['data']['command'] ?? null;
                $job = is_string($command) ? @unserialize($command, ['allowed_classes' => [self::class]]) : null;

                if ($job instanceof self && $job->kind === $this->kind && $job->queuedAt >= $this->queuedAt
                    && ($job->destinationId === null || $job->destinationId === $this->destinationId)) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            // Rather one backup too many than none.
            report($e);
        }

        return false;
    }
}
