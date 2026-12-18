<?php

namespace App\Models\Concerns;

use App\Models\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Storage accounting of App\Models\File.
 *
 * @mixin File
 */
trait FileQuota
{
    /** Seconds a user's summed usage is kept before it is counted again. */
    public const USAGE_TTL = 300;

    /**
     * Total bytes a user has stored, including retained version history
     * (previous versions occupy real disk space even though only the
     * current size is otherwise visible in the UI) and the trash.
     *
     * The sum is cached for USAGE_TTL seconds, because every page shows it.
     * Every write that changes it calls flushUsage(), so the cached value is
     * only ever stale after a write that bypassed the application.
     */
    public static function storageUsed(int $userId): int
    {
        $key = static::usageCacheKey($userId);

        try {
            $cached = Cache::get($key);

            if (is_numeric($cached)) {
                return (int) $cached;
            }
        } catch (Throwable $e) {
            // A broken cache must not take every page down with it.
            report($e);

            return static::countStorageUsed($userId);
        }

        $used = static::countStorageUsed($userId);

        try {
            Cache::put($key, $used, static::USAGE_TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $used;
    }

    /** The same total, counted from the rows (two SUM queries). */
    public static function countStorageUsed(int $userId): int
    {
        $current = (int) static::query()
            ->where('user_id', $userId)
            ->whereNotNull('size')
            ->sum('size');

        $versions = (int) DB::table('file_versions')
            ->join('files', 'files.id', '=', 'file_versions.file_id')
            ->where('files.user_id', $userId)
            ->sum('file_versions.size');

        return $current + $versions;
    }

    /** Whether adding $deltaBytes would push the user over the configured quota. */
    public static function wouldExceedQuota(int $userId, int $deltaBytes): bool
    {
        $quota = (int) config('tidebox.storage_quota');

        if ($quota <= 0 || $deltaBytes <= 0) {
            return false;
        }

        return static::storageUsed($userId) + $deltaBytes > $quota;
    }

    /**
     * How many bytes the user's usage grows when this file's content is
     * replaced by $newSize bytes: the full new size when the content it
     * holds now is kept as a version (both blobs stay on disk), otherwise
     * the difference between the two sizes (which may be negative).
     *
     * $coalesce is what the writer will pass to replaceContents().
     */
    public function quotaDeltaForReplace(int $newSize, bool $coalesce = false): int
    {
        return $this->keepsVersionOnReplace($coalesce)
            ? $newSize
            : $newSize - (int) $this->size;
    }

    /**
     * Forget the cached usage of a user. Call it after every write that
     * changes how many bytes the user stores, including bulk writes that
     * fire no model event.
     *
     * Inside a transaction the value is forgotten now and again after the
     * commit, so a request that re-counts in between (and caches the sum
     * from before the commit) cannot leave a stale value behind.
     *
     * Never throws: it runs after writes that have already succeeded.
     */
    public static function flushUsage(int $userId): void
    {
        $forget = static function () use ($userId): void {
            try {
                Cache::forget(static::usageCacheKey($userId));
            } catch (Throwable $e) {
                report($e);
            }
        };

        $forget();

        try {
            if (DB::transactionLevel() > 0) {
                DB::afterCommit($forget);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function usageCacheKey(int $userId): string
    {
        return "cloudspace:used:{$userId}";
    }
}
