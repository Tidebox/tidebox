<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * The blob store cannot be written to right now: the marker file that
 * proves the storage volume is mounted is missing from its root.
 */
class StoreUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason = 'storage_unavailable', ?Throwable $previous = null)
    {
        parent::__construct(__('storage.unavailable'), 0, $previous);
    }
}
