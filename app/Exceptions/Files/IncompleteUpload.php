<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Fewer (or more) bytes arrived than the writer announced. The content is
 * thrown away: a truncated upload never replaces or creates a file.
 */
class IncompleteUpload extends RuntimeException
{
    public readonly string $reason;

    public function __construct(
        public readonly int $expectedBytes,
        public readonly int $receivedBytes,
        ?Throwable $previous = null,
    ) {
        $this->reason = 'incomplete';

        parent::__construct(__('uploads.incomplete', [
            'received' => $receivedBytes,
            'expected' => $expectedBytes,
        ]), 0, $previous);
    }
}
