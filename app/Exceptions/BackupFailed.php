<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A database backup that could not be made. The reason is a stable machine
 * code (the Backups page maps it to a translated message); the message is
 * English and ends up in last-run.json and in the log.
 */
class BackupFailed extends RuntimeException
{
    /** Another backup is running right now. */
    public const BUSY = 'busy';

    /** The database driver cannot be dumped (only PostgreSQL and file-based SQLite can). */
    public const UNSUPPORTED = 'unsupported';

    /** The dump tool failed, timed out or produced no usable file. */
    public const DUMP_FAILED = 'dump_failed';

    /** The backup directory or a file in it could not be written. */
    public const WRITE_FAILED = 'write_failed';

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function busy(): self
    {
        return new self(self::BUSY, 'Another backup is running.');
    }

    public static function unsupported(string $driver, string $why = ''): self
    {
        return new self(self::UNSUPPORTED, trim("The database driver \"{$driver}\" cannot be dumped. {$why}"));
    }

    public static function dumpFailed(string $message, ?Throwable $previous = null): self
    {
        return new self(self::DUMP_FAILED, $message, $previous);
    }

    public static function writeFailed(string $message, ?Throwable $previous = null): self
    {
        return new self(self::WRITE_FAILED, $message, $previous);
    }
}
