<?php

namespace App\Services;

use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Jobs\CopyFiles;
use App\Models\File;
use Illuminate\Support\Str;

/**
 * One copy request of the web app or the mobile API, after validation:
 * resolve the target and the sources, then copy in the request or hand
 * the work to the queue (App\Jobs\CopyFiles) when it is large. See
 * FileTreeController::copy() for the policies.
 */
class CopyRequests
{
    public function __construct(
        private FileTree $tree,
        private FileCopier $copier,
        private CopyJobs $jobs,
    ) {}

    /**
     * $userId owns the destination (the copies, the quota). By default the
     * sources are theirs too; the web app passes $sourceUserId when a copy
     * leaves or enters a folder shared between accounts (after checking
     * access), and $requesterId, the account the background copy reports
     * to.
     *
     * @param  list<string>  $ids  ids of live items of the sources' owner
     * @param  array<mixed, mixed>  $resolutions  {id: policy}; malformed keys are ignored
     * @return CopyResult|array{queued: true, job: string, nodes: int, bytes: int}
     *
     * @throws InvalidSource
     * @throws InvalidParent
     * @throws TreeCycle
     * @throws MoveConflicts
     * @throws NameConflict
     * @throws CopyFailed
     * @throws StoreUnavailable
     */
    public function copy(
        int $userId,
        array $ids,
        ?string $targetId,
        string $onConflict = TreeMover::KEEP_BOTH,
        string $onFileConflict = TreeMover::KEEP_BOTH,
        array $resolutions = [],
        ?int $sourceUserId = null,
        ?int $requesterId = null,
    ): CopyResult|array {
        $ids = self::normalizeIds($ids);
        $resolutions = self::normalizeResolutions($resolutions);
        $sourceUserId ??= $userId;
        $requesterId ??= $userId;

        $target = $this->tree->resolveFolder($targetId, $userId);

        $nodes = File::query()
            ->where('user_id', $sourceUserId)
            ->whereIn('id', $ids)
            ->notTrashed()
            ->get()
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        if ($nodes->count() !== count($ids)) {
            throw new InvalidSource;
        }

        $selection = collect($ids)->map(fn (string $id) => $nodes->get($id));
        $estimate = $this->copier->estimate($selection);

        if (! FileCopier::fitsInRequest($estimate['nodes'], $estimate['bytes'])) {
            // Check what can be checked now (names under "fail", the
            // cycle, room for the copy), then hand the work over.
            $this->copier->plan($selection, $target, $onConflict, $onFileConflict, $resolutions, expand: false, destinationUserId: $userId);
            $this->copier->assertFits($userId, $estimate['bytes']);

            $job = $this->jobs->queued($requesterId, count($ids), $target?->id, $target?->name);

            CopyFiles::dispatch(
                $requesterId,
                $ids,
                $target?->id,
                $onConflict,
                $onFileConflict,
                $resolutions,
                $job,
                $sourceUserId === $requesterId ? null : $sourceUserId,
                $userId === $requesterId ? null : $userId,
            );

            return [
                'queued' => true,
                'job' => $job,
                'nodes' => $estimate['nodes'],
                'bytes' => $estimate['bytes'],
            ];
        }

        // A copy of a few hundred megabytes takes longer than the default
        // time limit, and must not stop half way when the client goes.
        @set_time_limit(0);
        ignore_user_abort(true);

        return $this->copier->execute(
            $this->copier->plan($selection, $target, $onConflict, $onFileConflict, $resolutions, destinationUserId: $userId),
        );
    }

    /**
     * Lower case, without duplicates, in the order given.
     *
     * @param  array<int, mixed>  $ids
     * @return list<string>
     */
    public static function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_map(
            static fn (mixed $id): string => strtolower((string) $id),
            $ids,
        )));
    }

    /**
     * Policies per item keyed by lower-case id; keys that are not ids are
     * dropped (validation rules do not cover keys).
     *
     * @param  array<mixed, mixed>  $resolutions
     * @return array<string, string>
     */
    public static function normalizeResolutions(array $resolutions): array
    {
        $clean = [];

        foreach ($resolutions as $id => $policy) {
            if (is_string($id) && Str::isUuid($id) && is_string($policy)) {
                $clean[strtolower($id)] = $policy;
            }
        }

        return $clean;
    }
}
