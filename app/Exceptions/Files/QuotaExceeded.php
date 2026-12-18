<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Storing the content would push the user over tidebox.storage_quota.
 * Nothing was written to the tree.
 */
class QuotaExceeded extends RuntimeException
{
    public readonly string $reason;

    public function __construct(
        /** Bytes the write would have added to the user's usage. */
        public readonly int $requiredBytes = 0,
        ?Throwable $previous = null,
    ) {
        $this->reason = 'quota_exceeded';

        parent::__construct(__('uploads.quota_exceeded'), 0, $previous);
    }
}
