<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Another live item already has this name in the folder.
 *
 * $reason is a stable machine code; "name_conflict" is the plain case,
 * callers may pass a more specific one (for example "type_conflict").
 */
class NameConflict extends RuntimeException
{
    public function __construct(public readonly string $reason = 'name_conflict', ?Throwable $previous = null)
    {
        parent::__construct(__('files.name_conflict'), 0, $previous);
    }
}
