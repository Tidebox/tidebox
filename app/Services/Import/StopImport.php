<?php

namespace App\Services\Import;

use RuntimeException;

/**
 * The import cannot go on now, but can later: what is stored stays, the
 * rest waits for "Continue". $reason is the code kept in imports.error_code.
 */
final class StopImport extends RuntimeException
{
    /** The space of the account, or the space given to Tidebox, is full. */
    public const QUOTA = 'quota';

    public const SERVER_FULL = 'server_full';

    /** The disk of the server is full. */
    public const DISK_FULL = 'disk_full';

    /** The storage cannot be written to (a disk that is not mounted). */
    public const STORAGE = 'storage';

    /** A file has the name of the folder the import goes to. */
    public const TARGET = 'target_blocked';

    /** Somebody pressed Ctrl+C. */
    public const INTERRUPTED = 'interrupted';

    public const UNEXPECTED = 'unexpected';

    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct($detail ?? $reason);
    }
}
