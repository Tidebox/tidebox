<?php

namespace App\Jobs;

use App\Services\Import\Imports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One step of an import of archives (App\Services\Import\ImportEngine),
 * which queues the next one when it ends.
 *
 * On the "thumbs" queue on purpose: the worker takes the "default" queue
 * first, so copies and account work never wait for an import, and within
 * "thumbs" the oldest job goes first, so the thumbnails of what a step
 * stored (and of what others upload meanwhile) are made before the next
 * step. A queue of its own would not be worked on hosts whose worker was
 * installed before (see DeleteUserAccount).
 *
 * The ticket makes it safe to queue a step twice: only the first one that
 * runs does anything.
 */
class RunImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Six hours: a step is a minute, unless a single file is huge. */
    public int $timeout = 21600;

    public bool $failOnTimeout = true;

    public function __construct(public string $importId, public string $ticket)
    {
        $this->onQueue('thumbs');
    }

    public function handle(Imports $imports): void
    {
        @set_time_limit(0);

        $imports->work($this->importId, $this->ticket);
    }
}
