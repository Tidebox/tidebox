<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * An item to move does not exist, belongs to someone else or is in the
 * trash.
 */
class InvalidSource extends RuntimeException
{
    public readonly string $reason;

    public function __construct(?Throwable $previous = null)
    {
        $this->reason = 'source_invalid';

        parent::__construct(__('tree.source_invalid'), 0, $previous);
    }
}
