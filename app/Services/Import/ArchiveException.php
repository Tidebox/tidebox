<?php

namespace App\Services\Import;

use RuntimeException;
use Throwable;

/**
 * Something about an archive, or about one entry of it, that keeps its
 * content out. $reason is the stable code kept in import_archives.error_code
 * and import_entries.error_code, which the pages translate.
 */
final class ArchiveException extends RuntimeException
{
    // The archive.

    /** The file is not in the account any more, or cannot be opened. */
    public const MISSING = 'missing';

    /** The file is not the one that was checked. */
    public const CHANGED = 'changed';

    public const NOT_ZIP = 'not_zip';

    /** A .tgz or .tar.gz: the services offer the same archive as ZIP. */
    public const TGZ = 'tgz';

    /** The end is missing, or belongs to something else: a download that was cut off. */
    public const INCOMPLETE = 'incomplete';

    /** One ZIP cut in several files (.z01, .z02...), of which this is one. */
    public const SPLIT = 'split';

    public const TOO_MANY = 'too_many_entries';

    // An entry, or the whole archive.

    public const DAMAGED = 'damaged';

    /** A bad spot on the disk the archive is on. */
    public const UNREADABLE = 'unreadable';

    // An entry.

    public const ENCRYPTED = 'encrypted';

    /** Compressed in a way PHP cannot read (Deflate64, LZMA...). */
    public const METHOD = 'unsupported_method';

    /** A path that leads out of the archive. */
    public const UNSAFE = 'unsafe_path';

    /** More folders inside one another than Tidebox takes. */
    public const TOO_DEEP = 'too_deep';

    /** A file and a folder want the same name. */
    public const BLOCKED = 'path_blocked';

    /** The worker died on it, more than once. */
    public const CRASHED = 'crashed';

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }
}
