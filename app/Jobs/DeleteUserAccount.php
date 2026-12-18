<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Users\AccountDeletion;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes a disabled account with everything it stores
 * (App\Services\Users\AccountDeletion). Queued because a large account
 * takes long; until it is done Settings > Users shows the account as
 * being deleted. When the run fails the account goes back to "disabled"
 * and the admin can ask again: every step is idempotent.
 *
 * Unique per account: a second job for the same account is not queued
 * while one waits or runs. On the "default" queue on purpose: the worker
 * units of installed hosts (deploy/install.sh copies
 * cloudspace-queue.service once; deploy.sh does not refresh it) listen to
 * "default,thumbs" only, so a queue of its own would leave the job
 * waiting for ever on a host that was not reinstalled. There is one
 * worker either way, so a separate queue would not run it sooner.
 */
class DeleteUserAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Six hours: a large account on a slow disk. */
    public int $timeout = 21600;

    public bool $failOnTimeout = true;

    /**
     * The unique lock outlives a lost worker by this many seconds at most
     * (a run that failed or finished releases it at once).
     */
    public int $uniqueFor = 21600 + 600;

    public function __construct(public int $userId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(AccountDeletion $deletion): void
    {
        @set_time_limit(0);

        $deletion->run($this->userId);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Account deletion failed; the account stays disabled.', [
            'user' => $this->userId,
            'error' => $e?->getMessage(),
        ]);

        User::query()->whereKey($this->userId)->update(['deleting_at' => null]);
    }
}
