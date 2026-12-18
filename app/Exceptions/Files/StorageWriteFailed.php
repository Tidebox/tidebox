<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Bytes could not be written to the blob store or to its scratch directory
 * (disk full, permissions, a source that ended early, a failed sync).
 *
 * The exception message is the technical detail for the log; show
 * userMessage() to people.
 */
class StorageWriteFailed extends RuntimeException
{
    public readonly string $reason;

    public function __construct(string $detail = '', ?Throwable $previous = null)
    {
        $this->reason = 'write_failed';

        parent::__construct($detail !== '' ? $detail : 'Writing to the blob store failed.', 0, $previous);
    }

    public function userMessage(): string
    {
        return __('storage.write_failed');
    }
}
