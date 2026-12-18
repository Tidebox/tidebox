<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * The state of a user's background copies (app/Jobs/CopyFiles), kept in
 * the cache so the files page can say that a copy is running, and tell
 * the owner when it is done or why it failed.
 *
 * It is a convenience only: the copy itself never depends on it, and every
 * method swallows (and reports) cache errors.
 *
 * Entry: {id, state: queued|running|done|failed, items, target_id,
 * target_name, queued_at, finished_at, summary, code}
 */
class CopyJobs
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Seconds the list is kept after its last change. */
    private const TTL = 7 * 24 * 3600;

    /** Entries kept per user; the oldest finished ones go first. */
    private const MAX = 20;

    /** Finished entries older than this many seconds are dropped. */
    private const FINISHED_KEEP = 3 * 24 * 3600;

    /** Register a copy that is about to be queued; returns its id. */
    public function queued(int $userId, int $items, ?string $targetId, ?string $targetName): string
    {
        $id = (string) Str::uuid();

        $this->change($userId, function (array $jobs) use ($id, $items, $targetId, $targetName): array {
            $jobs[$id] = [
                'id' => $id,
                'state' => self::QUEUED,
                'items' => $items,
                'target_id' => $targetId,
                'target_name' => $targetName,
                'queued_at' => now()->toISOString(),
                'finished_at' => null,
                'summary' => null,
                'code' => null,
            ];

            return $jobs;
        });

        return $id;
    }

    public function running(int $userId, ?string $id): void
    {
        $this->update($userId, $id, ['state' => self::RUNNING]);
    }

    /**
     * @param  array<string, mixed>  $summary  CopyResult::toArray() without the ids
     */
    public function done(int $userId, ?string $id, array $summary): void
    {
        unset($summary['ids']);

        $this->update($userId, $id, [
            'state' => self::DONE,
            'finished_at' => now()->toISOString(),
            'summary' => $summary,
        ]);
    }

    public function failed(int $userId, ?string $id, string $code): void
    {
        $this->update($userId, $id, [
            'state' => self::FAILED,
            'finished_at' => now()->toISOString(),
            'code' => $code,
        ]);
    }

    /**
     * The user's entries, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $userId): array
    {
        try {
            $jobs = Cache::get($this->key($userId));
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return is_array($jobs) ? array_values($this->prune($jobs)) : [];
    }

    /** Forget an entry the owner has seen (a finished one). */
    public function dismiss(int $userId, string $id): void
    {
        $this->change($userId, function (array $jobs) use ($id): array {
            unset($jobs[$id]);

            return $jobs;
        });
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function update(int $userId, ?string $id, array $values): void
    {
        if ($id === null || $id === '') {
            return;
        }

        $this->change($userId, function (array $jobs) use ($id, $values): array {
            if (isset($jobs[$id]) && is_array($jobs[$id])) {
                $jobs[$id] = [...$jobs[$id], ...$values];
            }

            return $jobs;
        });
    }

    /**
     * Read, change and write the list under a short lock, so the request
     * that queues a copy and the worker that runs it never overwrite each
     * other's change.
     *
     * @param  callable(array<string, array<string, mixed>>): array<string, array<string, mixed>>  $change
     */
    private function change(int $userId, callable $change): void
    {
        $key = $this->key($userId);

        $apply = function () use ($key, $change): void {
            $jobs = Cache::get($key);
            $jobs = $this->prune(is_array($jobs) ? $jobs : []);

            Cache::put($key, $change($jobs), self::TTL);
        };

        try {
            Cache::lock($key.':lock', 10)->block(5, $apply);
        } catch (Throwable $e) {
            report($e);

            try {
                // Without the lock: a lost update only affects the notice.
                $apply();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $jobs
     * @return array<string, array<string, mixed>>
     */
    private function prune(array $jobs): array
    {
        $limit = now()->subSeconds(self::FINISHED_KEEP);
        $kept = [];

        foreach ($jobs as $id => $job) {
            if (! is_array($job) || ! is_string($id)) {
                continue;
            }

            $finished = $job['finished_at'] ?? null;

            if (is_string($finished) && strtotime($finished) !== false && strtotime($finished) < $limit->getTimestamp()) {
                continue;
            }

            // A copy that never ran (no queue worker) or never reported back.
            $queued = $job['queued_at'] ?? null;

            if ($finished === null && is_string($queued) && strtotime($queued) !== false
                && strtotime($queued) < now()->subSeconds(self::TTL)->getTimestamp()) {
                continue;
            }

            $kept[$id] = $job;
        }

        // Too many: drop the oldest finished entries, then the oldest at all.
        while (count($kept) > self::MAX) {
            $drop = null;

            foreach ($kept as $id => $job) {
                if (in_array($job['state'] ?? null, [self::DONE, self::FAILED], true)) {
                    $drop = $id;

                    break;
                }
            }

            unset($kept[$drop ?? array_key_first($kept)]);
        }

        return $kept;
    }

    private function key(int $userId): string
    {
        return "cloudspace:copy-jobs:{$userId}";
    }
}
