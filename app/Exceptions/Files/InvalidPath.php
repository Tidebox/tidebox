<?php

namespace App\Exceptions\Files;

use Throwable;

/**
 * A relative folder path that cannot be created. $reason is "too_deep", or
 * the code of App\Support\FileName::invalidReason() for the segment that
 * was refused; $path is the path up to and including that segment.
 */
class InvalidPath extends InvalidFileName
{
    public function __construct(
        string $reason,
        public readonly string $path,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, $previous);

        if ($message !== null) {
            $this->message = $message;
        }
    }
}
