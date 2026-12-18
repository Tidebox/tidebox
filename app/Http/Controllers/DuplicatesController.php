<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\Share;
use App\Services\BlobStore;
use App\Services\Duplicates\Dismissals;
use App\Services\Duplicates\Fingerprinter;
use App\Services\Duplicates\KeepAdvisor;
use App\Services\Duplicates\PhotoQuality;
use App\Services\Duplicates\SimilarFinder;
use App\Services\Ml\MlEmbeddings;
use App\Support\FilePaths;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

/**
 * The duplicate finder, in tiers: files with exactly the same content
 * (same SHA-256 and same size), and files that hold the same thing without
 * being byte-identical (App\Services\Duplicates\SimilarFinder: the same
 * photo resized or recompressed, the same video re-encoded, the same
 * document saved again). The groups that free the most space come first;
 * each suggests the copy to keep and why (KeepAdvisor), weighing the
 * measured quality of photos (PhotoQuality). The bursts tier lists shots
 * taken in quick succession; the owner keeps the best one (or a few) and
 * lets the rest go in one step.
 *
 * Resolving a group never deletes anything for good: the copies the owner
 * lets go are moved to the trash, where they can be restored until the
 * trash is emptied. The server refuses any request that would leave a
 * group without a live copy, and asks for an explicit confirmation before
 * trashing a copy that visitors can reach through a public link.
 *
 * Files without a checksum (stored before checksums existed and not yet
 * backfilled by tidebox:checksum) cannot be compared; the page counts
 * them and offers to hash them a few seconds at a time (checksums()).
 */
class DuplicatesController extends Controller
{
    /** Groups per page. */
    public const PER_PAGE = 20;

    /**
     * Copies listed per group. A group with more (the same small icon
     * copied thousands of times) shows the first ones and says how many
     * there are; resolving it again handles the rest.
     */
    public const MEMBERS_MAX = 200;

    /** Minimum sizes the page can filter on, in bytes (0 = every non-empty file). */
    public const MIN_SIZES = [0, 1024 * 1024, 10 * 1024 * 1024, 100 * 1024 * 1024];

    /** Groups one resolve request may touch. */
    private const RESOLVE_MAX_GROUPS = 200;

    /** Copies one resolve request may trash: every listed copy of a full page. */
    private const RESOLVE_MAX_TRASH = self::PER_PAGE * self::MEMBERS_MAX;

    /**
     * checksums() starts no new file after this many seconds, so a request
     * stays well inside the time limits of PHP and the proxy.
     */
    private const CHECKSUM_BUDGET_SECONDS = 10;

    /**
     * Larger files are left to tidebox:checksum: hashing one could take
     * longer than a web request may last on a slow disk.
     */
    public const CHECKSUM_MAX_BYTES = 1024 * 1024 * 1024;

    /** Rows checksums() reads per query. */
    private const CHECKSUM_CHUNK = 200;

    /** Ids per whereIn, under the bind-parameter limits of every driver. */
    private const CHUNK = 900;

    /** Deepest folder chain followed when looking for shared ancestors. */
    private const MAX_DEPTH = 256;

    public function index(Request $request, SimilarFinder $finder, KeepAdvisor $advisor, MlEmbeddings $embeddings): Response|RedirectResponse
    {
        $userId = (int) Auth::id();
        $minSize = $this->minSize($request);
        $tier = $this->tier($request);

        $totals = DB::query()
            ->fromSub($this->groupsQuery($userId, $minSize), 'duplicate_groups')
            ->selectRaw('count(*) as groups_count, coalesce(sum(copies), 0) as files_count, coalesce(sum(reclaimable), 0) as reclaimable_bytes')
            ->first();

        // Every tier, for the tabs; the hero adds them up without counting
        // twice the byte-identical copies inside a similar group.
        $similar = [];
        $tiers = [[
            'key' => SimilarFinder::TIER_IDENTICAL,
            'groups' => (int) ($totals->groups_count ?? 0),
            'reclaimable' => (int) ($totals->reclaimable_bytes ?? 0),
        ]];
        $reclaimable = (int) ($totals->reclaimable_bytes ?? 0);
        $files = (int) ($totals->files_count ?? 0);

        // Similar shots only with picture vectors from the ML service.
        $similarKeys = [SimilarFinder::TIER_PHOTOS, SimilarFinder::TIER_BURSTS, SimilarFinder::TIER_VIDEOS, SimilarFinder::TIER_DOCUMENTS];

        if ($embeddings->count($userId) > 0) {
            array_splice($similarKeys, 2, 0, [SimilarFinder::TIER_SIMILAR]);
        }

        foreach ($similarKeys as $key) {
            $similar[$key] = array_values(array_filter(
                $finder->groups($userId, $key),
                fn (array $group): bool => $group['largest'] >= max(1, $minSize),
            ));
            $tiers[] = [
                'key' => $key,
                'groups' => count($similar[$key]),
                'reclaimable' => array_sum(array_map(fn (array $g): int => $g['bytes'] - $g['largest'], $similar[$key])),
            ];

            // Similar shots and bursts are different pictures, not waste:
            // they are not added to the totals (and overlap the photos tier).
            if (in_array($key, SimilarFinder::SHOT_TIERS, true)) {
                continue;
            }

            $reclaimable += array_sum(array_column($similar[$key], 'unique'));
            $files += array_sum(array_map(fn (array $g): int => count($g['ids']), $similar[$key]));
        }

        $tierInfo = collect($tiers)->firstWhere('key', $tier);

        // A tier that is not offered (similar shots without vectors).
        if ($tierInfo === null) {
            return redirect()->route('duplicates.index', array_filter(['min' => $minSize > 0 ? $minSize : null]));
        }
        $groupCount = (int) $tierInfo['groups'];
        $lastPage = max(1, (int) ceil($groupCount / self::PER_PAGE));
        $page = max(1, (int) $request->query('page', '1'));

        // After resolving the last groups of the last page, land on the
        // page that now is the last one instead of an empty page.
        if ($page > $lastPage) {
            return redirect()->route('duplicates.index', array_filter([
                'tier' => $tier !== SimilarFinder::TIER_IDENTICAL ? $tier : null,
                'min' => $minSize > 0 ? $minSize : null,
                'page' => $lastPage > 1 ? $lastPage : null,
            ]));
        }

        if ($tier === SimilarFinder::TIER_IDENTICAL) {
            $rows = $this->groupsQuery($userId, $minSize)
                ->orderByDesc('reclaimable')
                ->orderBy('sha256')
                ->orderBy('size')
                ->offset(($page - 1) * self::PER_PAGE)
                ->limit(self::PER_PAGE)
                ->get();

            $groups = $this->groups($userId, $rows, $advisor);
        } else {
            $slice = array_slice($similar[$tier], ($page - 1) * self::PER_PAGE, self::PER_PAGE);
            $groups = $this->similarGroups($userId, $tier, $slice, $advisor);
        }

        return Inertia::render('files/Duplicates', [
            'tier' => $tier,
            'tiers' => $tiers,
            'groups' => $groups,
            'summary' => [
                'groups' => array_sum(array_column($tiers, 'groups')),
                'files' => $files,
                'reclaimable' => $reclaimable,
            ],
            'pagination' => [
                'page' => $page,
                'lastPage' => $lastPage,
                'perPage' => self::PER_PAGE,
            ],
            'minSize' => $minSize,
            'minSizes' => self::MIN_SIZES,
            // Live files the finder cannot compare yet.
            'unchecked' => Inertia::defer(fn () => $this->uncheckedCounts($userId), 'unchecked'),
            // Photos, videos and documents still waiting for a fingerprint
            // or (photos) for their quality to be measured.
            'unprinted' => Inertia::defer(fn () => $this->unprintedCount($userId), 'unchecked'),
            'trashRetentionDays' => (int) config('tidebox.trash_retention_days'),
            'membersMax' => self::MEMBERS_MAX,
        ]);
    }

    /**
     * Moves the copies the owner let go to the trash.
     *
     * Body: tier, resolutions[] = {keep: id, trash: [id, ...]}, plus
     * confirm_shared when a trashed copy is reachable through a public link.
     * Every id must be one of the owner's files; every trashed copy must be
     * identical (checksum and size) to the copy kept for it, or for a
     * similar tier in the same group as it (as SimilarFinder sees the files
     * now, not as the page showed them); no copy may be
     * both kept and trashed. The copy kept is live and is not trashed, so
     * every group keeps at least one member. Nothing is trashed unless the
     * whole request is valid.
     */
    public function resolve(Request $request, SimilarFinder $finder, Dismissals $dismissals): RedirectResponse
    {
        $data = $request->validate([
            'tier' => ['sometimes', 'string', 'in:'.implode(',', SimilarFinder::TIERS)],
            'resolutions' => ['required', 'array', 'min:1', 'max:'.self::RESOLVE_MAX_GROUPS],
            'resolutions.*' => ['required', 'array:keep,trash'],
            'resolutions.*.keep' => ['required', 'uuid'],
            'resolutions.*.trash' => ['required', 'array', 'min:1'],
            'resolutions.*.trash.*' => ['required', 'uuid'],
            'confirm_shared' => ['sometimes', 'boolean'],
        ]);

        $userId = (int) Auth::id();
        $confirmShared = (bool) ($data['confirm_shared'] ?? false);
        $tier = (string) ($data['tier'] ?? SimilarFinder::TIER_IDENTICAL);
        // The groups as the finder sees the files now (one read: the
        // membership and the groups must agree).
        $groups = $tier === SimilarFinder::TIER_IDENTICAL ? [] : $finder->groups($userId, $tier);
        $membership = null;

        if ($tier !== SimilarFinder::TIER_IDENTICAL) {
            $membership = [];

            foreach ($groups as $index => $group) {
                foreach ($group['ids'] as $id) {
                    $membership[strtolower($id)] = $index;
                }
            }
        }

        /** @var list<array{keep: string, trash: list<string>}> $resolutions */
        $resolutions = [];
        $trashTotal = 0;

        foreach ($data['resolutions'] as $resolution) {
            $keep = strtolower((string) $resolution['keep']);
            $trash = array_values(array_unique(array_map(
                fn ($id) => strtolower((string) $id),
                (array) $resolution['trash'],
            )));

            $trashTotal += count($trash);
            $resolutions[] = ['keep' => $keep, 'trash' => $trash];
        }

        if ($trashTotal > self::RESOLVE_MAX_TRASH) {
            throw $this->refusal('too_many', ['max' => self::RESOLVE_MAX_TRASH]);
        }

        $result = DB::transaction(function () use ($resolutions, $userId, $confirmShared, $membership, $tier, $groups, $dismissals): array {
            $keepIds = array_values(array_unique(array_column($resolutions, 'keep')));
            $trashIds = array_values(array_unique(array_merge(...array_column($resolutions, 'trash'))));

            // A copy cannot be kept for one group and trashed for another:
            // that is how a request could empty a group.
            if (array_intersect($keepIds, $trashIds) !== []) {
                throw $this->refusal('keep_trashed');
            }

            $rows = $this->lockedFiles($userId, array_values(array_unique(array_merge($keepIds, $trashIds))));

            // Unknown, deleted for good, or someone else's.
            foreach (array_merge($keepIds, $trashIds) as $id) {
                if (! $rows->has($id)) {
                    throw $this->refusal('not_found');
                }
            }

            /** @var array<string, File> $toTrash id => row, in request order */
            $toTrash = [];
            $survivors = [];

            foreach ($resolutions as $resolution) {
                /** @var File $keep */
                $keep = $rows->get($resolution['keep']);

                if ($keep->type !== 'file' || ($membership === null && ($keep->sha256 === null || $keep->size === null))) {
                    throw $this->refusal('not_duplicate');
                }

                // The page was stale: the copy to keep went to the trash
                // meanwhile. Keeping it would leave no live copy.
                if ($keep->is_trashed) {
                    throw $this->refusal('keep_gone', ['name' => $keep->name]);
                }

                $survivors[$this->survivorKey($keep, $membership)] = true;

                foreach ($resolution['trash'] as $id) {
                    /** @var File $copy */
                    $copy = $rows->get($id);

                    if ($membership !== null) {
                        $group = $membership[strtolower((string) $keep->id)] ?? null;

                        if ($copy->type !== 'file' || $group === null || ($membership[strtolower((string) $copy->id)] ?? null) !== $group) {
                            throw $this->refusal('not_similar', ['name' => $copy->name]);
                        }
                    } elseif (
                        $copy->type !== 'file'
                        || $copy->sha256 === null
                        || ! hash_equals(strtolower($keep->sha256), strtolower($copy->sha256))
                        || (int) $copy->size !== (int) $keep->size
                    ) {
                        throw $this->refusal('not_identical', ['name' => $copy->name]);
                    }

                    // Already in the trash (a second click, another tab):
                    // nothing left to do for it.
                    if ($copy->is_trashed) {
                        continue;
                    }

                    $toTrash[$copy->id] = $copy;
                }
            }

            // Belt and braces: every group touched keeps a live copy.
            foreach ($toTrash as $copy) {
                if (! isset($survivors[$this->survivorKey($copy, $membership)])) {
                    throw $this->refusal('keep_trashed');
                }
            }

            if ($toTrash === []) {
                return ['trashed' => [], 'bytes' => 0];
            }

            if (! $confirmShared) {
                $shared = $this->sharedInfo($userId, collect(array_values($toTrash)));

                if ($shared !== []) {
                    throw $this->refusal('shared', ['count' => count($shared)], 'confirm_shared');
                }
            }

            $bytes = 0;

            foreach ($toTrash as $copy) {
                $copy->trashTree();
                $bytes += (int) $copy->size;
            }

            // Shots: the owner looked at the group and chose what stays.
            // When more than one shot stays, that smaller group is not
            // offered again (restoring a shot makes it a new group).
            if ($membership !== null && in_array($tier, SimilarFinder::SHOT_TIERS, true)) {
                $this->dismissKept($userId, $tier, $groups, $dismissals, $membership, array_keys($toTrash));
            }

            return ['trashed' => array_keys($toTrash), 'bytes' => $bytes];
        });

        Inertia::flash('duplicatesResolved', [
            'ids' => $result['trashed'],
            'count' => count($result['trashed']),
            'bytes' => $result['bytes'],
        ]);

        return back();
    }

    /**
     * Keeps a group of different shots as it is: the page stops showing
     * it until a shot joins or leaves it. Nothing is moved or deleted.
     *
     * Body: tier (bursts or similar), ids (shots of one current group).
     * Flashes duplicatesDismissed {tier, signature} for the undo.
     */
    public function dismiss(Request $request, SimilarFinder $finder, Dismissals $dismissals): RedirectResponse
    {
        $data = $request->validate([
            'tier' => ['required', 'string', 'in:'.implode(',', SimilarFinder::SHOT_TIERS)],
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MEMBERS_MAX],
            'ids.*' => ['required', 'uuid'],
        ]);

        $userId = (int) Auth::id();
        $tier = (string) $data['tier'];
        $groups = $finder->groups($userId, $tier);
        $membership = $finder->membership($userId, $tier);
        $indexes = array_unique(array_map(
            fn ($id) => $membership[strtolower((string) $id)] ?? -1,
            (array) $data['ids'],
        ));

        if (count($indexes) !== 1 || reset($indexes) < 0 || ! isset($groups[reset($indexes)])) {
            throw $this->refusal('group_changed');
        }

        $ids = $groups[reset($indexes)]['ids'];
        $dismissals->dismiss($userId, $tier, $ids);

        Inertia::flash('duplicatesDismissed', [
            'tier' => $tier,
            'signature' => Dismissals::signature($ids),
        ]);

        return back();
    }

    /** Shows again a group kept as it is (the undo of dismiss()). */
    public function undismiss(Request $request, Dismissals $dismissals): RedirectResponse
    {
        $data = $request->validate([
            'tier' => ['required', 'string', 'in:'.implode(',', SimilarFinder::SHOT_TIERS)],
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
        ]);

        $dismissals->forget((int) Auth::id(), (string) $data['tier'], (string) $data['signature']);

        return back();
    }

    /**
     * After shots were trashed from groups of a shot tier: every group that
     * still has two or more live shots is kept as it is.
     *
     * @param  list<array{ids: list<string>, bytes: int, largest: int, unique: int}>  $groups
     * @param  array<string, int>  $membership
     * @param  list<string>  $trashed
     */
    private function dismissKept(int $userId, string $tier, array $groups, Dismissals $dismissals, array $membership, array $trashed): void
    {
        $touched = [];

        foreach ($trashed as $id) {
            $index = $membership[strtolower($id)] ?? null;

            if ($index !== null && isset($groups[$index])) {
                $touched[$index] = true;
            }
        }

        $gone = array_flip(array_map('strtolower', $trashed));

        foreach (array_keys($touched) as $index) {
            $ids = array_values(array_filter($groups[$index]['ids'], fn (string $id): bool => ! isset($gone[strtolower($id)])));
            $live = File::query()
                ->where('user_id', $userId)
                ->whereIn('id', $ids)
                ->notTrashed()
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();

            if (count($live) >= 2) {
                $dismissals->dismiss($userId, $tier, $live);
            }
        }
    }

    /**
     * Computes the missing checksums of the owner's live files for a few
     * seconds, as tidebox:checksum does: only while the row still points
     * at the blob that was hashed, and never for a blob that is missing or
     * whose size differs from the row. Files larger than
     * CHECKSUM_MAX_BYTES are left to the command.
     */
    public function checksums(BlobStore $blobs): RedirectResponse
    {
        $userId = (int) Auth::id();

        /** @var Lock $lock */
        $lock = Cache::lock('cloudspace:duplicates-checksums:'.$userId, 120);

        if (! $lock->get()) {
            Inertia::flash('duplicateChecksums', ['busy' => true]);

            return back();
        }

        $started = microtime(true);
        $hashed = 0;
        $failed = [];
        $outOfTime = false;

        try {
            $blobs->assertAvailable();

            do {
                $rows = $this->uncheckedQuery($userId)
                    ->where('size', '<=', self::CHECKSUM_MAX_BYTES)
                    ->when($failed !== [], fn (Builder $q) => $q->whereNotIn('id', array_slice($failed, 0, self::CHUNK)))
                    // Small files first: the most files per request.
                    ->orderBy('size')
                    ->orderBy('id')
                    ->limit(self::CHECKSUM_CHUNK)
                    ->get(['id', 'disk_path', 'size']);

                foreach ($rows as $row) {
                    if (microtime(true) - $started > self::CHECKSUM_BUDGET_SECONDS) {
                        $outOfTime = true;

                        break;
                    }

                    try {
                        $sha256 = $this->hashBlob($blobs, (string) $row->disk_path, $row->size);

                        if ($sha256 === null) {
                            $failed[] = (string) $row->id;

                            continue;
                        }

                        // A plain update of the checksum alone: no model
                        // events, no updated_at; and only while the row
                        // still holds the content that was hashed.
                        $hashed += File::query()
                            ->whereKey($row->id)
                            ->where('disk_path', $row->disk_path)
                            ->whereNull('sha256')
                            ->toBase()
                            ->update(['sha256' => $sha256]);
                    } catch (Throwable $e) {
                        report($e);
                        $failed[] = (string) $row->id;
                    }
                }
            } while (! $outOfTime && $rows->count() === self::CHECKSUM_CHUNK && count($failed) < self::CHUNK);
        } catch (Throwable $e) {
            report($e);

            Inertia::flash('duplicateChecksums', ['unavailable' => true]);

            return back();
        } finally {
            $lock->release();
        }

        $counts = $this->uncheckedCounts($userId);

        Inertia::flash('duplicateChecksums', [
            'hashed' => $hashed,
            'failed' => count($failed),
            'remaining' => $counts['total'],
            'large' => $counts['large'],
        ]);

        return back();
    }

    /**
     * Computes missing fingerprints of the owner's photos, videos and
     * documents, then the missing photo quality, for a few seconds, as
     * tidebox:fingerprints does.
     */
    public function fingerprints(Fingerprinter $fingerprinter, PhotoQuality $quality): RedirectResponse
    {
        $userId = (int) Auth::id();

        /** @var Lock $lock */
        $lock = Cache::lock('cloudspace:duplicates-fingerprints:'.$userId, 120);

        if (! $lock->get()) {
            Inertia::flash('duplicateFingerprints', ['busy' => true]);

            return back();
        }

        $started = microtime(true);
        $done = 0;
        $failed = 0;

        try {
            $passes = [
                [fn () => $fingerprinter->pendingQuery($userId), fn (File $file) => $fingerprinter->compute($file)?->error],
            ];

            if ($quality->available()) {
                $passes[] = [fn () => $quality->pendingQuery($userId), fn (File $file) => $quality->compute($file)?->error];
            }

            foreach ($passes as [$pending, $compute]) {
                $after = null;

                do {
                    $rows = $pending()
                        ->when($after !== null, fn (Builder $q) => $q->where('files.id', '>', $after))
                        ->orderBy('files.id')
                        ->limit(self::CHECKSUM_CHUNK)
                        ->get(['files.id', 'files.user_id', 'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path']);

                    foreach ($rows as $file) {
                        if (microtime(true) - $started > self::CHECKSUM_BUDGET_SECONDS) {
                            break 3;
                        }

                        $after = (string) $file->id;
                        $compute($file) === null ? $done++ : $failed++;
                    }
                } while ($rows->count() === self::CHECKSUM_CHUNK);
            }
        } finally {
            $lock->release();
        }

        Inertia::flash('duplicateFingerprints', [
            'done' => $done,
            'failed' => $failed,
            'remaining' => $this->unprintedCount($userId),
        ]);

        return back();
    }

    // ── Groups ────────────────────────────────────────────────────────────────

    /**
     * One row per group of identical live files: sha256, size, copies and
     * reclaimable (the bytes the extra copies take). Empty files are left
     * out: they take no space, and empty placeholders (.gitkeep,
     * __init__.py) are usually meant to be there.
     */
    private function groupsQuery(int $userId, int $minSize): QueryBuilder
    {
        return $this->liveChecksummed(DB::table('files'), $userId)
            ->where('size', '>=', max(1, $minSize))
            ->select(['sha256', 'size'])
            ->selectRaw('count(*) as copies')
            ->selectRaw('(count(*) - 1) * size as reclaimable')
            ->groupBy('sha256', 'size')
            ->havingRaw('count(*) > 1');
    }

    /**
     * The user's live files that have a checksum, written with the very
     * predicate of the partial index files_user_sha256_idx on PostgreSQL
     * (a bound "false" would not let the planner match it).
     */
    private function liveChecksummed(QueryBuilder $query, int $userId): QueryBuilder
    {
        $query->where('user_id', $userId)->whereNotNull('sha256');

        if ($query->getConnection()->getDriverName() === 'pgsql') {
            return $query->whereRaw("type = 'file'")->whereRaw('is_trashed = false');
        }

        return $query->where('type', 'file')->where('is_trashed', false);
    }

    /**
     * The groups of one page with their members, ready for the page.
     *
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function groups(int $userId, Collection $rows, KeepAdvisor $advisor): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $wanted = [];

        foreach ($rows as $row) {
            $wanted[$this->groupKey((string) $row->sha256, (int) $row->size)] = (int) $row->copies;
        }

        $members = new EloquentCollection;

        foreach (array_chunk($rows->pluck('sha256')->unique()->values()->all(), self::CHUNK) as $chunk) {
            $members = $members->merge(
                File::query()
                    ->where('user_id', $userId)
                    ->where('type', 'file')
                    ->notTrashed()
                    ->whereIn('sha256', $chunk)
                    ->select([
                        'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                        'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                        'files.sha256', 'files.modified_at', 'files.created_at', 'files.is_starred',
                        'files.is_trashed', 'files.taken_at',
                    ])
                    ->with('mediaMeta:file_id,width,height,gps_lat,camera_model,duration')
                    ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()])
                    ->get()
            );
        }

        /** @var array<string, list<File>> $byGroup */
        $byGroup = [];

        foreach ($members as $file) {
            $key = $this->groupKey((string) $file->sha256, (int) $file->size);

            if (isset($wanted[$key])) {
                $byGroup[$key][] = $file;
            }
        }

        // Oldest content first, then the order in which they were added.
        foreach ($byGroup as $key => $files) {
            usort($files, fn (File $a, File $b): int => [$this->dateOf($a), (string) $a->created_at?->toISOString(), (string) $a->id]
                <=> [$this->dateOf($b), (string) $b->created_at?->toISOString(), (string) $b->id]);
            $byGroup[$key] = array_slice($files, 0, self::MEMBERS_MAX);
        }

        $shown = new EloquentCollection(array_merge(...array_values($byGroup ?: [[]])));
        FilePaths::for($shown);
        $sharedVia = $this->sharedInfo($userId, $shown);

        $groups = [];

        foreach ($rows as $row) {
            $key = $this->groupKey((string) $row->sha256, (int) $row->size);
            $files = $byGroup[$key] ?? [];

            // Changed between the two queries (a copy trashed or edited
            // meanwhile): not a group any more.
            if (count($files) < 2) {
                continue;
            }

            $groups[] = $this->present(
                $key,
                SimilarFinder::TIER_IDENTICAL,
                $files,
                max(count($files), (int) $row->copies),
                $sharedVia,
                $advisor,
            );
        }

        return $groups;
    }

    /**
     * The similar groups of one page with their members, ready for the page.
     *
     * @param  list<array{ids: list<string>, bytes: int, largest: int, unique: int}>  $slice
     * @return list<array<string, mixed>>
     */
    private function similarGroups(int $userId, string $tier, array $slice, KeepAdvisor $advisor): array
    {
        if ($slice === []) {
            return [];
        }

        $ids = array_values(array_unique(array_merge(...array_column($slice, 'ids'))));
        $files = new EloquentCollection;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $files = $files->merge(
                File::query()
                    ->where('user_id', $userId)
                    ->where('type', 'file')
                    ->notTrashed()
                    ->whereIn('id', $chunk)
                    ->select([
                        'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                        'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                        'files.sha256', 'files.modified_at', 'files.created_at', 'files.is_starred',
                        'files.is_trashed', 'files.taken_at',
                    ])
                    ->with('mediaMeta:file_id,width,height,gps_lat,camera_model,duration')
                    ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()])
                    ->get()
            );
        }

        $byId = $files->keyBy(fn (File $file) => strtolower((string) $file->id));
        FilePaths::for($files);
        $sharedVia = $this->sharedInfo($userId, $files);
        $quality = $tier === SimilarFinder::TIER_DOCUMENTS ? [] : $this->qualityOf($files);
        $groups = [];

        foreach ($slice as $group) {
            $members = array_values(array_filter(array_map(fn (string $id) => $byId->get(strtolower($id)), $group['ids'])));

            if (count($members) < 2) {
                continue;
            }

            // Bursts in the order they were shot; other tiers oldest content first.
            usort($members, $tier === SimilarFinder::TIER_BURSTS
                ? fn (File $a, File $b): int => [(string) $a->taken_at?->toISOString(), $a->name, (string) $a->id] <=> [(string) $b->taken_at?->toISOString(), $b->name, (string) $b->id]
                : fn (File $a, File $b): int => [$this->dateOf($a), (string) $a->id] <=> [$this->dateOf($b), (string) $b->id]);
            $members = array_slice($members, 0, self::MEMBERS_MAX);

            $groups[] = $this->present(
                $tier.':'.md5(implode(',', $group['ids'])),
                $tier,
                $members,
                count($group['ids']),
                $sharedVia,
                $advisor,
                $quality,
            );
        }

        return $groups;
    }

    /**
     * One group for the page: its members, the copy to keep and why.
     *
     * @param  list<File>  $files
     * @param  array<string, array{direct: bool, folder: ?string}>  $sharedVia
     * @param  array<string, array{score: int, sharpness: float, flags: list<string>}>  $quality  by lower-case file id
     * @return array<string, mixed>
     */
    private function present(string $key, string $tier, array $files, int $copies, array $sharedVia, KeepAdvisor $advisor, array $quality = []): array
    {
        $members = array_map(fn (File $file) => $this->member(
            $file,
            $sharedVia[(string) $file->id] ?? null,
            $quality[strtolower((string) $file->id)] ?? null,
        ), $files);
        $visual = in_array($tier, [SimilarFinder::TIER_PHOTOS, SimilarFinder::TIER_BURSTS, SimilarFinder::TIER_SIMILAR, SimilarFinder::TIER_VIDEOS], true)
            || array_filter($members, fn (array $m): bool => $m['width'] !== null) !== [];

        $advice = $advisor->advise(array_map(fn (array $m): array => [
            ...$m,
            'shared' => $m['shares_count'] > 0 || $m['shared_via'] !== null,
            'time' => (string) ($m['modified_at'] ?? ''),
        ], $members), $visual, in_array($tier, SimilarFinder::SHOT_TIERS, true));

        $sizes = array_column($members, 'size', 'id');
        $kept = $advice['keep'] !== null ? (int) ($sizes[$advice['keep']] ?? 0) : 0;
        $sameSize = count(array_unique($sizes)) === 1;

        return [
            'key' => $key,
            'tier' => $tier,
            'size' => $sameSize ? (int) reset($sizes) : null,
            'copies' => $copies,
            'reclaimable' => array_sum($sizes) - $kept,
            'suggested' => $advice['keep'],
            'reasons' => $advice['reasons'],
            'members' => array_map(fn (array $m): array => [
                ...$m,
                'notes' => $advice['notes'][$m['id']] ?? [],
            ], $members),
        ];
    }

    /**
     * Sort key of a copy: when its content last changed, else when it was
     * added. An ISO string compares in time order.
     */
    private function dateOf(File $file): string
    {
        return (string) ($file->modified_at ?? $file->created_at)?->toISOString();
    }

    /**
     * @param  array{direct: bool, folder: ?string}|null  $shared
     * @param  array{score: int, sharpness: float, flags: list<string>}|null  $quality
     * @return array<string, mixed>
     */
    private function member(File $file, ?array $shared, ?array $quality = null): array
    {
        $meta = $file->relationLoaded('mediaMeta') ? $file->mediaMeta : null;

        return [
            'id' => (string) $file->id,
            'name' => $file->name,
            'size' => (int) $file->size,
            'width' => $meta?->width !== null ? (int) $meta->width : null,
            'height' => $meta?->height !== null ? (int) $meta->height : null,
            'duration' => $meta?->duration !== null ? (float) $meta->duration : null,
            'has_location' => $meta?->gps_lat !== null,
            'has_camera' => $meta?->camera_model !== null,
            'parent_id' => $file->parent_id,
            'parent_path' => (string) ($file->getAttribute('parent_path') ?? ''),
            'mime_type' => $file->mime_type,
            'is_image' => $file->isImage(),
            'thumb_url' => $file->thumbUrl(),
            'download_url' => $file->disk_path ? $file->downloadUrl() : null,
            'modified_at' => ($file->modified_at ?? $file->created_at)?->toISOString(),
            'created_at' => $file->created_at?->toISOString(),
            'taken_at' => $file->taken_at?->toISOString(),
            // Measured quality of a photo (PhotoQuality), when known.
            'quality' => $quality,
            'is_starred' => (bool) $file->is_starred,
            'shares_count' => (int) ($file->getAttribute('shares_count') ?? 0),
            // Name of the shared folder it is visible through, if any.
            'shared_via' => $shared['folder'] ?? null,
        ];
    }

    /**
     * Fresh quality measures of $files, by lower-case id: score, sharpness
     * and the flags the page shows (blurry, dark, bright).
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{score: int, sharpness: float, flags: list<string>}>
     */
    private function qualityOf(Collection $files): array
    {
        $paths = [];

        foreach ($files as $file) {
            if ($file->disk_path !== null) {
                $paths[strtolower((string) $file->id)] = (string) $file->disk_path;
            }
        }

        $quality = [];

        foreach (array_chunk(array_keys($paths), self::CHUNK) as $chunk) {
            $rows = DB::table('file_quality')
                ->whereIn('file_id', $chunk)
                ->whereNull('error')
                ->whereNotNull('score')
                ->get(['file_id', 'source_path', 'sharpness', 'brightness', 'dark', 'bright', 'score']);

            foreach ($rows as $row) {
                $id = strtolower((string) $row->file_id);

                // Measured on content the file no longer has.
                if (($paths[$id] ?? null) !== (string) $row->source_path) {
                    continue;
                }

                $quality[$id] = [
                    'score' => (int) $row->score,
                    'sharpness' => (float) $row->sharpness,
                    'flags' => PhotoQuality::flags($row),
                ];
            }
        }

        return $quality;
    }

    /** Files still waiting for a fingerprint or, photos, for their quality. */
    private function unprintedCount(int $userId): int
    {
        $prints = app(Fingerprinter::class)->pendingQuery($userId)->select('files.id');
        $measure = app(PhotoQuality::class);

        // Without ffmpeg the quality cannot be measured: not "to do".
        if (! $measure->available()) {
            return (clone $prints)->count();
        }

        $quality = $measure->pendingQuery($userId)->select('files.id');

        return File::query()
            ->where('user_id', $userId)
            ->where(fn (Builder $q) => $q->whereIn('id', $prints)->orWhereIn('id', $quality))
            ->count();
    }

    private function groupKey(string $sha256, int $size): string
    {
        return strtolower($sha256).':'.$size;
    }

    /**
     * What a kept copy keeps alive: its identical copies, or the copies of
     * its similar group.
     *
     * @param  array<string, int>|null  $membership
     */
    private function survivorKey(File $file, ?array $membership): string
    {
        if ($membership !== null) {
            return 'group:'.($membership[strtolower((string) $file->id)] ?? 'none:'.$file->id);
        }

        return $this->groupKey((string) $file->sha256, (int) $file->size);
    }

    // ── Sharing ───────────────────────────────────────────────────────────────

    /**
     * Which of $files visitors can reach through a working public link:
     * a link to the file itself, or a view/download link to one of its
     * folders (an upload-only link never shows the folder's content).
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{direct: bool, folder: ?string}> keyed by file id; files that are not shared are absent
     */
    private function sharedInfo(int $userId, Collection $files): array
    {
        if ($files->isEmpty()) {
            return [];
        }

        $ids = $files->pluck('id')->map(fn ($id) => (string) $id)->all();
        $direct = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (Share::query()->active()->whereIn('file_id', $chunk)->pluck('file_id') as $id) {
                $direct[(string) $id] = true;
            }
        }

        $sharedFolders = Share::query()
            ->active()
            ->where('permission', '!=', 'upload')
            ->whereHas('file', fn (Builder $q) => $q
                ->where('user_id', $userId)
                ->where('type', 'folder')
                ->notTrashed())
            ->pluck('file_id')
            ->map(fn ($id) => (string) $id)
            ->flip()
            ->all();

        $folders = $sharedFolders === [] ? [] : $this->ancestorRows($userId, $files);

        $info = [];

        foreach ($files as $file) {
            $id = (string) $file->id;
            $via = null;

            if ($sharedFolders !== []) {
                $current = $file->parent_id === null ? null : (string) $file->parent_id;
                $seen = [];

                while ($current !== null && isset($folders[$current]) && ! isset($seen[$current])) {
                    if (isset($sharedFolders[$current])) {
                        $via = $folders[$current]['name'];

                        break;
                    }

                    $seen[$current] = true;
                    $current = $folders[$current]['parent_id'];
                }
            }

            if (isset($direct[$id]) || $via !== null) {
                $info[$id] = ['direct' => isset($direct[$id]), 'folder' => $via];
            }
        }

        return $info;
    }

    /**
     * Every folder above $files, loaded one tree level per query.
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{name: string, parent_id: ?string}>
     */
    private function ancestorRows(int $userId, Collection $files): array
    {
        $folders = [];
        $pending = $files->pluck('parent_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        for ($depth = 0; $pending !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $next = [];

            foreach (array_chunk($pending, self::CHUNK) as $chunk) {
                $rows = File::query()
                    ->where('user_id', $userId)
                    ->whereIn('id', $chunk)
                    ->toBase()
                    ->get(['id', 'parent_id', 'name']);

                foreach ($rows as $row) {
                    $id = (string) $row->id;
                    $parentId = $row->parent_id === null ? null : (string) $row->parent_id;
                    $folders[$id] = ['name' => (string) $row->name, 'parent_id' => $parentId];

                    if ($parentId !== null && ! isset($folders[$parentId])) {
                        $next[$parentId] = true;
                    }
                }
            }

            $pending = array_values(array_diff(array_keys($next), array_keys($folders)));
        }

        return $folders;
    }

    // ── Resolve helpers ───────────────────────────────────────────────────────

    /**
     * The owner's rows among $ids, locked until the transaction ends so a
     * parallel request cannot trash the copy being kept.
     *
     * @param  list<string>  $ids
     * @return EloquentCollection<string, File> keyed by id
     */
    private function lockedFiles(int $userId, array $ids): EloquentCollection
    {
        $rows = new EloquentCollection;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = $rows->merge(
                File::query()
                    ->where('user_id', $userId)
                    ->whereIn('id', $chunk)
                    ->lockForUpdate()
                    ->get()
            );
        }

        return $rows->keyBy(fn (File $file) => strtolower((string) $file->id));
    }

    /**
     * A refusal of the resolve request: a stable machine code for the page
     * and a translated message.
     *
     * @param  array<string, mixed>  $replace
     */
    private function refusal(string $code, array $replace = [], string $field = 'resolutions'): ValidationException
    {
        $message = isset($replace['count'])
            ? trans_choice('duplicates.'.$code, (int) $replace['count'], $replace)
            : __('duplicates.'.$code, $replace);

        return ValidationException::withMessages([
            $field => $message,
            'code' => $code,
        ]);
    }

    // ── Checksums ─────────────────────────────────────────────────────────────

    /** The user's live files that have content but no checksum yet. */
    private function uncheckedQuery(int $userId): Builder
    {
        return File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->notTrashed()
            ->whereNotNull('disk_path')
            ->whereNull('sha256');
    }

    /**
     * @return array{total: int, large: int}
     */
    private function uncheckedCounts(int $userId): array
    {
        $row = $this->uncheckedQuery($userId)
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when size > ? then 1 else 0 end), 0) as large', [self::CHECKSUM_MAX_BYTES])
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'large' => (int) ($row->large ?? 0),
        ];
    }

    /** SHA-256 of a blob, or null when it is missing or its size differs from the row. */
    private function hashBlob(BlobStore $blobs, string $path, mixed $expectedSize): ?string
    {
        $disk = $blobs->disk();

        if ($path === '' || ! $disk->exists($path)) {
            return null;
        }

        if ($expectedSize !== null && (int) $disk->size($path) !== (int) $expectedSize) {
            return null;
        }

        if ($blobs->isLocal()) {
            return $blobs->sha256OfFile($blobs->absolutePath($path));
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException('The blob cannot be read.');
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    // ── Request ───────────────────────────────────────────────────────────────

    /** The ?tier= tab, one of SimilarFinder::TIERS (anything else is identical). */
    private function tier(Request $request): string
    {
        $tier = $request->query('tier');

        return is_string($tier) && in_array($tier, SimilarFinder::TIERS, true) ? $tier : SimilarFinder::TIER_IDENTICAL;
    }

    /** The ?min= filter, one of MIN_SIZES (anything else is 0). */
    private function minSize(Request $request): int
    {
        $min = $request->query('min');

        if (! is_string($min) || ! ctype_digit($min)) {
            return 0;
        }

        return in_array((int) $min, self::MIN_SIZES, true) ? (int) $min : 0;
    }
}
