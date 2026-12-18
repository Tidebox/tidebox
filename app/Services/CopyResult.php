<?php

namespace App\Services;

/**
 * What a copy did, counted over every level it touched (items copied into
 * merged folders are counted like the selected ones).
 */
final class CopyResult
{
    /** Longest list of skipped names reported back. */
    public const NAMES_MAX = 100;

    /** Items placed as new copies (a copied folder counts once, whatever it holds). */
    public int $copied = 0;

    /** Copies that got a "name (2)" because the name was taken. */
    public int $renamed = 0;

    /** Existing files whose content was replaced by a copy (the old content became a version). */
    public int $replaced = 0;

    /** Folders whose content was copied into an existing folder with the same name. */
    public int $merged = 0;

    /** Items not copied because their name was taken. */
    public int $skipped = 0;

    /** File rows written (new copies and replaced contents), at any depth. */
    public int $files = 0;

    /** Folder rows created, at any depth. */
    public int $folders = 0;

    /** Bytes of content written. */
    public int $bytes = 0;

    /**
     * Paths of the skipped items, relative to the destination, at most
     * NAMES_MAX of them.
     *
     * @var list<string>
     */
    public array $skippedNames = [];

    /**
     * For each selected item that was not skipped, in the order given: the
     * id of its copy, of the file whose content it replaced, or of the
     * folder it was merged into.
     *
     * @var list<string>
     */
    public array $ids = [];

    public function skip(string $path): void
    {
        $this->skipped++;

        if (count($this->skippedNames) < self::NAMES_MAX) {
            $this->skippedNames[] = $path;
        }
    }

    /**
     * @return array{copied: int, renamed: int, replaced: int, merged: int, skipped: int, files: int, folders: int, bytes: int, skipped_names: list<string>, ids: list<string>}
     */
    public function toArray(): array
    {
        return [
            'copied' => $this->copied,
            'renamed' => $this->renamed,
            'replaced' => $this->replaced,
            'merged' => $this->merged,
            'skipped' => $this->skipped,
            'files' => $this->files,
            'folders' => $this->folders,
            'bytes' => $this->bytes,
            'skipped_names' => $this->skippedNames,
            'ids' => $this->ids,
        ];
    }
}
