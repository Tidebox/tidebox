<?php

namespace App\Support;

/**
 * A blob that is already on the cloudspace disk and not yet (or no longer)
 * referenced by a row: what a writer hands over to be attached to a file.
 */
final readonly class StoredBlob
{
    public function __construct(
        /** Path relative to the root of the cloudspace disk. */
        public string $path,
        public int $size,
        /** Lower-case hex SHA-256 of the content, when it was computed. */
        public ?string $sha256 = null,
        public ?string $mime = null,
    ) {}
}
