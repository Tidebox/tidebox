<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Storing the content would push the user over the storage quota
 * (QuotaGuard): the account's personal quota, or, with $shared, the server
 * allocation that every account shares (tidebox.storage_quota). Nothing
 * was written to the tree. The API code is quota_exceeded either way; the
 * message says which space is full.
 */
class QuotaExceeded extends RuntimeException
{
    public readonly string $reason;

    public function __construct(
        /** Bytes the write would have added to the user's usage. */
        public readonly int $requiredBytes = 0,
        ?Throwable $previous = null,
        /** The shared server allocation is what is full, not the account's quota. */
        public readonly bool $shared = false,
    ) {
        $this->reason = 'quota_exceeded';

        parent::__construct(__($shared ? 'uploads.allocation_full' : 'uploads.quota_exceeded'), 0, $previous);
    }
}
