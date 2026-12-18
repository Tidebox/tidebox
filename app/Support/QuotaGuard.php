<?php

namespace App\Support;

use App\Exceptions\Files\QuotaExceeded;
use App\Models\File;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The storage quota: the one place that decides how many bytes an account
 * may still add, and the final check of every write that adds bytes to a
 * user's usage (a new file, new content for a file, a copy, an upload
 * session).
 *
 * Two limits, both optional:
 *  - the account's personal quota (users.storage_quota, bytes, null = none);
 *  - the server allocation (tidebox.storage_quota, 0 = none): what Tidebox
 *    may use on the disk, counted across every account together.
 * A write is refused when it would exceed either. With one account and no
 * personal quota this is exactly the old single limit.
 *
 * Two writes that each fit on their own can together exceed the quota when
 * both check before either has committed. So the last check and the row
 * that consumes the space happen under one per-user lock: a row lock on
 * the user's row, held until the surrounding transaction ends. With an
 * allocation and more than one account, writes of different accounts share
 * it, so on PostgreSQL a transaction-scoped advisory lock taken right after
 * the user row orders them too (with one account the row lock already
 * does). Inside the locks the usage is counted from the rows, never taken
 * from the cache, and only once per run(): later asserts of the same run
 * (a batch of the importer) add their deltas to that measure instead of
 * summing the tables again.
 *
 * On PostgreSQL the row lock is FOR NO KEY UPDATE, the same lock the tree
 * mover takes: it orders quota writes and moves of one user, but does not
 * block the key-share lock an INSERT of a file takes on its owner. On
 * SQLite the database takes one writer at a time anyway.
 *
 * Lock order: the user row first, then the allocation lock, then file
 * rows. Every caller keeps it.
 *
 * Without any limit, run() simply calls the callback and assert() never
 * refuses.
 */
final class QuotaGuard
{
    /** Key of the PostgreSQL advisory lock that orders allocation writes. */
    private const ALLOCATION_LOCK = 1_416_189_793;

    /** Set by ignore(): this process checks no quota at all. */
    private static bool $ignored = false;

    /**
     * Personal quotas read in this request or job (user id => bytes) and
     * whether the installation has several accounts; forget() clears them
     * (before every queued job).
     *
     * @var array<int, int>
     */
    private static array $personal = [];

    private static ?bool $severalAccounts = null;

    /**
     * Usage measured inside the run() that is open for an account:
     * user id => [own bytes, every account's bytes], or null until the
     * first assert() measures it.
     *
     * @var array<int, array{0: int, 1: int}|null>
     */
    private static array $measured = [];

    /**
     * Check no quota in this process from now on (tidebox:import
     * --ignore-quota). Never call it while serving requests.
     */
    public static function ignore(): void
    {
        self::$ignored = true;
    }

    /** Forget the remembered quotas and account count (a new job starts). */
    public static function forget(): void
    {
        self::$personal = [];
        self::$severalAccounts = null;
    }

    /** The server allocation in bytes, shared by every account (0 = none). */
    public static function allocation(): int
    {
        return self::$ignored ? 0 : max(0, (int) config('tidebox.storage_quota'));
    }

    /** The account's personal quota in bytes (0 = none), read once per request or job. */
    public static function personal(int $userId): int
    {
        if (self::$ignored) {
            return 0;
        }

        return self::$personal[$userId] ??= max(0, (int) DB::table('users')->where('id', $userId)->value('storage_quota'));
    }

    /** Whether any limit applies to the account's writes. */
    public static function enforced(int $userId): bool
    {
        return self::allocation() > 0 || self::personal($userId) > 0;
    }

    /**
     * The effective limit of the account in bytes, 0 when none applies:
     * the smaller of its personal quota and what the allocation leaves it
     * (its own usage plus what nobody uses yet). From the cached usage;
     * this is the "quota" every page and API answer reports.
     */
    public static function limit(int $userId): int
    {
        $limits = [];
        $personal = self::personal($userId);

        if ($personal > 0) {
            $limits[] = $personal;
        }

        $allocation = self::allocation();

        if ($allocation > 0) {
            $others = max(0, File::totalStorageUsed() - File::storageUsed($userId));
            // Never 0, which would read as "no limit".
            $limits[] = max(1, $allocation - $others);
        }

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * Run $callback in a transaction (a savepoint when one is open) that
     * holds the user's quota lock. Call assert() inside, then write the
     * rows: both happen before any other quota write of that user (or,
     * with an allocation, of any user) can look at the usage. The usage is
     * measured once per run; a run nested in another of the same account
     * goes on with the outer measure, and gives its delta back when its
     * savepoint is rolled back.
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
        if (! self::enforced($userId)) {
            return $callback();
        }

        return DB::transaction(function () use ($userId, $callback) {
            if (array_key_exists($userId, self::$measured)) {
                $before = self::$measured[$userId];

                try {
                    return $callback();
                } catch (Throwable $e) {
                    self::$measured[$userId] = $before;

                    throw $e;
                }
            }

            self::lock($userId);
            self::$measured[$userId] = null;

            try {
                return $callback();
            } finally {
                unset(self::$measured[$userId]);
            }
        });
    }

    /**
     * Take the user's quota lock inside the current transaction, and the
     * allocation lock when an allocation is shared by several accounts.
     * Does nothing without any limit.
     */
    public static function lock(int $userId): void
    {
        $allocation = self::allocation();

        if ($allocation <= 0 && self::personal($userId) <= 0) {
            return;
        }

        $query = DB::table('users')->where('id', $userId);
        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        if ($pgsql) {
            $query->lock('for no key update')->value('id');
        } else {
            $query->lockForUpdate()->value('id');
        }

        if ($allocation > 0 && $pgsql && self::severalAccounts()) {
            DB::select('select pg_advisory_xact_lock(?)', [self::ALLOCATION_LOCK]);
        }
    }

    /**
     * Refuse $deltaBytes more when they would push the user over the
     * personal quota or every account together over the allocation. The
     * usage is counted from the rows (once per run()); call it while
     * holding the lock.
     *
     * $reservedOwn and $reservedAll are bytes promised but not in any file
     * yet (open upload sessions): the account's own count against its
     * quota, those of every account against the allocation.
     *
     * @throws QuotaExceeded
     */
    public static function assert(int $userId, int $deltaBytes, int $reservedOwn = 0, int $reservedAll = 0): void
    {
        $personal = self::personal($userId);
        $allocation = self::allocation();
        $needOwn = $deltaBytes + $reservedOwn;
        $needAll = $deltaBytes + $reservedAll;

        if (($personal <= 0 || $needOwn <= 0) && ($allocation <= 0 || $needAll <= 0)) {
            return;
        }

        [$used, $total] = self::measure($userId);

        if ($personal > 0 && $needOwn > 0 && $used + $needOwn > $personal) {
            throw new QuotaExceeded($needOwn);
        }

        if ($allocation > 0 && $needAll > 0 && $total + $needAll > $allocation) {
            throw new QuotaExceeded($needAll, shared: true);
        }

        if (array_key_exists($userId, self::$measured)) {
            self::$measured[$userId] = [$used + $deltaBytes, $total + $deltaBytes];
        }
    }

    /**
     * The early check, from the cached usage: the same rules as assert(),
     * before a byte is read. The binding check is assert() under the lock.
     *
     * @throws QuotaExceeded
     */
    public static function assertCached(int $userId, int $deltaBytes, int $reservedOwn = 0, int $reservedAll = 0): void
    {
        $personal = self::personal($userId);
        $needOwn = $deltaBytes + $reservedOwn;

        if ($personal > 0 && $needOwn > 0 && File::storageUsed($userId) + $needOwn > $personal) {
            throw new QuotaExceeded($needOwn);
        }

        $allocation = self::allocation();
        $needAll = $deltaBytes + $reservedAll;

        if ($allocation > 0 && $needAll > 0 && File::totalStorageUsed() + $needAll > $allocation) {
            throw new QuotaExceeded($needAll, shared: true);
        }
    }

    /**
     * Bytes the user may still add, from the cached usage: the cap for a
     * stream whose length is not known in advance. Null without any limit.
     */
    public static function remaining(int $userId): ?int
    {
        $limit = self::limit($userId);

        return $limit === 0 ? null : max(0, $limit - File::storageUsed($userId));
    }

    /**
     * The account's and every account's usage, from the rows: measured
     * once per run(), then carried forward by assert().
     *
     * @return array{0: int, 1: int}
     */
    private static function measure(int $userId): array
    {
        $measured = self::$measured[$userId] ?? null;

        if ($measured !== null) {
            return $measured;
        }

        $used = self::personal($userId) > 0 ? File::countStorageUsed($userId) : 0;
        $total = self::allocation() > 0 ? File::countTotalStorageUsed() : 0;

        return [$used, $total];
    }

    private static function severalAccounts(): bool
    {
        return self::$severalAccounts ??= DB::table('users')->count() > 1;
    }
}
