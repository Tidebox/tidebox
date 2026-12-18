<?php

namespace App\Services;

/**
 * What a copy is going to do, worked out by FileCopier::plan() before a
 * single byte is written: the rows to insert (parents before children),
 * the existing files whose content is replaced, and the existing folders
 * that receive something. FileCopier::execute() carries it out.
 *
 * Each source is a snapshot of the source row as it was read (all its
 * columns, raw), so the blob that is copied and the columns that describe
 * it always belong together.
 */
final class CopyPlan
{
    /** Owner of the destination: the copies are theirs, so is the quota. */
    public int $userId = 0;

    /**
     * Owner of the sources. The same account, except when a copy crosses
     * a folder shared between accounts (into one's own files, or into a
     * folder shared for editing).
     */
    public int $sourceUserId = 0;

    /** Policy for files that clash inside merged folders. */
    public string $onFileConflict = TreeMover::KEEP_BOTH;

    /**
     * False for a preflight plan: only the selected items were placed, the
     * subtrees were not read and merges were not followed. Such a plan
     * cannot be executed.
     */
    public bool $expanded = true;

    /**
     * Rows to insert, every parent before its children.
     *
     * @var list<array{id: string, parent_id: string|null, name: string, source: array<string, mixed>, blob?: array{path: string|null, size: int, sha256: string|null, thumb: string|null}}>
     */
    public array $rows = [];

    /**
     * Existing files that take the content of a copied file.
     *
     * @var list<array{existing: string, parent_id: string|null, name: string, source: array<string, mixed>, blob?: array{path: string|null, size: int, sha256: string|null, thumb: string|null}}>
     */
    public array $replacements = [];

    /**
     * Existing folders that receive new rows or merges, keyed by id (the
     * root is the key ""). They must still be live folders at commit.
     *
     * @var array<string, true>
     */
    public array $destinations = [];

    /**
     * Names this copy takes in existing folders: folder id ("" = root) =>
     * name => true. They must still be free at commit.
     *
     * @var array<string, array<string, true>>
     */
    public array $claimed = [];

    /**
     * Clashes found under the "fail" policy; nothing is copied when there
     * are any.
     *
     * @var list<array<string, mixed>>
     */
    public array $conflicts = [];

    /** Bytes of content the copy writes. */
    public int $bytes = 0;

    public CopyResult $result;

    public function __construct()
    {
        $this->result = new CopyResult;
    }

    /** Rows inserted plus contents replaced. */
    public function nodes(): int
    {
        return count($this->rows) + count($this->replacements);
    }

    public function isEmpty(): bool
    {
        return $this->rows === [] && $this->replacements === [];
    }
}
