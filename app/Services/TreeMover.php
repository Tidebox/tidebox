<?php

namespace App\Services;

use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\StaleRevisions;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\MediaFacts;
use App\Models\Share;
use App\Support\FileName;
use App\Support\UniqueName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One move request: the working state behind FileTree::move() and
 * FileTree::relocate(). Use those two; an instance serves a single call.
 *
 * Rules that keep the owner's data safe:
 *
 *  - the whole request is one transaction, so a failure half way leaves the
 *    tree as it was;
 *  - moves of one user run one after the other (a lock on the user row), so
 *    two concurrent moves cannot build a parent cycle between them;
 *  - a row is deleted in two cases only: a file whose content was handed
 *    over to the file it replaced (the bytes live on there, the replaced
 *    content becomes a version), and a merged folder that has no children
 *    left;
 *  - no blob is ever deleted here.
 */
final class TreeMover
{
    public const FAIL = 'fail';

    public const KEEP_BOTH = 'keep_both';

    public const SKIP = 'skip';

    public const REPLACE = 'replace';

    public const MERGE = 'merge';

    /** Accepted for on_conflict; "rename" is the older name of keep_both. */
    public const POLICIES = [self::FAIL, self::KEEP_BOTH, 'rename', self::SKIP, self::REPLACE, self::MERGE];

    /** Accepted for on_file_conflict. */
    public const FILE_POLICIES = [self::KEEP_BOTH, 'rename', self::SKIP, self::REPLACE];

    /** Accepted per item in the resolutions map. */
    public const RESOLUTIONS = [self::KEEP_BOTH, 'rename', self::SKIP, self::REPLACE, self::MERGE];

    /** Children handled per round while merging a folder. */
    private const MERGE_PAGE = 500;

    /** How often a "name (n)" is recomputed when a concurrent write takes it. */
    private const RENAME_ATTEMPTS = 5;

    private int $userId = 0;

    private string $onFileConflict = self::KEEP_BOTH;

    private MoveResult $result;

    /** @var list<array<string, mixed>> */
    private array $conflicts = [];

    public function __construct(private FileTree $tree)
    {
        $this->result = new MoveResult;
    }

    /**
     * @param  Collection<int, File>  $nodes
     * @param  array<string, string>  $resolutions
     *
     * @see FileTree::move()
     */
    public function move(
        Collection $nodes,
        ?File $target,
        string $onConflict = self::KEEP_BOTH,
        string $onFileConflict = self::KEEP_BOTH,
        array $resolutions = [],
        array $expectedRevs = [],
    ): MoveResult {
        $this->result = new MoveResult;
        $this->conflicts = [];

        $nodes = $nodes->unique(fn (File $node) => (string) $node->id)->values();

        if ($nodes->isEmpty()) {
            return $this->result;
        }

        $this->userId = (int) $nodes->first()->user_id;

        $onConflict = self::normalize($onConflict, self::POLICIES);
        $this->onFileConflict = self::normalize($onFileConflict, self::FILE_POLICIES);

        $choices = [];

        foreach ($resolutions as $id => $policy) {
            $choices[strtolower((string) $id)] = self::normalize((string) $policy, self::RESOLUTIONS);
        }

        DB::transaction(function () use ($nodes, $target, $onConflict, $choices, $expectedRevs): void {
            $this->serialize();

            $destination = $this->freshTarget($target);
            $destinationId = $destination?->id;
            $sources = $this->freshSources($nodes);

            // Preconditions are compared with the rows as locked, so no
            // write can slip in between the check and the move.
            $this->assertRevs($sources, $expectedRevs);

            // The cycle check comes before anything is touched.
            $this->assertNoCycle($sources, $destination);

            $pending = [];

            foreach ($sources as $source) {
                if ($source->parent_id === $destinationId) {
                    $this->result->unchanged++;
                } else {
                    $pending[] = $source;
                }
            }

            $this->placeBatch(
                $pending,
                $destinationId,
                fn (File $node): array => $this->policyFor($choices[(string) $node->id] ?? $onConflict),
                '',
            );

            if ($this->conflicts !== []) {
                // Rolls back whatever was moved before the clash was found.
                throw new MoveConflicts($this->conflicts);
            }
        });

        if ($this->result->replaced > 0) {
            File::flushUsage($this->userId);
        }

        return $this->result;
    }

    /**
     * @param  list<File>  $sources  locked rows
     * @param  array<string, int>  $expectedRevs  id => rev
     *
     * @throws StaleRevisions
     */
    private function assertRevs(array $sources, array $expectedRevs): void
    {
        if ($expectedRevs === []) {
            return;
        }

        $current = [];

        foreach ($sources as $source) {
            $current[strtolower((string) $source->id)] = (int) $source->rev;
        }

        $stale = [];

        foreach ($expectedRevs as $id => $rev) {
            $id = strtolower((string) $id);

            if (! array_key_exists($id, $current) || $current[$id] !== (int) $rev) {
                $stale[] = $id;
            }
        }

        if ($stale !== []) {
            throw new StaleRevisions($stale);
        }
    }

    /** @see FileTree::relocate() */
    public function relocate(File $node, ?File $target, ?string $name = null): File
    {
        $this->userId = (int) $node->user_id;

        return DB::transaction(function () use ($node, $target, $name): File {
            $this->serialize();

            $destination = $this->freshTarget($target);
            $source = $this->freshSources(new Collection([$node]))[0];

            $this->assertNoCycle([$source], $destination);

            $changes = [];
            $newName = $name === null ? $source->name : FileName::clean($name);

            if ($newName !== $source->name) {
                $changes['name'] = $newName;
            }

            if ($source->parent_id !== $destination?->id) {
                $changes['parent_id'] = $destination?->id;
            }

            if ($changes === []) {
                return $source;
            }

            if ($this->tree->nameTaken($this->userId, $destination?->id, $newName, (string) $source->id)) {
                throw new NameConflict;
            }

            $this->tree->guarded(fn () => $source->update($changes));

            return $source;
        });
    }

    /**
     * @see FileTree::overwrite()
     *
     * @throws InvalidSource when the source is no longer a live file of the user with content
     * @throws InvalidParent when the destination is no longer a live file of the user
     */
    public function overwrite(File $source, File $destination): File
    {
        $this->userId = (int) $source->user_id;

        if ((int) $destination->user_id !== $this->userId) {
            throw new InvalidParent;
        }

        $file = DB::transaction(function () use ($source, $destination): File {
            $this->serialize();

            // Both rows locked, always in the same order.
            $rows = File::query()
                ->where('user_id', $this->userId)
                ->whereIn('id', [(string) $source->id, (string) $destination->id])
                ->where('type', 'file')
                ->notTrashed()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (File $row) => strtolower((string) $row->id));

            $from = $rows->get(strtolower((string) $source->id)) ?? throw new InvalidSource;
            $into = $rows->get(strtolower((string) $destination->id)) ?? throw new InvalidParent;

            if ($from->is($into)) {
                return $into;
            }

            if ($from->disk_path === null || $from->disk_path === '') {
                // Nothing to hand over; the caller gives the file a blob first.
                throw new InvalidSource;
            }

            $this->replace($from, $into);

            return $into;
        });

        File::flushUsage($this->userId);

        return $file->refresh();
    }

    // ── Preparation ─────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $allowed
     */
    private static function normalize(string $policy, array $allowed): string
    {
        if (! in_array($policy, $allowed, true)) {
            return self::KEEP_BOTH;
        }

        return $policy === 'rename' ? self::KEEP_BOTH : $policy;
    }

    /**
     * What to do with a clashing file and with a clashing folder under a
     * policy chosen for a selected item.
     *
     * @return array{file: string, folder: string}
     */
    private function policyFor(string $choice): array
    {
        return match ($choice) {
            self::FAIL => ['file' => self::FAIL, 'folder' => self::FAIL],
            self::SKIP => ['file' => self::SKIP, 'folder' => self::SKIP],
            self::REPLACE => ['file' => self::REPLACE, 'folder' => self::KEEP_BOTH],
            self::MERGE => ['file' => $this->onFileConflict, 'folder' => self::MERGE],
            default => ['file' => self::KEEP_BOTH, 'folder' => self::KEEP_BOTH],
        };
    }

    /**
     * Makes the moves of one user wait for each other. Without it two
     * requests could each pass the cycle check ("A into B" and "B into A")
     * and together cut a subtree off from the root.
     *
     * The lock is taken on the user row and held until the transaction
     * ends. On PostgreSQL it is the weaker FOR NO KEY UPDATE: it excludes
     * other moves but not the key-share lock every INSERT of a file takes
     * on its owner, so uploads are not held up by a move.
     */
    private function serialize(): void
    {
        $query = DB::table('users')->where('id', $this->userId);

        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->lock('for no key update')->value('id');
        } else {
            $query->lockForUpdate()->value('id');
        }
    }

    /** The destination as it is now, inside the transaction. */
    private function freshTarget(?File $target): ?File
    {
        if ($target === null) {
            return null;
        }

        if ((int) $target->user_id !== $this->userId) {
            throw new InvalidParent;
        }

        return $this->tree->resolveFolder((string) $target->id, $this->userId);
    }

    /**
     * The nodes as they are now, in the order they were given.
     *
     * @param  Collection<int, File>  $nodes
     * @return list<File>
     *
     * @throws InvalidSource
     */
    private function freshSources(Collection $nodes): array
    {
        $ids = $nodes->map(fn (File $node) => (string) $node->id)->all();
        $rows = new Collection;

        foreach (array_chunk($ids, FileTree::CHUNK) as $chunk) {
            $rows = $rows->merge(
                File::query()
                    ->where('user_id', $this->userId)
                    ->whereIn('id', $chunk)
                    ->notTrashed()
                    ->lockForUpdate()
                    ->get(),
            );
        }

        $rows = $rows->keyBy(fn (File $row) => (string) $row->id);
        $sources = [];

        foreach ($ids as $id) {
            $sources[] = $rows->get($id) ?? throw new InvalidSource;
        }

        return $sources;
    }

    /**
     * @param  list<File>  $sources
     *
     * @throws TreeCycle
     */
    private function assertNoCycle(array $sources, ?File $destination): void
    {
        if ($destination === null) {
            return;
        }

        $chain = array_flip($this->tree->ancestorIds((string) $destination->id));
        $chain[(string) $destination->id] = true;

        foreach ($sources as $source) {
            if ($source->type === 'folder' && isset($chain[(string) $source->id])) {
                throw new TreeCycle;
            }
        }
    }

    // ── Placement ───────────────────────────────────────────────────────────

    /**
     * Put nodes into a folder. Clashes are found with a query first; the
     * nodes without one are moved in bulk, the others one at a time by
     * their policy.
     *
     * @param  list<File>  $nodes
     * @param  callable(File): array{file: string, folder: string}  $policyFor
     * @param  string  $prefix  path of the destination below the requested one, for reports ("Photos/")
     */
    private function placeBatch(array $nodes, ?string $destinationId, callable $policyFor, string $prefix): void
    {
        if ($nodes === []) {
            return;
        }

        $taken = $this->takenNames($destinationId, array_map(fn (File $node) => $node->name, $nodes));
        $free = [];
        $clashing = [];

        foreach ($nodes as $node) {
            // Two of the moved items can have the same name (they come from
            // different folders): the second one clashes with the first.
            if (isset($taken[$node->name])) {
                $clashing[] = $node;
            } else {
                $taken[$node->name] = true;
                $free[] = $node;
            }
        }

        foreach (array_chunk($free, FileTree::CHUNK) as $chunk) {
            $ids = array_map(fn (File $node) => (string) $node->id, $chunk);

            try {
                $this->result->moved += (int) $this->tree->guarded(fn () => File::query()
                    ->where('user_id', $this->userId)
                    ->whereIn('id', $ids)
                    ->notTrashed()
                    ->update(['parent_id' => $destinationId]));
            } catch (NameConflict) {
                // A name was taken between the check and the update: decide
                // for each item again.
                foreach ($chunk as $node) {
                    $this->placeOne($node, $destinationId, $policyFor($node), $prefix);
                }
            }
        }

        foreach ($clashing as $node) {
            $this->placeOne($node, $destinationId, $policyFor($node), $prefix);
        }
    }

    /**
     * Names among $names that a live item of the destination already has.
     *
     * @param  list<string>  $names
     * @return array<string, true>
     */
    private function takenNames(?string $destinationId, array $names): array
    {
        $taken = [];

        foreach (array_chunk(array_values(array_unique($names)), FileTree::CHUNK) as $chunk) {
            $found = File::query()
                ->where('user_id', $this->userId)
                ->where('parent_id', $destinationId)
                ->notTrashed()
                ->whereIn('name', $chunk)
                ->toBase()
                ->pluck('name');

            foreach ($found as $name) {
                $taken[(string) $name] = true;
            }
        }

        return $taken;
    }

    /**
     * @param  array{file: string, folder: string}  $policy
     */
    private function placeOne(File $node, ?string $destinationId, array $policy, string $prefix): void
    {
        // Read the row again: an earlier step of this request may have
        // moved it along with its folder, or used it up (its content
        // replaced another file, its folder was merged away). Acting on the
        // stale copy could hand one blob to two files.
        $node = File::query()
            ->whereKey($node->id)
            ->where('user_id', $this->userId)
            ->notTrashed()
            ->lockForUpdate()
            ->first();

        if ($node === null || $node->parent_id === $destinationId) {
            return;
        }

        $existing = $this->tree->liveChild($this->userId, $destinationId, $node->name, (string) $node->id);

        if ($existing === null) {
            try {
                $this->tree->guarded(fn () => File::query()
                    ->whereKey($node->id)
                    ->update(['parent_id' => $destinationId]));

                $this->result->moved++;

                return;
            } catch (NameConflict $e) {
                $existing = $this->tree->liveChild($this->userId, $destinationId, $node->name, (string) $node->id)
                    ?? throw $e;
            }
        }

        $choice = $node->type === 'folder' ? $policy['folder'] : $policy['file'];

        // A file and a folder with one name can only stand side by side.
        if ($existing->type !== $node->type && ! in_array($choice, [self::FAIL, self::SKIP], true)) {
            $choice = self::KEEP_BOTH;
        }

        // Without content there is nothing to put in the other file's place,
        // and two rows that (through damaged data) share one blob must not
        // be folded into each other.
        if ($choice === self::REPLACE
            && ($node->disk_path === null || $node->disk_path === '' || $node->disk_path === $existing->disk_path)) {
            $choice = self::KEEP_BOTH;
        }

        match ($choice) {
            self::FAIL => $this->conflicts[] = $this->describeConflict($node, $existing),
            self::SKIP => $this->result->skip($prefix.$node->name),
            self::REPLACE => $this->replace($node, $existing),
            self::MERGE => $this->merge($node, $existing, $prefix),
            default => $this->keepBoth($node, $destinationId),
        };
    }

    /** Move the node under the first free "name (n)". */
    private function keepBoth(File $node, ?string $destinationId): void
    {
        for ($attempt = 1; ; $attempt++) {
            $name = UniqueName::inFolder($this->userId, $destinationId, $node->name, (string) $node->id);

            try {
                $this->tree->guarded(fn () => File::query()
                    ->whereKey($node->id)
                    ->update(['parent_id' => $destinationId, 'name' => $name]));

                break;
            } catch (NameConflict $e) {
                if ($attempt >= self::RENAME_ATTEMPTS) {
                    throw $e;
                }
            }
        }

        $this->result->moved++;

        if ($name !== $node->name) {
            $this->result->renamed++;
        }
    }

    /**
     * The content of $source takes the place of the content of $existing.
     *
     * $existing keeps its id, star and public links; what it held becomes a
     * previous version (File::replaceContents), so nothing is overwritten
     * for good while versions are kept. The blob of $source is handed over,
     * not copied, and the row of $source goes away. Its own earlier versions
     * and its public links follow the content to $existing.
     */
    private function replace(File $source, File $existing): void
    {
        $existing->replaceContents((string) $source->disk_path, (int) $source->size, $source->mime_type);

        // replaceContents knows only path, size and type: carry over the
        // rest of what describes the content, the thumbnail included.
        $existing->forceFill([
            'sha256' => $source->sha256,
            'modified_at' => $source->modified_at ?? $source->updated_at,
            'taken_at' => $source->taken_at,
            'thumb_path' => $source->thumb_path,
            'thumb_failed_at' => $source->thumb_failed_at,
            'coalescable' => (bool) $source->coalescable,
        ])->saveQuietly();

        MediaFacts::handOver($source, $existing);

        // Older contents of the moved file are numbered after the snapshot
        // just taken, oldest first. The next write trims the history to the
        // configured length.
        $next = (int) FileVersion::query()->where('file_id', $existing->id)->max('version');

        $versions = FileVersion::query()
            ->where('file_id', $source->id)
            ->orderBy('version')
            ->get();

        foreach ($versions as $version) {
            $version->forceFill(['file_id' => $existing->id, 'version' => ++$next])->save();
        }

        Share::query()->where('file_id', $source->id)->update(['file_id' => $existing->id]);

        // The row only: its blob is the current content of $existing now.
        File::query()->whereKey($source->id)->delete();

        $this->result->replaced++;
    }

    /**
     * Move the children of $source into $existing, a folder with the same
     * name. Folders that clash further down are merged again, files follow
     * the file policy of the request. $source is removed when nothing live
     * is left in it; otherwise it stays, with what was skipped.
     */
    private function merge(File $source, File $existing, string $prefix): void
    {
        $policy = ['file' => $this->onFileConflict, 'folder' => self::MERGE];
        $inside = $prefix.$source->name.'/';
        $destinationId = (string) $existing->id;

        // Children leave the folder while it is read: page by id, never by
        // offset.
        File::query()
            ->where('user_id', $this->userId)
            ->where('parent_id', $source->id)
            ->notTrashed()
            ->chunkById(self::MERGE_PAGE, function (Collection $children) use ($destinationId, $policy, $inside): void {
                $this->placeBatch($children->all(), $destinationId, fn (): array => $policy, $inside);
            });

        $this->result->merged++;

        $leftover = File::query()
            ->where('parent_id', $source->id)
            ->notTrashed()
            ->exists();

        if ($leftover) {
            return;
        }

        // Children that are in the trash follow the merge, so they can
        // still be restored into the folder that took the content.
        File::query()
            ->where('parent_id', $source->id)
            ->update(['parent_id' => $destinationId]);

        File::query()->whereKey($source->id)->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function describeConflict(File $node, File $existing): array
    {
        return [
            'id' => (string) $node->id,
            'name' => $node->name,
            'type' => $node->type,
            'size' => $node->type === 'file' ? (int) $node->size : null,
            'modified_at' => ($node->modified_at ?? $node->created_at)?->toISOString(),
            'existing' => [
                'id' => (string) $existing->id,
                'type' => $existing->type,
                'size' => $existing->type === 'file' ? (int) $existing->size : null,
                'modified_at' => ($existing->modified_at ?? $existing->created_at)?->toISOString(),
            ],
        ];
    }
}
