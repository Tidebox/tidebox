<?php

namespace App\Jobs;

use App\Models\BackupDestination;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\FileRecovery;
use App\Services\Backup\RecoveryState;
use App\Services\Backup\ResticException;
use App\Services\Backup\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One step of recovering files from a backup, run by the backup service
 * (the only one that sees the backup disk):
 *   list     which backups a destination holds
 *   open     the list of an account's files in one of them
 *   recover  bring back what was picked
 *
 * It waits for a backup in progress to end. The page follows it through
 * RecoveryState; a request that was replaced or taken back is skipped.
 */
class RecoverFiles implements ShouldQueue
{
    use Queueable;

    public const LIST = 'list';

    public const OPEN = 'open';

    public const RECOVER = 'recover';

    /** Seconds to wait for a backup somebody started in the terminal. */
    private const WAIT = 12 * 3600;

    public int $tries = 1;

    public int $timeout = 604800;

    public bool $failOnTimeout = true;

    /** @param  list<string>  $ids */
    public function __construct(
        public string $step,
        public string $token,
        public int $userId,
        public int $destinationId,
        public ?string $snapshotId = null,
        public array $ids = [],
        public string $folderName = '',
    ) {
        $this->onConnection('backup');
        $this->onQueue('backup');
    }

    public function handle(FileRecovery $recovery): void
    {
        if (! $this->tell([])) {
            return;
        }

        try {
            Workspace::exclusively(function () use ($recovery): void {
                if (! $this->tell(['state' => RecoveryState::RUNNING])) {
                    return;
                }

                try {
                    $this->work($recovery);
                } finally {
                    Cache::forget(BackupRunner::PROGRESS_KEY);
                }
            }, self::WAIT, function (): void {
                if (! $this->tell([])) {
                    throw new ResticException(ResticException::CANCELLED, 'The recovery was stopped.');
                }
            });
        } catch (ResticException $e) {
            if ($e->reason !== ResticException::CANCELLED) {
                Log::warning('Recovering files from a backup failed', ['step' => $this->step, 'reason' => $e->reason, 'error' => $e->getMessage()]);
            }

            $this->recordFailure($e->reason, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->recordFailure(ResticException::FAILED, $e->getMessage());
        }
    }

    /** The worker was stopped, or the job ran out of time. */
    public function failed(?Throwable $e): void
    {
        $this->recordFailure(ResticException::CANCELLED, $e?->getMessage() ?? '');
    }

    private function work(FileRecovery $recovery): void
    {
        $destination = BackupDestination::query()->find($this->destinationId)
            ?? throw new ResticException(ResticException::FAILED, 'The destination was removed.');
        $progress = ['kind' => 'recover', 'step' => $this->step, 'destination_id' => $destination->id, 'destination' => $destination->name, 'started_at' => now()->toIso8601String()];
        Cache::put(BackupRunner::PROGRESS_KEY, $progress + ['at' => now()->toIso8601String()], 3600);

        if ($this->step === self::LIST) {
            $recovery->list($destination);
        } elseif ($this->step === self::OPEN) {
            $recovery->open($this->userId, $destination, (string) $this->snapshotId);
        } else {
            $last = 0.0;
            $seen = [];
            $report = function (array $values) use (&$last, &$seen, $progress): bool {
                $seen = $values + $seen;
                // Often enough for a page that asks every two seconds.
                $partial = isset($values['files_total']) && $values['files_total'] > $values['files_done'] + $values['skipped'];

                if ($partial && microtime(true) - $last < 1.0) {
                    return true;
                }

                $last = microtime(true);
                Cache::put(BackupRunner::PROGRESS_KEY, array_diff_key($seen, ['skipped_names' => 0]) + $progress + ['at' => now()->toIso8601String()], 3600);

                return $this->tell($values);
            };

            try {
                $recovery->recover($this->userId, $destination, (string) $this->snapshotId, $this->ids, $this->folderName, $report);
            } catch (Throwable $e) {
                RecoveryState::conclude($this->what(), $this->userId, $this->token, $seen);

                throw $e;
            }
        }

        $this->tell(['state' => RecoveryState::DONE, 'finished_at' => now()->toIso8601String()]);
    }

    /** @param  array<string, mixed>  $values */
    private function tell(array $values): bool
    {
        return RecoveryState::update($this->what(), $this->userId, $this->token, $values);
    }

    private function recordFailure(string $code, string $error): void
    {
        $this->tell([
            'state' => RecoveryState::FAILED,
            'code' => $code,
            'error' => mb_strimwidth($error, 0, 500, '…'),
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    private function what(): string
    {
        return $this->step === self::RECOVER ? RecoveryState::RECOVERY : RecoveryState::READING;
    }
}
