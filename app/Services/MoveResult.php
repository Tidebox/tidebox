<?php

namespace App\Services;

/**
 * What a move did, counted over every level it touched (the children moved
 * while merging a folder are counted like the selected items).
 */
final class MoveResult
{
    /** Longest list of skipped names reported back. */
    public const NAMES_MAX = 100;

    /** Items that changed folder and kept their row (renamed ones included). */
    public int $moved = 0;

    /** Moved items that got a "name (2)" because the name was taken. */
    public int $renamed = 0;

    /** Files whose content took the place of a file with the same name. */
    public int $replaced = 0;

    /** Folders whose content was moved into a folder with the same name. */
    public int $merged = 0;

    /** Items left where they were because their name was taken. */
    public int $skipped = 0;

    /** Selected items that already were in the destination. */
    public int $unchanged = 0;

    /**
     * Paths of the skipped items, relative to the destination, at most
     * NAMES_MAX of them.
     *
     * @var list<string>
     */
    public array $skippedNames = [];

    public function skip(string $path): void
    {
        $this->skipped++;

        if (count($this->skippedNames) < self::NAMES_MAX) {
            $this->skippedNames[] = $path;
        }
    }

    /**
     * @return array{moved: int, renamed: int, replaced: int, merged: int, skipped: int, unchanged: int, skipped_names: list<string>}
     */
    public function toArray(): array
    {
        return [
            'moved' => $this->moved,
            'renamed' => $this->renamed,
            'replaced' => $this->replaced,
            'merged' => $this->merged,
            'skipped' => $this->skipped,
            'unchanged' => $this->unchanged,
            'skipped_names' => $this->skippedNames,
        ];
    }
}
