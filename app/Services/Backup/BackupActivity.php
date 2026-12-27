<?php

namespace App\Services\Backup;

use App\Jobs\RecoverFiles;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the backup service is doing now, for Settings > Backups: nothing,
 * a job waiting in the backup queue, or a backup, a check or the recovery
 * of files running (it holds the lock of the work folder), with the
 * progress it last reported.
 */
final class BackupActivity
{
    /** A job taken this recently counts as starting even before it holds the lock. */
    private const STARTING_SECONDS = 120;

    /**
     * @return array{
     *     state: 'idle'|'queued'|'running',
     *     queued_at: ?string,
     *     queued_kind: 'backup'|'recover'|null,
     *     progress: array<string, mixed>|null,
     * }
     */
    public static function now(): array
    {
        $running = Workspace::busy();
        $queuedAt = null;
        $queuedKind = null;
        $starting = false;

        try {
            $jobs = DB::connection(config('queue.connections.backup.connection'))
                ->table((string) config('queue.connections.backup.table', 'jobs'))
                ->where('queue', (string) config('queue.connections.backup.queue', 'backup'));

            $oldest = (clone $jobs)->whereNull('reserved_at')->orderBy('id')->first(['created_at', 'payload']);

            if ($oldest !== null) {
                $queuedAt = date(DATE_ATOM, (int) $oldest->created_at);
                $payload = json_decode((string) $oldest->payload, true);
                $queuedKind = ($payload['displayName'] ?? null) === RecoverFiles::class ? 'recover' : 'backup';
            }

            $starting = (clone $jobs)->where('reserved_at', '>=', time() - self::STARTING_SECONDS)->exists();
        } catch (Throwable) {
            // No jobs table (another queue driver): only the lock tells.
        }

        return [
            'state' => $running || $starting ? 'running' : ($queuedAt !== null ? 'queued' : 'idle'),
            'queued_at' => $queuedAt,
            'queued_kind' => $queuedKind,
            'progress' => $running ? BackupRunner::progress() : null,
        ];
    }

    public static function idle(): bool
    {
        return self::now()['state'] === 'idle';
    }
}
