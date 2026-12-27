<?php

namespace App\Services\Import;

/** One line of a ZIP's index, as ZipReader::entries() reads it. */
final readonly class ZipEntry
{
    /** Compression methods ZipReader::extract() can read. */
    public const STORED = 0;

    public const DEFLATED = 8;

    public function __construct(
        /** As written in the archive, in UTF-8 when that could be told; not checked in any way. */
        public string $name,
        public bool $folder,
        /** A symbolic link, a pipe or a device: nothing a file could be made of. */
        public bool $special,
        public bool $encrypted,
        /** Sizes or places that cannot be true. */
        public bool $broken,
        public int $method,
        public int $packedSize,
        public int $size,
        public int $crc32,
        /** Where the entry's own header is in the archive. */
        public int $headerOffset,
        /** Unix time, null when the archive does not say. */
        public ?int $modifiedAt,
    ) {}

    public function readable(): bool
    {
        return $this->method === self::STORED || $this->method === self::DEFLATED;
    }
}
