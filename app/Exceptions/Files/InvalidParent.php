<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * The destination is not a live folder of the user: it does not exist,
 * belongs to someone else, is in the trash, or is a file.
 */
class InvalidParent extends RuntimeException
{
    public function __construct(public readonly string $reason = 'parent_invalid', ?Throwable $previous = null)
    {
        parent::__construct(__('files.parent_invalid'), 0, $previous);
    }
}
