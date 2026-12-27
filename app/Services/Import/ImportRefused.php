<?php

namespace App\Services\Import;

use RuntimeException;

/** An import that cannot be made, started or continued. $reason is a stable code. */
final class ImportRefused extends RuntimeException
{
    /** Another import of the account is at work. */
    public const BUSY = 'busy';

    /** It is not in a state that allows it (somebody else was faster). */
    public const STATE = 'state';

    /** The worker is in the middle of something long: try again. */
    public const LOCKED = 'locked';

    public const NO_ARCHIVE = 'no_archive';

    public const TOO_MANY = 'too_many_archives';

    /** The content does not fit in the space of the account or of the server. */
    public const QUOTA = 'quota';

    public const DISK_FULL = 'disk_full';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
