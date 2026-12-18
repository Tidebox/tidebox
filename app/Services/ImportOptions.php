<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * What one run of TreeImporter does (see tidebox:import).
 */
final readonly class ImportOptions
{
    public const COPY = 'copy';

    public const MOVE = 'move';

    public const MODES = [self::COPY, self::MOVE];

    public const SKIP = 'skip';

    public const REPLACE = 'replace';

    public const RENAME = 'rename';

    public const POLICIES = [self::SKIP, self::REPLACE, self::RENAME];

    /**
     * @param  list<string>  $excludes  extra glob patterns; one with "/" is matched against the path relative to the source
     */
    public function __construct(
        public int $userId,
        /** Absolute, resolved path of the directory to import. */
        public string $source,
        /** Tidebox folder to import into, as "/a/b" ("/" = the root). */
        public string $into = '/',
        public string $mode = self::COPY,
        public string $onConflict = self::SKIP,
        public array $excludes = [],
        public bool $dryRun = false,
        public bool $checksum = false,
        public bool $pruneEmptyDirs = false,
    ) {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("Unknown import mode \"{$mode}\".");
        }

        if (! in_array($onConflict, self::POLICIES, true)) {
            throw new InvalidArgumentException("Unknown conflict policy \"{$onConflict}\".");
        }
    }

    public function moves(): bool
    {
        return $this->mode === self::MOVE;
    }

    /** The same run as a dry run (optionally without reading checksums), for planning. */
    public function asPlan(bool $checksum): self
    {
        return new self(
            userId: $this->userId,
            source: $this->source,
            into: $this->into,
            mode: $this->mode,
            onConflict: $this->onConflict,
            excludes: $this->excludes,
            dryRun: true,
            checksum: $checksum,
            pruneEmptyDirs: $this->pruneEmptyDirs,
        );
    }

    /** The FileWriter policy that matches the import policy. */
    public function writePolicy(): string
    {
        return match ($this->onConflict) {
            self::REPLACE => WriteOptions::REPLACE,
            self::RENAME => WriteOptions::KEEP_BOTH,
            default => WriteOptions::SKIP,
        };
    }
}
