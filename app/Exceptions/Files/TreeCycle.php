<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * A folder would end up inside itself: the destination is the folder being
 * moved or one of its descendants.
 */
class TreeCycle extends RuntimeException
{
    public readonly string $reason;

    public function __construct(?Throwable $previous = null)
    {
        $this->reason = 'cycle';

        parent::__construct(__('tree.cycle'), 0, $previous);
    }
}
