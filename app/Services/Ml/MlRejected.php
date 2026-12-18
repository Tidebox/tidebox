<?php

namespace App\Services\Ml;

use RuntimeException;

/**
 * The ML service refused one picture (unreadable, too large): the file is
 * marked failed, the service is fine. getCode() keeps the service's code.
 */
class MlRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
