<?php

namespace App\Exceptions\Files;

use Throwable;

/**
 * A folder path cannot be created because a live FILE already has the name
 * of one of its segments. $path is the path up to and including that
 * segment, relative to the folder the path was resolved in.
 */
class PathBlocked extends NameConflict
{
    public function __construct(public readonly string $path, ?Throwable $previous = null)
    {
        parent::__construct('path_conflict', $previous);

        $this->message = __('tree.path_blocked', ['name' => basename($path)]);
    }
}
