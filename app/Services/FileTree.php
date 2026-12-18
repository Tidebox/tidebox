<?php

namespace App\Services;

use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Support\FileName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The folder tree: who may be a parent, who the ancestors and descendants
 * are, the one checked way to move nodes and to create folder paths, and
 * the one safe way to run a statement that can hit the unique-name index.
 */
class FileTree
{
    /** Name of the partial unique index on (user, parent, name) of live rows. */
    public const UNIQUE_NAME_INDEX = 'files_user_parent_name_unique';

    /**
     * Ids per statement in every bulk operation on the tree. With the few
     * values a statement binds besides the ids, none exceeds 1,000 bound
     * parameters, however large the subtree is.
     */
    public const CHUNK = 990;

    /** Most segments a relative folder path may have. */
    public const MAX_PATH_SEGMENTS = 50;

    /**
     * The folder a new item may be placed in: null for the root, otherwise a
     * live folder of that user.
     *
     * @throws InvalidParent when the id is malformed, unknown, someone else's, trashed or a file
     */
    public function resolveFolder(?string $id, int $userId): ?File
    {
        if ($id === null || $id === '') {
            return null;
        }

        // A malformed id must never reach a uuid column (PostgreSQL raises).
        if (! Str::isUuid($id)) {
            throw new InvalidParent;
        }

        $folder = File::query()
            ->whereKey($id)
            ->where('user_id', $userId)
            ->where('type', 'folder')
            ->notTrashed()
            ->first();

        return $folder ?? throw new InvalidParent;
    }

    /**
     * Ids of the ancestors of a node, root first, direct parent last (the
     * node itself is not included).
     *
     * One recursive query. UNION (not UNION ALL) drops rows already seen and
     * the walk never leaves the owner's rows, so it terminates even when
     * corrupted data contains a parent cycle.
     *
     * @return list<string>
     */
    public function ancestorIds(string $id): array
    {
        if (! Str::isUuid($id)) {
            return [];
        }

        $id = strtolower($id);

        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE chain (id, parent_id, user_id) AS (
                SELECT id, parent_id, user_id FROM files WHERE id = ?
                UNION
                SELECT f.id, f.parent_id, f.user_id
                FROM files f
                JOIN chain c ON f.id = c.parent_id AND f.user_id = c.user_id
            )
            SELECT id, parent_id FROM chain
            SQL, [$id]);

        $parentOf = [];

        foreach ($rows as $row) {
            $parentOf[(string) $row->id] = $row->parent_id === null ? null : (string) $row->parent_id;
        }

        // The query returns a set; the order comes from following the links.
        $chain = [];
        $seen = [$id => true];
        $current = $parentOf[$id] ?? null;

        while ($current !== null && ! isset($seen[$current]) && array_key_exists($current, $parentOf)) {
            $seen[$current] = true;
            $chain[] = $current;
            $current = $parentOf[$current];
        }

        return array_reverse($chain);
    }

    /**
     * The ancestor rows of a node (id, parent_id, name, is_trashed), root first.
     *
     * @return Collection<int, File>
     */
    public function ancestors(string $id): Collection
    {
        $ids = $this->ancestorIds($id);

        if ($ids === []) {
            return new Collection;
        }

        $rows = File::query()
            ->whereIn('id', $ids)
            ->get(['id', 'parent_id', 'user_id', 'name', 'type', 'is_trashed'])
            ->keyBy('id');

        return (new Collection($ids))
            ->map(fn (string $ancestorId) => $rows->get($ancestorId))
            ->filter()
            ->values();
    }

    /** Whether $ancestorId is an ancestor of the node $id. */
    public function isInside(string $id, string $ancestorId): bool
    {
        return in_array($ancestorId, $this->ancestorIds($id), true);
    }

    /** Whether $id is the node $rootId itself or lies anywhere below it. */
    public function isSelfOrDescendant(string $id, string $rootId): bool
    {
        $id = strtolower($id);
        $rootId = strtolower($rootId);

        return $id === $rootId || $this->isInside($id, $rootId);
    }

    /**
     * Ids of every descendant of a node, at any depth, live or trashed (the
     * node itself is not included). Empty for a file.
     *
     * One recursive query that returns ids only. UNION drops rows already
     * seen and the walk stays inside the owner's rows, so it terminates on
     * a corrupted parent cycle too.
     *
     * @return list<string>
     */
    public function descendantIds(File $node): array
    {
        if ($node->type !== 'folder') {
            return [];
        }

        $userId = (int) $node->user_id;
        $self = (string) $node->id;

        $rows = DB::cursor(<<<'SQL'
            WITH RECURSIVE tree (id) AS (
                SELECT id FROM files WHERE parent_id = ? AND user_id = ?
                UNION
                SELECT f.id
                FROM files f
                JOIN tree t ON f.parent_id = t.id
                WHERE f.user_id = ?
            )
            SELECT id FROM tree
            SQL, [$self, $userId, $userId]);

        $ids = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;

            // Only a parent cycle can lead back to the node itself.
            if ($id !== $self) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The descendants of a node grouped by depth: [0] holds the ids of its
     * children, [1] of their children, and so on (live and trashed rows).
     * Needed where the order matters, e.g. deleting the deepest rows first.
     *
     * One query per CHUNK folders of a level; only folders are followed, and
     * a node is never visited twice, so a parent cycle cannot loop.
     *
     * @return list<list<string>>
     */
    public function descendantLevels(File $node): array
    {
        if ($node->type !== 'folder') {
            return [];
        }

        $userId = (int) $node->user_id;
        $seen = [(string) $node->id => true];
        $frontier = [(string) $node->id];
        $levels = [];

        while ($frontier !== []) {
            $level = [];
            $folders = [];

            foreach (array_chunk($frontier, self::CHUNK) as $parents) {
                $rows = DB::table('files')
                    ->where('user_id', $userId)
                    ->whereIn('parent_id', $parents)
                    ->select(['id', 'type'])
                    ->cursor();

                foreach ($rows as $row) {
                    $id = (string) $row->id;

                    if (isset($seen[$id])) {
                        continue;
                    }

                    $seen[$id] = true;
                    $level[] = $id;

                    if ($row->type === 'folder') {
                        $folders[] = $id;
                    }
                }
            }

            if ($level !== []) {
                $levels[] = $level;
            }

            $frontier = $folders;
        }

        return $levels;
    }

    /**
     * How much a folder holds, counted over its live descendants at any
     * depth (items in the trash are left out). For a file: the file itself.
     *
     * @return array{files: int, folders: int, bytes: int}
     */
    public function subtreeStats(File $node): array
    {
        if ($node->type !== 'folder') {
            return ['files' => 1, 'folders' => 0, 'bytes' => (int) $node->size];
        }

        $userId = (int) $node->user_id;

        $row = DB::selectOne(<<<'SQL'
            WITH RECURSIVE tree (id) AS (
                SELECT id FROM files WHERE parent_id = ? AND user_id = ? AND NOT is_trashed
                UNION
                SELECT f.id
                FROM files f
                JOIN tree t ON f.parent_id = t.id
                WHERE f.user_id = ? AND NOT f.is_trashed
            )
            SELECT
                COALESCE(SUM(CASE WHEN f.type = 'file' THEN 1 ELSE 0 END), 0) AS files,
                COALESCE(SUM(CASE WHEN f.type = 'folder' THEN 1 ELSE 0 END), 0) AS folders,
                COALESCE(SUM(CASE WHEN f.type = 'file' THEN COALESCE(f.size, 0) ELSE 0 END), 0) AS bytes
            FROM files f
            JOIN tree t ON f.id = t.id
            WHERE f.id <> ?
            SQL, [(string) $node->id, $userId, $userId, (string) $node->id]);

        return [
            'files' => (int) ($row->files ?? 0),
            'folders' => (int) ($row->folders ?? 0),
            'bytes' => (int) ($row->bytes ?? 0),
        ];
    }

    /**
     * Make sure a folder path exists below a folder and return the id of
     * its last folder (the parent itself for an empty path).
     *
     * Existing live folders are reused, missing ones are created; a folder
     * in the trash is never reused. $cache keeps what was resolved, so a
     * request or an import run that passes the same array asks the database
     * once per folder.
     *
     * @param  array<string, string|true>  $cache
     *
     * @throws InvalidParent when $parentId is not a live folder of the user
     * @throws InvalidPath when a segment is not a valid name or there are too many
     * @throws PathBlocked when a live file has the name of a segment
     */
    public function ensurePath(int $userId, ?string $parentId, string $relativePath, array &$cache = []): ?string
    {
        $levels = $this->ensurePathLevels($userId, $parentId, $relativePath, $cache);

        return $levels === [] ? $this->normalizeParent($userId, $parentId, $cache) : end($levels);
    }

    /**
     * Like ensurePath(), but returns the folder id of every prefix of the
     * path, keyed by the prefix as it was written: "a/b" gives
     * ['a' => id, 'a/b' => id].
     *
     * @param  array<string, string|true>  $cache
     * @return array<string, string>
     *
     * @throws InvalidParent
     * @throws InvalidPath
     * @throws PathBlocked
     */
    public function ensurePathLevels(int $userId, ?string $parentId, string $relativePath, array &$cache = []): array
    {
        $parentId = $this->normalizeParent($userId, $parentId, $cache);

        if ($relativePath === '') {
            return [];
        }

        $segments = explode('/', $relativePath);

        if (count($segments) > self::MAX_PATH_SEGMENTS) {
            throw new InvalidPath('too_deep', $relativePath, __('tree.path_too_deep', ['max' => self::MAX_PATH_SEGMENTS]));
        }

        // Validate the whole path before anything is created.
        $names = [];
        $written = '';

        foreach ($segments as $segment) {
            $written = $written === '' ? $segment : $written.'/'.$segment;

            try {
                $names[] = FileName::clean($segment);
            } catch (InvalidFileName $e) {
                throw new InvalidPath($e->reason, $written, $e->getMessage(), $e);
            }
        }

        $root = $userId.':'.($parentId ?? '').':';
        $levels = [];
        $current = $parentId;
        $clean = '';
        $written = '';

        foreach ($names as $index => $name) {
            $clean = $clean === '' ? $name : $clean.'/'.$name;
            $written = $written === '' ? $segments[$index] : $written.'/'.$segments[$index];

            $cached = $cache[$root.$clean] ?? null;

            $current = is_string($cached)
                ? $cached
                : ($cache[$root.$clean] = $this->ensureFolder($userId, $current, $name, $written));

            $levels[$written] = $current;
        }

        return $levels;
    }

    /**
     * Move live nodes of one user into a folder (null = the root).
     *
     * Everything happens in one transaction: either the whole request is
     * applied or nothing is. A folder is never moved into itself or one of
     * its descendants (TreeCycle, checked before anything else, under every
     * policy). Items that already are in the destination are left alone.
     *
     * $onConflict says what to do when the destination already has a live
     * item with the same name:
     *
     *   keep_both  move it as "name (2)" (also accepted as "rename")
     *   skip       leave it where it is
     *   replace    a file landing on a file: the existing file keeps its id,
     *              links and star, its content becomes a previous version
     *              and the moved file's content becomes the current one
     *   merge      a folder landing on a folder: the children are moved
     *              into the existing folder, level by level; files that
     *              clash there (and selected files that clash) follow
     *              $onFileConflict (keep_both, skip or replace); the moved
     *              folder is removed only when it ended up empty
     *   fail       move nothing and report the clashes (MoveConflicts)
     *
     * A folder landing on a file, a file landing on a folder, "replace" for
     * folders and "merge" for files all mean keep_both. $resolutions may
     * name a policy per selected item (id => policy), which wins over
     * $onConflict for that item.
     *
     * $expectedRevs ({id: rev}) are preconditions, compared with the rows
     * once they are locked: any mismatch moves nothing (StaleRevisions).
     *
     * @param  Collection<int, File>  $nodes
     * @param  array<string, string>  $resolutions
     * @param  array<string, int>  $expectedRevs
     *
     * @throws InvalidSource when a node is not a live item of the user any more
     * @throws InvalidParent when the target is not a live folder of that user
     * @throws TreeCycle
     * @throws MoveConflicts with the "fail" policy
     * @throws NameConflict when a name was taken by a concurrent write and could not be resolved
     */
    public function move(
        Collection $nodes,
        ?File $target,
        string $onConflict = TreeMover::KEEP_BOTH,
        string $onFileConflict = TreeMover::KEEP_BOTH,
        array $resolutions = [],
        array $expectedRevs = [],
    ): MoveResult {
        return (new TreeMover($this))->move($nodes, $target, $onConflict, $onFileConflict, $resolutions, $expectedRevs);
    }

    /**
     * Create folder paths below a folder where missing, in one transaction:
     * when one path cannot be created, none is. Returns the folder id of
     * every prefix of every path, keyed as written ("a/b" also gives "a").
     * A path may be an int (a folder called 2024 sent as a JSON number).
     *
     * @param  array<int, mixed>  $paths
     * @return array<string, string>
     *
     * @throws InvalidParent
     * @throws InvalidPath
     * @throws PathBlocked
     * @throws NameConflict
     */
    public function ensurePaths(int $userId, ?string $parentId, array $paths): array
    {
        return DB::transaction(function () use ($paths, $userId, $parentId): array {
            $cache = [];
            $folders = [];

            foreach ($paths as $path) {
                $path = is_int($path) ? (string) $path : $path;

                if (! is_string($path) || $path === '') {
                    throw new InvalidPath('empty', '');
                }

                $folders += $this->ensurePathLevels($userId, $parentId, $path, $cache);
            }

            return $folders;
        });
    }

    /**
     * Move one live node into a folder (null = the root), optionally under a
     * new name, or just rename it in place. A taken name is a NameConflict:
     * nothing is renamed automatically.
     *
     * @throws InvalidSource
     * @throws InvalidParent
     * @throws InvalidFileName
     * @throws TreeCycle
     * @throws NameConflict
     */
    public function relocate(File $node, ?File $target, ?string $name = null): File
    {
        return (new TreeMover($this))->relocate($node, $target, $name);
    }

    /**
     * Put the content of one live file into the place of another one, the
     * way "replace" works for a moved file (see move()): $destination keeps
     * its id, name, folder, star and public links, what it held becomes a
     * previous version, the blob of $source is handed over without a copy,
     * the earlier versions and links of $source follow it, and the row of
     * $source goes away. Both must be live files of one user; $source must
     * have a blob. The same file twice changes nothing.
     *
     * @throws InvalidSource
     * @throws InvalidParent
     */
    public function overwrite(File $source, File $destination): File
    {
        return (new TreeMover($this))->overwrite($source, $destination);
    }

    /** The live item with this name in a folder (null = root), if any. */
    public function liveChild(int $userId, ?string $parentId, string $name, ?string $exceptId = null): ?File
    {
        return File::query()
            ->where('user_id', $userId)
            ->where('parent_id', $parentId)
            ->where('name', $name)
            ->notTrashed()
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->first();
    }

    /** Whether a live item with this name already exists in the folder (null = root). */
    public function nameTaken(int $userId, ?string $parentId, string $name, ?string $exceptId = null): bool
    {
        return File::query()
            ->where('user_id', $userId)
            ->where('parent_id', $parentId)
            ->where('name', $name)
            ->notTrashed()
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
    }

    /**
     * Run statements that can violate the unique-name index.
     *
     * The callback runs in its own transaction (a savepoint when one is
     * already open), so on PostgreSQL a violation does not poison the
     * surrounding transaction. Expected duplicates should be found with
     * nameTaken() first; this is the fallback for the race.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws NameConflict
     */
    public function guarded(callable $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), self::UNIQUE_NAME_INDEX)) {
                throw $e;
            }

            throw new NameConflict(previous: $e);
        }
    }

    /**
     * The parent id in canonical form, after checking once per $cache that
     * it is a live folder of the user.
     *
     * @param  array<string, string|true>  $cache
     *
     * @throws InvalidParent
     */
    private function normalizeParent(int $userId, ?string $parentId, array &$cache): ?string
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }

        $parentId = strtolower($parentId);
        $key = $userId.':parent:'.$parentId;

        if (! isset($cache[$key])) {
            $this->resolveFolder($parentId, $userId);
            $cache[$key] = true;
        }

        return $parentId;
    }

    /**
     * The id of the live folder $name inside $parentId, created when it is
     * missing. $path is only used to say where a file was in the way.
     *
     * @throws PathBlocked
     */
    private function ensureFolder(int $userId, ?string $parentId, string $name, string $path): string
    {
        // is_trashed is part of the attributes on purpose: createOrFirst()
        // falls back to where($attributes)->first(), and without it a folder
        // in the trash could be returned and new files would land in it.
        $attributes = [
            'user_id' => $userId,
            'parent_id' => $parentId,
            'name' => $name,
            'type' => 'folder',
            'is_trashed' => false,
        ];

        $folder = File::query()->where($attributes)->first();

        if ($folder !== null) {
            return (string) $folder->id;
        }

        if ($this->liveChild($userId, $parentId, $name) !== null) {
            throw new PathBlocked($path);
        }

        try {
            // Only a concurrent request can make this INSERT fail.
            $folder = $this->guarded(fn () => File::query()->createOrFirst($attributes));
        } catch (NameConflict $e) {
            // The name was taken in the meantime by something that is not a
            // live folder: a file.
            throw new PathBlocked($path, $e);
        }

        return (string) $folder->id;
    }
}
