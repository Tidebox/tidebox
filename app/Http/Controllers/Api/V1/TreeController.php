<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\StaleRevisions;
use App\Exceptions\Files\TreeCycle;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\CopyJobs;
use App\Services\CopyRequests;
use App\Services\FileTree;
use App\Services\TreeMover;
use App\Support\ApiErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Move and copy items with the conflict policies of the web app, and the
 * background copies of the account.
 *
 * (people_sharing) As in the web app: a move stays inside one owner's tree
 * and, in a folder shared with the user, needs "edit" on the destination
 * and from above each item (never the shared item itself); a copy may
 * leave a shared tree (into the user's own files, "view" is enough) or
 * enter one shared for editing: the copies belong to the destination's
 * owner and count against their quota.
 */
class TreeController extends ApiController
{
    /** POST /api/v1/files/move */
    public function move(Request $request, FileTree $tree): JsonResponse
    {
        $data = $request->validate([
            ...$this->rules(),
            'expected_revs' => ['sometimes', 'nullable', 'array', 'max:1000'],
            'expected_revs.*' => ['integer', 'min:1'],
        ]);

        // Whose tree the destination is in: the user's, or the owner of a
        // folder shared with them for editing.
        $userId = $this->writableOwner($request, $data['target_id'] ?? null);
        $ids = CopyRequests::normalizeIds($data['ids']);

        $target = $tree->resolveFolder($data['target_id'] ?? null, $userId);

        $nodes = File::query()
            ->where('user_id', $userId)
            ->whereIn('id', $ids)
            ->notTrashed()
            ->get()
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        if ($nodes->count() !== count($ids)) {
            throw new InvalidSource;
        }

        if ($userId !== $this->userId($request)) {
            $user = $this->user($request);
            $this->access()->prime($user, $nodes);

            foreach ($nodes as $node) {
                if (! $this->access()->allows($user, $node, 'manage')) {
                    throw ApiProblem::permissionDenied();
                }
            }
        }

        $expected = [];

        foreach ($data['expected_revs'] ?? [] as $id => $rev) {
            $expected[strtolower((string) $id)] = (int) $rev;
        }

        try {
            $result = $tree->move(
                collect($ids)->map(fn (string $id) => $nodes->get($id)),
                $target,
                $data['on_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['on_file_conflict'] ?? TreeMover::KEEP_BOTH,
                CopyRequests::normalizeResolutions($data['resolutions'] ?? []),
                $expected,
            );
        } catch (StaleRevisions $e) {
            throw $this->staleProblem($request, $e->ids);
        } catch (MoveConflicts $e) {
            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), ['conflicts' => self::conflicts($e->conflicts)]);
        } catch (NameConflict $e) {
            // A name was taken by a concurrent write and could not be
            // settled; nothing was moved.
            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), ['conflicts' => []]);
        }

        return response()->json($result->toArray());
    }

    /** POST /api/v1/files/copy: 200 with the result, or 202 when queued. */
    public function copy(Request $request, CopyRequests $copies): JsonResponse
    {
        $data = $request->validate($this->rules());

        $userId = $this->userId($request);
        $targetOwner = $this->writableOwner($request, $data['target_id'] ?? null);
        $sourceOwner = $this->sourceOwner($request, $data['ids']);

        try {
            $result = $copies->copy(
                $targetOwner,
                $data['ids'],
                $data['target_id'] ?? null,
                $data['on_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['on_file_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['resolutions'] ?? [],
                $sourceOwner,
                $userId,
            );
        } catch (TreeCycle) {
            throw new ApiProblem(422, 'cycle', __('copy.cycle'));
        } catch (MoveConflicts $e) {
            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), ['conflicts' => self::conflicts($e->conflicts)]);
        } catch (NameConflict) {
            throw new ApiProblem(409, 'name_conflict', __('copy.name_conflict'), ['conflicts' => []]);
        }

        return is_array($result)
            ? response()->json($result, 202)
            : response()->json($result->toArray());
    }

    /** GET /api/v1/copy-jobs */
    public function jobs(Request $request, CopyJobs $jobs): JsonResponse
    {
        $list = array_map(fn (array $job): array => [
            'id' => $job['id'] ?? null,
            'state' => $job['state'] ?? null,
            'items' => (int) ($job['items'] ?? 0),
            'target_id' => $job['target_id'] ?? null,
            'target_name' => $job['target_name'] ?? null,
            'queued_at' => FileItem::date($job['queued_at'] ?? null),
            'finished_at' => FileItem::date($job['finished_at'] ?? null),
            'summary' => $job['summary'] ?? null,
            'code' => ApiErrors::copyJobCode($job['code'] ?? null),
        ], array_values($jobs->list($this->userId($request))));

        return response()->json(['jobs' => $list]);
    }

    /** DELETE /api/v1/copy-jobs/{job}: also for an unknown id. */
    public function dismissJob(Request $request, CopyJobs $jobs, string $job): JsonResponse
    {
        $jobs->dismiss($this->userId($request), strtolower($job));

        return response()->json(['dismissed' => true]);
    }

    /**
     * The one account all the items to copy belong to: the user's own
     * (checked by the copy as before), or, when any of them is someone
     * else's, after checking the user may see each of them.
     *
     * @param  array<int, mixed>  $ids
     *
     * @throws InvalidSource
     */
    private function sourceOwner(Request $request, array $ids): int
    {
        $userId = $this->userId($request);
        $ids = CopyRequests::normalizeIds($ids);

        $foreign = File::query()
            ->whereIn('id', $ids)
            ->where('user_id', '!=', $userId)
            ->exists();

        if (! $foreign) {
            return $userId;
        }

        $visible = $this->access()->visible($this->user($request), $ids);
        $owners = $visible->map(fn (File $file) => (int) $file->user_id)->unique();

        if ($visible->count() !== count($ids) || $owners->count() !== 1) {
            throw new InvalidSource;
        }

        return (int) $owners->first();
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'uuid'],
            'target_id' => ['present', 'nullable', 'string', 'max:64'],
            'on_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::POLICIES)],
            'on_file_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::FILE_POLICIES)],
            'resolutions' => ['sometimes', 'nullable', 'array', 'max:1000'],
            'resolutions.*' => ['required', 'string', Rule::in(TreeMover::RESOLUTIONS)],
        ];
    }

    /**
     * The conflicts of a "fail" move or copy with ISO dates in UTC.
     *
     * @param  list<array<string, mixed>>  $conflicts
     * @return list<array<string, mixed>>
     */
    private static function conflicts(array $conflicts): array
    {
        return array_map(function (array $conflict): array {
            if (array_key_exists('modified_at', $conflict)) {
                $conflict['modified_at'] = FileItem::date($conflict['modified_at']);
            }

            if (isset($conflict['existing']) && is_array($conflict['existing']) && array_key_exists('modified_at', $conflict['existing'])) {
                $conflict['existing']['modified_at'] = FileItem::date($conflict['existing']['modified_at']);
            }

            return $conflict;
        }, $conflicts);
    }
}
