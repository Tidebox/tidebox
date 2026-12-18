<?php

namespace App\Jobs;

use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Services\CopyJobs;
use App\Services\FileCopier;
use App\Services\FileTree;
use App\Services\TreeMover;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A copy too large for the request (above tidebox.copy_sync_max_bytes
 * or copy_sync_max_nodes), queued by POST /files/copy. It plans the copy
 * again from the current state, exactly as the request would have, and
 * reports progress to CopyJobs for the files page.
 *
 * It runs once: a copy that failed half way has already removed what it
 * wrote, and a blind retry could copy twice. The database queue's
 * retry_after (config/queue.php) is above $timeout, so a copy that is
 * still running is never handed to a second worker.
 */
class CopyFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Six hours: a large tree on a slow disk. */
    public int $timeout = 21600;

    public bool $failOnTimeout = true;

    /** Seconds to wait for the store-mutation lock (a running fsck). */
    private const LOCK_WAIT = 900;

    /**
     * @param  list<string>  $ids
     * @param  array<string, string>  $resolutions
     */
    public function __construct(
        public int $userId,
        public array $ids,
        public ?string $targetId,
        public string $onConflict = TreeMover::KEEP_BOTH,
        public string $onFileConflict = TreeMover::KEEP_BOTH,
        public array $resolutions = [],
        public ?string $statusId = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(FileCopier $copier, FileTree $tree, CopyJobs $jobs): void
    {
        $jobs->running($this->userId, $this->statusId);

        // Hashing and writing a large tree takes long; the worker's own
        // timeout ($timeout) is the limit.
        @set_time_limit(0);

        try {
            $target = $tree->resolveFolder($this->targetId, $this->userId);

            $nodes = collect();

            foreach (array_chunk($this->ids, FileTree::CHUNK) as $chunk) {
                $nodes = $nodes->merge(
                    File::query()
                        ->where('user_id', $this->userId)
                        ->whereIn('id', $chunk)
                        ->notTrashed()
                        ->get(),
                );
            }

            $byId = $nodes->keyBy(fn (File $file) => strtolower((string) $file->id));

            if ($byId->count() !== count(array_unique($this->ids))) {
                throw new InvalidSource;
            }

            $plan = $copier->plan(
                collect($this->ids)->map(fn (string $id) => $byId->get(strtolower($id)))->filter()->values(),
                $target,
                $this->onConflict,
                $this->onFileConflict,
                $this->resolutions,
            );

            $result = $copier->execute($plan, self::LOCK_WAIT);
        } catch (InvalidSource $e) {
            $this->recordFailure($jobs, 'source_invalid', $e);

            return;
        } catch (InvalidParent $e) {
            $this->recordFailure($jobs, 'parent_invalid', $e);

            return;
        } catch (TreeCycle $e) {
            $this->recordFailure($jobs, 'cycle', $e);

            return;
        } catch (NameConflict $e) {
            $this->recordFailure($jobs, 'name_conflict', $e);

            return;
        } catch (CopyFailed $e) {
            $this->recordFailure($jobs, $e->reason, $e);

            return;
        } catch (StoreUnavailable $e) {
            $this->recordFailure($jobs, $e->reason, $e);

            return;
        }

        $jobs->done($this->userId, $this->statusId, $result->toArray());

        Log::info('tidebox: background copy finished.', [
            'user' => $this->userId,
            'files' => $result->files,
            'folders' => $result->folders,
            'bytes' => $result->bytes,
        ]);
    }

    /**
     * The job crashed or ran out of time. Whatever it had written to the
     * store before the crash may be left behind as orphan blobs (found by
     * tidebox:fsck --orphans); no row was committed.
     */
    public function failed(?Throwable $exception): void
    {
        app(CopyJobs::class)->failed($this->userId, $this->statusId, CopyFailed::COPY_FAILED);
    }

    /** An expected way to fail: recorded for the owner, nothing to retry. */
    private function recordFailure(CopyJobs $jobs, string $code, Throwable $e): void
    {
        Log::warning('tidebox: background copy did not run.', [
            'user' => $this->userId,
            'code' => $code,
            'error' => $e->getMessage(),
        ]);

        $jobs->failed($this->userId, $this->statusId, $code);
    }
}
