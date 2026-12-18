<?php

namespace App\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;

/**
 * Directory iterator for the orphan walk: never follows links and never
 * enters the excluded directories (compared by real path).
 */
final class ExcludingDirectoryIterator extends RecursiveDirectoryIterator
{
    /** @param list<string> $excluded */
    public function __construct(string $directory, private array $excluded = [])
    {
        parent::__construct($directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO);
    }

    public function hasChildren(bool $allowLinks = false): bool
    {
        if (! parent::hasChildren(false)) {
            return false;
        }

        $real = realpath($this->getPathname());

        return $real !== false && ! in_array($real, $this->excluded, true);
    }

    public function getChildren(): RecursiveDirectoryIterator
    {
        return new self($this->getPathname(), $this->excluded);
    }
}
