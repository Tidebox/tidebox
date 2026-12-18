<?php

namespace App\Services;

use App\Models\File;

/**
 * What FileWriter did with the content.
 *
 *   created    a new file row
 *   replaced   an existing file got the content (its old one became a version)
 *   renamed    a new file row under a free name ("a (2).txt"), policy keep_both
 *   unchanged  the existing file already held these exact bytes; nothing
 *              but its modification time changed
 *   skipped    an item with the name existed and was left alone (policy
 *              skip); $file is that item
 */
final readonly class WriteResult
{
    public const CREATED = 'created';

    public const REPLACED = 'replaced';

    public const RENAMED = 'renamed';

    public const UNCHANGED = 'unchanged';

    public const SKIPPED = 'skipped';

    public function __construct(
        public File $file,
        public string $outcome,
    ) {}

    /** Whether new bytes became the content of a file. */
    public function stored(): bool
    {
        return in_array($this->outcome, [self::CREATED, self::REPLACED, self::RENAMED], true);
    }
}
