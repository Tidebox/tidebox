<?php

namespace App\Support;

use App\Exceptions\Files\QuotaExceeded;
use App\Models\File;
use Illuminate\Support\Facades\DB;

/**
 * The final storage-quota check of every write that adds bytes to a user's
 * usage (a new file, new content for a file, a copy, an upload session).
 *
 * Two writes that each fit on their own can together exceed the quota when
 * both check before either has committed. So the last check and the row
 * that consumes the space happen under one per-user lock: a row lock on
 * the user's row, held until the surrounding transaction ends. Inside the
 * lock the usage is counted from the rows, never taken from the cache.
 *
 * On PostgreSQL the lock is FOR NO KEY UPDATE, the same lock the tree
 * mover takes: it orders quota writes and moves of one user, but does not
 * block the key-share lock an INSERT of a file takes on its owner. On
 * SQLite the database takes one writer at a time anyway.
 *
 * Lock order: the user row first, then file rows. Every caller keeps it.
 *
 * Only meaningful with a quota (tidebox.storage_quota > 0); without
 * one, run() simply calls the callback and assert() never refuses.
 */
final class QuotaGuard
{
    /** Whether a storage quota is configured. */
    public static function enforced(): bool
    {
        return self::limit() > 0;
    }

    /** The configured quota in bytes (0 = none). */
    public static function limit(): int
    {
        return max(0, (int) config('tidebox.storage_quota'));
    }

    /**
     * Run $callback in a transaction (a savepoint when one is open) that
     * holds the user's quota lock. Call assert() inside, then write the
     * rows: both happen before any other quota write of that user can
     * look at the usage.
     *
     * Keep the callback short: no bytes are streamed while the lock is held.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(int $userId, callable $callback): mixed
    {
        if (! self::enforced()) {
            return $callback();
        }

        return DB::transaction(function () use ($userId, $callback) {
            self::lock($userId);

            return $callback();
        });
    }

    /**
     * Take the user's quota lock inside the current transaction. Does
     * nothing without a quota.
     */
    public static function lock(int $userId): void
    {
        if (! self::enforced()) {
            return;
        }

        $query = DB::table('users')->where('id', $userId);

        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->lock('for no key update')->value('id');
        } else {
            $query->lockForUpdate()->value('id');
        }
    }

    /**
     * Refuse $deltaBytes more when they would push the user over the quota.
     * The usage is counted from the rows; call it while holding the lock.
     *
     * @throws QuotaExceeded
     */
    public static function assert(int $userId, int $deltaBytes): void
    {
        if (! self::enforced() || $deltaBytes <= 0) {
            return;
        }

        if (File::countStorageUsed($userId) + $deltaBytes > self::limit()) {
            throw new QuotaExceeded($deltaBytes);
        }
    }

    /**
     * Bytes the user may still add, from the cached usage: the cap for a
     * stream whose length is not known in advance. Null without a quota.
     */
    public static function remaining(int $userId): ?int
    {
        if (! self::enforced()) {
            return null;
        }

        return max(0, self::limit() - File::storageUsed($userId));
    }
}
