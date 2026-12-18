<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * A copy could not be made. Nothing was copied: what had been written to
 * the store on the way was removed again.
 *
 * $reason is a stable machine code:
 *
 *   quota        the copy would exceed the user's storage quota or the
 *                server allocation shared by every account
 *   no_space     the disk would drop below tidebox.min_free_disk_bytes
 *   copy_failed  a blob could not be read or written (a missing source
 *                blob, a full or failing disk)
 *   store_busy   a store maintenance task held the store-mutation lock
 *                for longer than the copy was willing to wait
 */
class CopyFailed extends RuntimeException
{
    public const QUOTA = 'quota';

    public const NO_SPACE = 'no_space';

    public const COPY_FAILED = 'copy_failed';

    public const STORE_BUSY = 'store_busy';

    public function __construct(public readonly string $reason = self::COPY_FAILED, ?Throwable $previous = null)
    {
        $key = match ($reason) {
            // The shared server allocation is full, not the account's quota.
            self::QUOTA => $previous instanceof QuotaExceeded && $previous->shared ? 'copy.allocation_full' : 'copy.quota',
            self::NO_SPACE => 'copy.no_space',
            self::STORE_BUSY => 'copy.store_busy',
            default => 'copy.failed',
        };

        parent::__construct(__($key), 0, $previous);
    }

    /** The HTTP status a JSON endpoint answers with. */
    public function status(): int
    {
        return match ($this->reason) {
            self::QUOTA => 422,
            self::NO_SPACE => 507,
            self::STORE_BUSY => 503,
            default => 500,
        };
    }
}
