<?php

namespace App\Services;

use App\Events\Files\FileCreated;
use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Models\MediaFacts;
use App\Support\FileName;
use App\Support\QuotaGuard;
use App\Support\StoreMutationLock;
use App\Support\UniqueName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Copies files and folder trees of one user into one of their folders.
 *
 * A copy is fully independent of its source: every file gets its own new
 * blob (and its own thumbnail), so deleting either side never touches the
 * other. Versions, public links and stars are not copied.
 *
 * It runs in three phases:
 *
 *  1. plan()     reads the selected items and their live subtrees level by
 *                level (items in the trash are left out), settles every
 *                name clash by the requested policy and sums the bytes;
 *                nothing is written;
 *  2. execute()  checks quota and free disk space, then copies the blobs
 *                and thumbnails under the shared store-mutation lock (a
 *                failure removes what was written: nothing is copied);
 *  3.            inserts all rows in ONE transaction, parents first, in
 *                chunks of INSERT_CHUNK, and applies replacements. Nobody
 *                ever sees half a copy. After the commit FileCreated is
 *                dispatched for every inserted row, because bulk inserts
 *                fire no model events.
 *
 * Name clashes follow the policies of FileTree::move() (keep_both, skip,
 * replace, merge, fail), except that the source is never removed:
 * "replace" puts a copy of the content into the existing file (whose old
 * content becomes a version) and "merge" copies the children into the
 * existing folder. Copying an item into the folder it is in is always a
 * duplicate: "name (2)".
 */
class FileCopier
{
    /**
     * Name of the store-mutation lock. Writers that put new blobs into the
     * store hold it shared; deleting orphan blobs takes it exclusively.
     * It is App\Support\StoreMutationLock (an flock() in tidebox.tmp_path),
     * so the kernel releases it when a process dies.
     */
    public const STORE_MUTATION_LOCK = StoreMutationLock::NAME;

    /** Rows per INSERT statement. */
    public const INSERT_CHUNK = 500;

    /** Seconds a request waits for the store-mutation lock. */
    public const REQUEST_LOCK_WAIT = 20;

    /**
     * Columns a copy never takes over from its source: identity, place in
     * the tree, owner-only flags, timestamps, and the blob and thumbnail
     * (each copy gets its own). Every other column is copied as it is, so
     * columns that describe the content (size, mime_type, sha256,
     * modified_at, taken_at, thumb_failed_at, coalescable and any added
     * later) can never be forgotten. Columns ending in "_path" point to a
     * file of their own and are never shared either: they start empty.
     */
    public const OWN_COLUMNS = [
        'id',
        'rev',
        'parent_id',
        'name',
        'disk_path',
        'thumb_path',
        'is_starred',
        'is_trashed',
        'trashed_at',
        'created_at',
        'updated_at',
    ];

    /**
     * Columns of an existing file that a replacement leaves alone (its
     * identity and place); everything else comes from the copied source.
     */
    private const KEPT_ON_REPLACE = [
        'id',
        'rev',
        'user_id',
        'parent_id',
        'name',
        'type',
        'is_starred',
        'is_trashed',
        'trashed_at',
        'created_at',
        'updated_at',
    ];

    /** Children read per round while planning a merge. */
    private const PAGE = 500;

    /** @var list<string>|null */
    private ?array $columns = null;

    public function __construct(private FileTree $tree, private BlobStore $blobs) {}

    /**
     * Copy live items of one user into a folder (null = the root).
     *
     * @param  Collection<int, File>  $nodes
     * @param  array<string, string>  $resolutions  id => policy, wins over $onConflict for that item
     *
     * @throws InvalidSource
     * @throws InvalidParent
     * @throws TreeCycle
     * @throws MoveConflicts with the "fail" policy
     * @throws NameConflict when a name was taken by a concurrent write
     * @throws CopyFailed
     * @throws StoreUnavailable
     */
    public function copy(
        Collection $nodes,
        ?File $target,
        string $onConflict = TreeMover::KEEP_BOTH,
        string $onFileConflict = TreeMover::KEEP_BOTH,
        array $resolutions = [],
    ): CopyResult {
        return $this->execute($this->plan($nodes, $target, $onConflict, $onFileConflict, $resolutions));
    }

    /**
     * Copy one node, optionally under another name: the building block of
     * WebDAV COPY. With $onConflict "fail" a taken name is a MoveConflicts;
     * "replace" puts a file's content into the existing file. The id of the
     * resulting item is the first entry of CopyResult::$ids.
     *
     * @throws InvalidFileName when $name is not a valid name
     * @throws InvalidSource
     * @throws InvalidParent
     * @throws TreeCycle
     * @throws MoveConflicts
     * @throws NameConflict
     * @throws CopyFailed
     * @throws StoreUnavailable
     */
    public function copyNode(
        File $node,
        ?File $target,
        ?string $name = null,
        string $onConflict = TreeMover::KEEP_BOTH,
        string $onFileConflict = TreeMover::KEEP_BOTH,
        int $lockWait = self::REQUEST_LOCK_WAIT,
    ): CopyResult {
        $names = $name === null ? [] : [strtolower((string) $node->id) => FileName::clean($name)];

        return $this->execute(
            $this->plan(new Collection([$node]), $target, $onConflict, $onFileConflict, [], $names),
            $lockWait,
        );
    }

    // ── Phase 1: plan ──────────────────────────────────────────────────────

    /**
     * Work out the copy without writing anything.
     *
     * With $expand false only the selected items are placed (names, cycle
     * check, clashes under "fail"): enough to answer a request before the
     * real work is handed to a queued job.
     *
     * @param  Collection<int, File>  $nodes
     * @param  array<string, string>  $resolutions
     * @param  array<string, string>  $names  id => name to give the copy instead of the source's
     * @param  int|null  $destinationUserId  whose tree $target (null: the root) is in; by default the sources' owner
     *
     * @throws InvalidSource
     * @throws InvalidParent
     * @throws TreeCycle
     * @throws MoveConflicts
     */
    public function plan(
        Collection $nodes,
        ?File $target,
        string $onConflict = TreeMover::KEEP_BOTH,
        string $onFileConflict = TreeMover::KEEP_BOTH,
        array $resolutions = [],
        array $names = [],
        bool $expand = true,
        ?int $destinationUserId = null,
    ): CopyPlan {
        $plan = new CopyPlan;
        $plan->expanded = $expand;

        $nodes = $nodes->unique(fn (File $node) => strtolower((string) $node->id))->values();

        if ($nodes->isEmpty()) {
            return $plan;
        }

        $plan->sourceUserId = (int) $nodes->first()->user_id;
        $plan->userId = $destinationUserId ?? $plan->sourceUserId;
        $plan->onFileConflict = self::normalize($onFileConflict, TreeMover::FILE_POLICIES);
        $onConflict = self::normalize($onConflict, TreeMover::POLICIES);

        $choices = [];

        foreach ($resolutions as $id => $policy) {
            $choices[strtolower((string) $id)] = self::normalize((string) $policy, TreeMover::RESOLUTIONS);
        }

        $destination = $target === null
            ? null
            : $this->tree->resolveFolder((string) $target->id, $plan->userId);

        $sources = $this->freshSources($plan->sourceUserId, $nodes);

        $this->assertNoCycle($sources, $destination);

        $this->placeLevel(
            $plan,
            $sources,
            $destination === null ? null : (string) $destination->id,
            fn (File $node): array => $this->policyFor($plan, $choices[strtolower((string) $node->id)] ?? $onConflict),
            '',
            $names,
            true,
        );

        if ($plan->conflicts !== []) {
            throw new MoveConflicts($plan->conflicts);
        }

        return $plan;
    }

    /**
     * Estimated size of copying these items: their live content at any
     * depth. Cheap (one aggregate query per selected folder), for deciding
     * between copying in the request and in a queued job.
     *
     * @param  Collection<int, File>  $nodes
     * @return array{nodes: int, bytes: int}
     */
    public function estimate(Collection $nodes): array
    {
        $count = 0;
        $bytes = 0;

        foreach ($nodes->unique(fn (File $node) => (string) $node->id) as $node) {
            $count++;

            if ($node->type === 'folder') {
                $stats = $this->tree->subtreeStats($node);
                $count += $stats['files'] + $stats['folders'];
                $bytes += $stats['bytes'];
            } else {
                $bytes += (int) $node->size;
            }
        }

        return ['nodes' => $count, 'bytes' => $bytes];
    }

    /**
     * Whether a copy of this size belongs in the request (true) or in a
     * queued job: it must stay within both configured limits.
     */
    public static function fitsInRequest(int $nodes, int $bytes): bool
    {
        return $nodes <= max(0, (int) config('tidebox.copy_sync_max_nodes'))
            && $bytes <= max(0, (int) config('tidebox.copy_sync_max_bytes'));
    }

    /**
     * Refuse a copy of $bytes that the quota or the disk cannot take.
     *
     * @throws CopyFailed
     */
    public function assertFits(int $userId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        try {
            QuotaGuard::assertCached($userId, $bytes);
        } catch (QuotaExceeded $e) {
            throw new CopyFailed(CopyFailed::QUOTA, $e);
        }

        $free = $this->freeDiskBytes();

        if ($free === null) {
            return;
        }

        $reserve = max(0, (int) config('tidebox.min_free_disk_bytes'));

        if ($free - $bytes < $reserve) {
            throw new CopyFailed(CopyFailed::NO_SPACE);
        }
    }

    /**
     * @param  list<File>  $sources
     * @param  callable(File): array{file: string, folder: string}  $policyFor
     * @param  array<string, string>  $names
     */
    private function placeLevel(
        CopyPlan $plan,
        array $sources,
        ?string $destinationId,
        callable $policyFor,
        string $prefix,
        array $names = [],
        bool $selected = false,
    ): void {
        if ($sources === []) {
            return;
        }

        $plan->destinations[$destinationId ?? ''] = true;

        $wanted = [];

        foreach ($sources as $index => $source) {
            $wanted[$index] = $names[strtolower((string) $source->id)] ?? (string) $source->name;
        }

        $existing = $this->existingByName($plan->userId, $destinationId, array_values($wanted));

        foreach ($sources as $index => $source) {
            $name = $wanted[$index];

            $id = $this->placeOne($plan, $source, $destinationId, $name, $existing[$name] ?? null, $policyFor($source), $prefix);

            if ($selected && $id !== null) {
                $plan->result->ids[] = $id;
            }
        }
    }

    /**
     * Decide what happens to one item and plan it. Returns the id of the
     * resulting item, or null when it is skipped or reported as a clash.
     *
     * @param  array{file: string, folder: string}  $policy
     */
    private function placeOne(
        CopyPlan $plan,
        File $source,
        ?string $destinationId,
        string $name,
        ?File $existing,
        array $policy,
        string $prefix,
    ): ?string {
        $key = $destinationId ?? '';
        $choice = $source->type === 'folder' ? $policy['folder'] : $policy['file'];

        if (isset($plan->claimed[$key][$name])) {
            // The name goes to another item of this same copy (two selected
            // items with one name, or a file already replaced): never
            // replace or merge what this copy itself writes.
            $choice = $choice === TreeMover::SKIP ? TreeMover::SKIP : TreeMover::KEEP_BOTH;
        } elseif ($existing === null) {
            return $this->create($plan, $source, $destinationId, $name);
        } elseif (strtolower((string) $existing->id) === strtolower((string) $source->id)) {
            // Copied into its own folder: a duplicate.
            $choice = TreeMover::KEEP_BOTH;
        } else {
            // A file and a folder with one name can only stand side by side.
            if ($existing->type !== $source->type && ! in_array($choice, [TreeMover::FAIL, TreeMover::SKIP], true)) {
                $choice = TreeMover::KEEP_BOTH;
            }

            // Without content there is nothing to put in the other file's
            // place, and two rows that (through damaged data) share one blob
            // must not be folded into each other.
            if ($choice === TreeMover::REPLACE
                && ($source->disk_path === null || $source->disk_path === '' || $source->disk_path === $existing->disk_path)) {
                $choice = TreeMover::KEEP_BOTH;
            }
        }

        switch ($choice) {
            case TreeMover::FAIL:
                if ($existing !== null) {
                    $plan->conflicts[] = $this->describeConflict($source, $name, $existing);

                    return null;
                }

                break;

            case TreeMover::SKIP:
                $plan->result->skip($prefix.$name);

                return null;

            case TreeMover::REPLACE:
                return $this->planReplace($plan, $source, $existing, $destinationId, $name);

            case TreeMover::MERGE:
                return $this->planMerge($plan, $source, $existing, $prefix.$name.'/');
        }

        $free = $this->freeName($plan, $destinationId, $name);

        if ($free !== $name) {
            $plan->result->renamed++;
        }

        return $this->create($plan, $source, $destinationId, $free);
    }

    /** A name not taken in the folder, neither by a live item nor by this copy. */
    private function freeName(CopyPlan $plan, ?string $destinationId, string $name): string
    {
        $key = $destinationId ?? '';

        return UniqueName::for($name, fn (string $candidate): bool => isset($plan->claimed[$key][$candidate])
            || $this->tree->nameTaken($plan->userId, $destinationId, $candidate));
    }

    /**
     * Plan a new item (and, for a folder, its whole live subtree) inside an
     * existing folder. Returns the id of the new item.
     */
    private function create(CopyPlan $plan, File $source, ?string $destinationId, string $name): string
    {
        $id = $this->newId();

        $this->addRow($plan, $id, $destinationId, $name, $source->getAttributes());
        $plan->claimed[$destinationId ?? ''][$name] = true;
        $plan->result->copied++;

        if ($source->type === 'folder' && $plan->expanded) {
            $this->expand($plan, $source, $id);
        }

        return $id;
    }

    /**
     * Plan the live subtree of a folder below its new copy, level by level:
     * every parent is planned before its children. Items in the trash are
     * left out together with everything below them. A node is never read
     * twice, so a (corrupted) parent cycle cannot loop.
     */
    private function expand(CopyPlan $plan, File $root, string $copyId): void
    {
        $rootId = strtolower((string) $root->id);
        $copyOf = [$rootId => $copyId];
        $seen = [$rootId => true];
        $frontier = [$rootId];

        while ($frontier !== []) {
            $next = [];

            foreach (array_chunk($frontier, FileTree::CHUNK) as $parents) {
                $rows = DB::table('files')
                    ->where('user_id', $plan->sourceUserId)
                    ->whereIn('parent_id', $parents)
                    ->where('is_trashed', false)
                    ->orderBy('id')
                    ->get();

                foreach ($rows as $row) {
                    $row = (array) $row;
                    $sourceId = strtolower((string) $row['id']);

                    if (isset($seen[$sourceId])) {
                        continue;
                    }

                    $seen[$sourceId] = true;
                    $id = $this->newId();

                    $this->addRow($plan, $id, $copyOf[strtolower((string) $row['parent_id'])], (string) $row['name'], $row);

                    if ($row['type'] === 'folder') {
                        $copyOf[$sourceId] = $id;
                        $next[] = $sourceId;
                    }
                }
            }

            $frontier = $next;
        }
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function addRow(CopyPlan $plan, string $id, ?string $parentId, string $name, array $source): void
    {
        $plan->rows[] = ['id' => $id, 'parent_id' => $parentId, 'name' => $name, 'source' => $source];

        if (($source['type'] ?? null) === 'folder') {
            $plan->result->folders++;

            return;
        }

        $size = max(0, (int) ($source['size'] ?? 0));
        $plan->bytes += $size;
        $plan->result->files++;
        $plan->result->bytes += $size;
    }

    /** A copied file's content goes into the existing file of that name. */
    private function planReplace(CopyPlan $plan, File $source, File $existing, ?string $destinationId, string $name): string
    {
        $size = max(0, (int) $source->size);

        $plan->replacements[] = [
            'existing' => (string) $existing->id,
            'parent_id' => $destinationId,
            'name' => $name,
            'source' => $source->getAttributes(),
        ];

        // A second item with this name must not replace it again.
        $plan->claimed[$destinationId ?? ''][$name] = true;
        $plan->bytes += $size;
        $plan->result->replaced++;
        $plan->result->files++;
        $plan->result->bytes += $size;

        return (string) $existing->id;
    }

    /**
     * The children of a copied folder go into the existing folder of that
     * name; clashing files follow the file policy, clashing folders are
     * merged again.
     */
    private function planMerge(CopyPlan $plan, File $source, File $existing, string $inside): string
    {
        $destinationId = (string) $existing->id;
        $plan->destinations[$destinationId] = true;
        $plan->result->merged++;

        if (! $plan->expanded) {
            return $destinationId;
        }

        $policy = ['file' => $plan->onFileConflict, 'folder' => TreeMover::MERGE];

        File::query()
            ->where('user_id', $plan->sourceUserId)
            ->where('parent_id', $source->id)
            ->notTrashed()
            ->chunkById(self::PAGE, function (Collection $children) use ($plan, $destinationId, $policy, $inside): void {
                $this->placeLevel($plan, $children->all(), $destinationId, fn (): array => $policy, $inside);
            });

        return $destinationId;
    }

    // ── Phase 2 and 3: blobs, then rows ───────────────────────────────────

    /**
     * Carry out a plan: quota and disk space, blobs and thumbnails, rows.
     * Either everything is copied or nothing is.
     *
     * @param  int  $lockWait  seconds to wait for the store-mutation lock
     *
     * @throws CopyFailed
     * @throws StoreUnavailable
     * @throws InvalidParent when a destination folder went away meanwhile
     * @throws NameConflict when a name was taken meanwhile
     */
    public function execute(CopyPlan $plan, int $lockWait = self::REQUEST_LOCK_WAIT): CopyResult
    {
        if (! $plan->expanded) {
            throw new LogicException('A preflight plan cannot be executed.');
        }

        if ($plan->isEmpty()) {
            return $plan->result;
        }

        $this->assertFits($plan->userId, $plan->bytes);

        $inserted = $this->withStoreLock($lockWait, function () use ($plan): array {
            $written = ['blobs' => [], 'thumbs' => []];

            try {
                $this->copyContents($plan, $written);
            } catch (CopyFailed|StoreUnavailable $e) {
                $this->discard($written);

                throw $e;
            } catch (DiskFull $e) {
                // The disk filled up while the blobs were copied.
                $this->discard($written);

                throw new CopyFailed(CopyFailed::NO_SPACE, $e);
            } catch (Throwable $e) {
                $this->discard($written);
                report($e);

                throw new CopyFailed(CopyFailed::COPY_FAILED, $e);
            }

            try {
                return $this->commit($plan);
            } catch (QuotaExceeded $e) {
                // Another write of the user took the space meanwhile.
                $this->discard($written);

                throw new CopyFailed(CopyFailed::QUOTA, $e);
            } catch (Throwable $e) {
                $this->discard($written);

                throw $e;
            }
        });

        File::flushUsage($plan->userId);

        // After the outermost commit (right away when there is none): the
        // listeners (thumbnails, usage) see the rows as everybody will.
        DB::afterCommit(function () use ($inserted): void {
            foreach ($inserted as $attributes) {
                try {
                    event(new FileCreated((new File)->newFromBuilder($attributes)));
                } catch (Throwable $e) {
                    // The copy is made; a listener's trouble must not undo it.
                    report($e);
                }
            }
        });

        return $plan->result;
    }

    /**
     * Copy the blob and the thumbnail of every file of the plan. What was
     * written is recorded in $written as it happens, so the caller can
     * remove it when anything fails.
     *
     * @param  array{blobs: list<string>, thumbs: list<string>}  $written
     *
     * @throws CopyFailed
     * @throws StoreUnavailable
     */
    private function copyContents(CopyPlan $plan, array &$written): void
    {
        foreach ($plan->rows as $index => $row) {
            if (($row['source']['type'] ?? null) === 'file') {
                $plan->rows[$index]['blob'] = $this->copyFileContent($plan->userId, $row['source'], $written);
            }
        }

        foreach ($plan->replacements as $index => $replacement) {
            $plan->replacements[$index]['blob'] = $this->copyFileContent($plan->userId, $replacement['source'], $written);
        }
    }

    /**
     * A new blob (and thumbnail) with the content of a source file row.
     *
     * @param  array<string, mixed>  $source
     * @param  array{blobs: list<string>, thumbs: list<string>}  $written
     * @return array{path: string|null, size: int, sha256: string|null, thumb: string|null}
     *
     * @throws CopyFailed
     * @throws StoreUnavailable
     */
    private function copyFileContent(int $userId, array $source, array &$written): array
    {
        $from = $source['disk_path'] ?? null;

        if (! is_string($from) || $from === '') {
            // A file without content (an empty file that never got a blob)
            // is copied as such.
            return [
                'path' => null,
                'size' => max(0, (int) ($source['size'] ?? 0)),
                'sha256' => isset($source['sha256']) ? (string) $source['sha256'] : null,
                'thumb' => null,
            ];
        }

        $in = $this->blobs->disk()->readStream($from);

        if (! is_resource($in)) {
            throw new CopyFailed(CopyFailed::COPY_FAILED, new StorageWriteFailed("Cannot read the blob {$from}."));
        }

        try {
            $blob = $this->blobs->putStream($in, $userId);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        $written['blobs'][] = $blob->path;

        $recorded = isset($source['sha256']) && is_string($source['sha256']) ? strtolower($source['sha256']) : null;

        if ($recorded !== null && $blob->sha256 !== null && ! hash_equals($recorded, $blob->sha256)) {
            // The copy has exactly the bytes the source blob holds; the
            // checksum on record says they have changed since it was
            // computed. The copy gets the checksum of what it really holds.
            Log::warning('tidebox: a copied blob does not match the checksum recorded for its source.', [
                'file' => $source['id'] ?? null,
                'blob' => $from,
            ]);
        }

        if ((int) ($source['size'] ?? 0) !== $blob->size) {
            Log::warning('tidebox: a copied blob does not have the size recorded for its source.', [
                'file' => $source['id'] ?? null,
                'recorded' => (int) ($source['size'] ?? 0),
                'actual' => $blob->size,
            ]);
        }

        $thumb = $this->copyThumb($source['thumb_path'] ?? null);

        if ($thumb !== null) {
            $written['thumbs'][] = $thumb;
        }

        return [
            'path' => $blob->path,
            'size' => $blob->size,
            'sha256' => $blob->sha256 ?? $recorded,
            'thumb' => $thumb,
        ];
    }

    /**
     * A copy of a thumbnail next to it, under a new random name with the
     * same extension. Null when there is none or it cannot be copied: a
     * thumbnail is made again from the content, it is not worth failing a
     * copy for.
     */
    private function copyThumb(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $disk = File::thumbStorage();
        $directory = dirname($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $target = ($directory === '.' || $directory === '' ? '' : $directory.'/')
            .Str::random(40)
            .(preg_match('/\A[A-Za-z0-9]{1,8}\z/', $extension) === 1 ? '.'.strtolower($extension) : '');

        try {
            $in = $disk->readStream($path);

            if (! is_resource($in)) {
                return null;
            }

            try {
                $stored = $disk->writeStream($target, $in);
            } finally {
                if (is_resource($in)) {
                    fclose($in);
                }
            }

            return $stored === false ? null : $target;
        } catch (Throwable $e) {
            Log::info('tidebox: a thumbnail could not be copied, it will be made again.', [
                'thumb' => $path,
                'error' => $e->getMessage(),
            ]);

            try {
                $disk->delete($target);
            } catch (Throwable) {
                // Nothing was written.
            }

            return null;
        }
    }

    /**
     * Insert the rows and apply the replacements in one transaction, after
     * checking that the destinations are still live folders, the names
     * this copy takes are still free and, under the user's quota lock with
     * the usage counted from the rows, that the copy still fits the quota.
     * Returns the attributes of every inserted row.
     *
     * @return list<array<string, mixed>>
     *
     * @throws InvalidParent
     * @throws NameConflict
     * @throws QuotaExceeded
     */
    private function commit(CopyPlan $plan): array
    {
        // The rows are built before the transaction: the quota locks are
        // held only for the checks and the inserts.
        $now = CarbonImmutable::now();
        $columns = $this->columns();
        $chunks = array_map(
            fn (array $chunk): array => array_map(fn (array $row): array => $this->buildRow($plan, $row, $columns, $now), $chunk),
            array_chunk($plan->rows, self::INSERT_CHUNK),
        );

        return DB::transaction(function () use ($plan, $chunks): array {
            // The user row first, then file rows: the order every writer
            // keeps. One quota check for the whole copy.
            QuotaGuard::lock($plan->userId);
            QuotaGuard::assert($plan->userId, $plan->bytes);

            $this->assertDestinationsLive($plan);
            $this->assertNamesFree($plan);

            $inserted = [];

            foreach ($chunks as $values) {
                $this->tree->guarded(fn () => DB::table('files')->insert($values));

                array_push($inserted, ...$values);
            }

            foreach ($plan->replacements as $replacement) {
                $this->applyReplacement($plan, $replacement);
            }

            // What a photo's old service knew about it goes with the copy.
            MediaFacts::copy([
                ...self::contentOf($plan, $plan->rows, 'id'),
                ...self::contentOf($plan, $plan->replacements, 'existing'),
            ]);

            return $inserted;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows  of the plan
     * @return list<array{from: string, was: string|null, to: string, path: string|null, date_only: bool}>
     */
    private static function contentOf(CopyPlan $plan, array $rows, string $id): array
    {
        $content = [];

        foreach ($rows as $row) {
            if (isset($row['blob']) && MediaMetadata::isMedia($row['source']['type'] ?? null, $row['source']['mime_type'] ?? null)) {
                $content[] = [
                    'from' => (string) $row['source']['id'],
                    'was' => $row['source']['disk_path'] ?? null,
                    'to' => (string) $row[$id],
                    'path' => $row['blob']['path'],
                    // A description is not in the file somebody shared.
                    'date_only' => (int) $row['source']['user_id'] !== $plan->userId,
                ];
            }
        }

        return $content;
    }

    /**
     * The row of a copy: every column of the source except OWN_COLUMNS
     * and "_path" columns, then the copy's own identity, place and content.
     *
     * @param  array{id: string, parent_id: string|null, name: string, source: array<string, mixed>, blob?: array{path: string|null, size: int, sha256: string|null, thumb: string|null}}  $row
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function buildRow(CopyPlan $plan, array $row, array $columns, CarbonImmutable $now): array
    {
        $source = $row['source'];
        $values = [];

        foreach ($columns as $column) {
            $values[$column] = in_array($column, self::OWN_COLUMNS, true) || str_ends_with($column, '_path')
                ? null
                : ($source[$column] ?? null);
        }

        $values['id'] = $row['id'];
        $values['user_id'] = $plan->userId;
        $values['parent_id'] = $row['parent_id'];
        $values['name'] = $row['name'];
        $values['is_starred'] = false;
        $values['is_trashed'] = false;
        $values['trashed_at'] = null;
        $values['created_at'] = $now;
        $values['updated_at'] = $now;

        // A copy is a new item: its change counter starts again.
        if (array_key_exists('rev', $values)) {
            $values['rev'] = 1;
        }

        if (isset($row['blob'])) {
            $blob = $row['blob'];
            $values['disk_path'] = $blob['path'];
            $values['size'] = $blob['size'];
            $values['sha256'] = $blob['sha256'];
            $values['thumb_path'] = $blob['thumb'];

            if ($blob['thumb'] === null && ! empty($source['thumb_path'])) {
                // The source had a thumbnail that could not be copied: let
                // the copy get a new one instead of inheriting "it failed".
                $values['thumb_failed_at'] = null;
            }
        }

        return $values;
    }

    /**
     * Put the copied content into the existing file: its old content
     * becomes a version (File::replaceContents), it keeps its id, star and
     * links, and every column that describes content comes from the source.
     *
     * @param  array{existing: string, parent_id: string|null, name: string, source: array<string, mixed>, blob?: array{path: string|null, size: int, sha256: string|null, thumb: string|null}}  $replacement
     *
     * @throws NameConflict when the file is no longer the one that was planned for
     */
    private function applyReplacement(CopyPlan $plan, array $replacement): void
    {
        $existing = File::query()
            ->whereKey($replacement['existing'])
            ->where('user_id', $plan->userId)
            ->notTrashed()
            ->lockForUpdate()
            ->first();

        if ($existing === null
            || $existing->type !== 'file'
            || $existing->parent_id !== $replacement['parent_id']
            || $existing->name !== $replacement['name']) {
            throw new NameConflict;
        }

        $source = $replacement['source'];
        $blob = $replacement['blob'] ?? null;

        if ($blob === null || $blob['path'] === null) {
            throw new LogicException('A replacement needs a copied blob.');
        }

        $modifiedAt = $source['modified_at'] ?? $source['updated_at'] ?? null;

        $existing->replaceContents(
            $blob['path'],
            $blob['size'],
            isset($source['mime_type']) ? (string) $source['mime_type'] : null,
            $blob['thumb'],
            $blob['sha256'],
            $modifiedAt === null ? null : CarbonImmutable::parse($modifiedAt),
        );

        // replaceContents knows only path, size, type, thumbnail, checksum
        // and date: the remaining content columns come from the source.
        $extra = [];

        foreach ($this->columns() as $column) {
            if (in_array($column, self::KEPT_ON_REPLACE, true)
                || in_array($column, ['disk_path', 'thumb_path', 'size', 'sha256', 'mime_type', 'modified_at'], true)
                || str_ends_with($column, '_path')
                || ! array_key_exists($column, $source)) {
                continue;
            }

            $extra[$column] = $source[$column];
        }

        if ($blob['thumb'] === null) {
            // No thumbnail came along: let a new one be made.
            $extra['thumb_failed_at'] = empty($source['thumb_path']) ? ($source['thumb_failed_at'] ?? null) : null;
        }

        if ($extra !== []) {
            $existing->forceFill($extra)->saveQuietly();
        }
    }

    /**
     * @throws InvalidParent
     */
    private function assertDestinationsLive(CopyPlan $plan): void
    {
        $ids = array_values(array_filter(array_keys($plan->destinations), fn ($id) => $id !== ''));

        foreach (array_chunk($ids, FileTree::CHUNK) as $chunk) {
            // A shared lock: the folders cannot be trashed or deleted until
            // the copy is committed, while uploads into them can go on.
            $live = File::query()
                ->where('user_id', $plan->userId)
                ->whereIn('id', $chunk)
                ->where('type', 'folder')
                ->notTrashed()
                ->sharedLock()
                ->pluck('id')
                ->count();

            if ($live !== count($chunk)) {
                throw new InvalidParent;
            }
        }
    }

    /**
     * @throws NameConflict
     */
    private function assertNamesFree(CopyPlan $plan): void
    {
        // The files replacements go into are meant to be there.
        $replaced = [];

        foreach ($plan->replacements as $replacement) {
            $replaced[$replacement['parent_id'] ?? ''][$replacement['name']] = $replacement['existing'];
        }

        foreach ($plan->claimed as $key => $names) {
            $key = (string) $key;
            $taken = $this->existingByName($plan->userId, $key === '' ? null : $key, array_map('strval', array_keys($names)));

            foreach ($taken as $name => $row) {
                if (($replaced[$key][$name] ?? null) !== (string) $row->id) {
                    throw new NameConflict;
                }
            }
        }
    }

    /**
     * Remove what this copy wrote to the store, unless a row refers to it
     * after all.
     *
     * @param  array{blobs: list<string>, thumbs: list<string>}  $written
     */
    private function discard(array $written): void
    {
        try {
            File::discardUnreferencedBlobs($written['blobs']);
        } catch (Throwable $e) {
            report($e);
        }

        if ($written['thumbs'] === []) {
            return;
        }

        try {
            $referenced = [];

            foreach (array_chunk($written['thumbs'], FileTree::CHUNK) as $chunk) {
                foreach (File::query()->whereIn('thumb_path', $chunk)->pluck('thumb_path') as $path) {
                    $referenced[(string) $path] = true;
                }
            }

            $disk = File::thumbStorage();

            foreach ($written['thumbs'] as $path) {
                if (! isset($referenced[$path])) {
                    $disk->delete($path);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * Run $callback holding the store-mutation lock shared. Writers do not
     * wait for each other, only for an exclusive holder (orphan deletion).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws CopyFailed with STORE_BUSY when the lock is not granted in time
     */
    public function withStoreLock(int $waitSeconds, callable $callback): mixed
    {
        // One lock for every writer: StoreMutationLock (shared by uploads,
        // the editor, WebDAV and the importer; exclusive for orphan deletion).
        try {
            return StoreMutationLock::shared($callback, $waitSeconds);
        } catch (StoreUnavailable $e) {
            if ($e->reason === 'store_busy') {
                throw new CopyFailed(CopyFailed::STORE_BUSY);
            }

            throw $e;
        } catch (StorageWriteFailed $e) {
            throw new CopyFailed(CopyFailed::COPY_FAILED, $e);
        }
    }

    /** Bytes free on the disk that holds the blobs, null when unknown (a remote disk). */
    public function freeDiskBytes(): ?int
    {
        if (! $this->blobs->isLocal()) {
            return null;
        }

        $root = rtrim($this->blobs->disk()->path(''), '/');

        // The root may not exist yet: measure the nearest existing parent,
        // which is on the same filesystem.
        while ($root !== '' && ! is_dir($root) && dirname($root) !== $root) {
            $root = dirname($root);
        }

        $free = $root === '' ? false : @disk_free_space($root);

        return $free === false ? null : (int) $free;
    }

    /**
     * The live items of the destination that have one of these names,
     * keyed by name.
     *
     * @param  list<string>  $names
     * @return array<string, File>
     */
    private function existingByName(int $userId, ?string $destinationId, array $names): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($names)), FileTree::CHUNK) as $chunk) {
            $rows = File::query()
                ->where('user_id', $userId)
                ->where('parent_id', $destinationId)
                ->notTrashed()
                ->whereIn('name', $chunk)
                ->get(['id', 'name', 'type', 'size', 'disk_path', 'modified_at', 'created_at']);

            foreach ($rows as $row) {
                $found[(string) $row->name] = $row;
            }
        }

        return $found;
    }

    /**
     * The selected items as they are now, in the order given.
     *
     * @param  Collection<int, File>  $nodes
     * @return list<File>
     *
     * @throws InvalidSource
     */
    private function freshSources(int $userId, Collection $nodes): array
    {
        $ids = $nodes->map(fn (File $node) => strtolower((string) $node->id))->all();
        $rows = [];

        foreach (array_chunk($ids, FileTree::CHUNK) as $chunk) {
            $found = File::query()
                ->where('user_id', $userId)
                ->whereIn('id', $chunk)
                ->notTrashed()
                ->get();

            foreach ($found as $row) {
                $rows[strtolower((string) $row->id)] = $row;
            }
        }

        $sources = [];

        foreach ($ids as $id) {
            $sources[] = $rows[$id] ?? throw new InvalidSource;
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
        $chain[strtolower((string) $destination->id)] = true;

        foreach ($sources as $source) {
            if ($source->type === 'folder' && isset($chain[strtolower((string) $source->id)])) {
                throw new TreeCycle;
            }
        }
    }

    /**
     * @return array{file: string, folder: string}
     */
    private function policyFor(CopyPlan $plan, string $choice): array
    {
        return match ($choice) {
            TreeMover::FAIL => ['file' => TreeMover::FAIL, 'folder' => TreeMover::FAIL],
            TreeMover::SKIP => ['file' => TreeMover::SKIP, 'folder' => TreeMover::SKIP],
            TreeMover::REPLACE => ['file' => TreeMover::REPLACE, 'folder' => TreeMover::KEEP_BOTH],
            TreeMover::MERGE => ['file' => $plan->onFileConflict, 'folder' => TreeMover::MERGE],
            default => ['file' => TreeMover::KEEP_BOTH, 'folder' => TreeMover::KEEP_BOTH],
        };
    }

    /**
     * @param  list<string>  $allowed
     */
    private static function normalize(string $policy, array $allowed): string
    {
        if (! in_array($policy, $allowed, true)) {
            return TreeMover::KEEP_BOTH;
        }

        return $policy === 'rename' ? TreeMover::KEEP_BOTH : $policy;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeConflict(File $source, string $name, File $existing): array
    {
        return [
            'id' => (string) $source->id,
            'name' => $name,
            'type' => $source->type,
            'size' => $source->type === 'file' ? (int) $source->size : null,
            'modified_at' => ($source->modified_at ?? $source->created_at)?->toISOString(),
            'existing' => [
                'id' => (string) $existing->id,
                'type' => $existing->type,
                'size' => $existing->type === 'file' ? (int) $existing->size : null,
                'modified_at' => ($existing->modified_at ?? $existing->created_at)?->toISOString(),
            ],
        ];
    }

    private function newId(): string
    {
        return strtolower((new File)->newUniqueId());
    }

    /**
     * The columns of the files table, read once per instance.
     *
     * @return list<string>
     */
    private function columns(): array
    {
        return $this->columns ??= array_values(Schema::getColumnListing((new File)->getTable()));
    }
}
