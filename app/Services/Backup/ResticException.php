<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * A restic command, or the preparation of one, that did not succeed.
 *
 * "code" is short and stable: the pages translate it, the run records keep
 * it (backup_runs.error_code). The message is one English line for the log
 * and the terminal, never with a secret in it.
 */
class ResticException extends RuntimeException
{
    /** restic is not installed, or not where tidebox.backup.restic says. */
    public const NOT_INSTALLED = 'not_installed';

    /** No restic repository at the destination (exit code 10). */
    public const REPO_MISSING = 'repo_missing';

    /** A different repository than the one this destination was set up with. */
    public const REPO_CHANGED = 'repo_changed';

    /** Another restic process holds the repository (exit code 11). */
    public const LOCKED = 'locked';

    /** The recovery key does not open the repository (exit code 12). */
    public const WRONG_KEY = 'wrong_key';

    /** The backup disk is not connected (no marker file). */
    public const DISK_MISSING = 'disk_missing';

    /** No backup disk was chosen on this server. */
    public const DISK_UNSET = 'disk_unset';

    /** The destination is full. */
    public const NO_SPACE = 'no_space';

    /** The other server could not be reached. */
    public const UNREACHABLE = 'unreachable';

    /** The other server refused the key or the password. */
    public const AUTH_FAILED = 'auth_failed';

    /** The other server's host key is not the one confirmed when it was added. */
    public const HOST_KEY_CHANGED = 'host_key_changed';

    /** The command printed nothing for tidebox.backup.idle_timeout seconds. */
    public const STALLED = 'stalled';

    /** The command was stopped (exit code 130, or a signal). */
    public const CANCELLED = 'cancelled';

    /** The data check found damage. */
    public const CHECK_FAILED = 'check_failed';

    /** Another backup is running on this server. */
    public const BUSY = 'busy';

    /** The database dump before the snapshot failed. */
    public const DUMP_FAILED = 'dump_failed';

    /** The backup is no longer at the destination (the retention removed it). */
    public const SNAPSHOT_GONE = 'snapshot_gone';

    /** The backup holds no list of this account's files. */
    public const NO_CATALOG = 'no_catalog';

    /** What was picked does not fit in the account's quota or the server's space. */
    public const QUOTA = 'quota';

    /** What was picked does not fit on the disk of this server. */
    public const SERVER_FULL = 'server_full';

    /** Nothing of what was picked is in the backup. */
    public const NOT_THERE = 'not_there';

    /** What was asked for is damaged in the backup. */
    public const DAMAGED = 'damaged';

    /** Anything else. */
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message, public readonly ?int $exitCode = null)
    {
        parent::__construct($message);
    }
}
