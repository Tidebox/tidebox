<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * A file or folder name that cannot be stored. $reason is one of the codes
 * of App\Support\FileName::invalidReason().
 */
class InvalidFileName extends RuntimeException
{
    public function __construct(public readonly string $reason = 'invalid', ?Throwable $previous = null)
    {
        parent::__construct(__('files.name.'.$reason), 0, $previous);
    }
}
