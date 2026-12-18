<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\FileActions;
use App\Support\FilePaths;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The trash: move items there, list, restore, delete for good, empty.
 */
class TrashController extends ApiController
{
    public function __construct(private FileActions $actions) {}

    /** GET /api/v1/trash: items deleted on their own, most recently deleted first. */
    public function index(Request $request): JsonResponse
    {
        // trashed_at can repeat (a bulk delete) or be missing on old rows:
        // the id makes the order total.
        $query = FileItem::select(File::query())
            ->where('user_id', $this->userId($request))
            ->trashRoots()
            ->orderByRaw('CASE WHEN trashed_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('trashed_at')
            ->orderBy('id');

        [$items, $next] = $this->offsetPage($request, $query, FoldersController::PAGE_DEFAULT, FoldersController::PAGE_MAX, ['trash' => true]);

        return response()->json([
            'items' => FileItem::collection(FilePaths::for($items)),
            'next_cursor' => $next,
            'retention_days' => (int) config('tidebox.trash_retention_days'),
        ]);
    }

    /**
     * POST /api/v1/files/trash {ids, expected_revs?}
     *
     * (people_sharing) Items of a folder another account shared with the
     * user for editing go to that owner's trash, one by one, each needing
     * "edit" from a folder above it (never the shared item itself). One id
     * the user reaches but may not delete refuses the whole request (403
     * permission_denied) before anything moves.
     */
    public function trash(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'string', 'max:64'],
            'expected_revs' => ['sometimes', 'nullable', 'array'],
            'expected_revs.*' => ['integer', 'min:1'],
        ]);

        $userId = $this->userId($request);
        $user = $this->user($request);
        $ids = self::ids($data['ids']);
        $access = $this->access();

        // The other accounts' items among the ids that the user reaches.
        $candidates = File::query()
            ->whereIn('id', array_values(array_filter($ids, fn (string $id) => Str::isUuid($id))))
            ->where('user_id', '!=', $userId)
            ->notTrashed()
            ->get();
        $access->prime($user, $candidates);
        $foreign = $candidates
            ->filter(fn (File $file) => $access->permission($user, $file) !== null)
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        foreach ($foreign as $file) {
            if (! $access->allows($user, $file, 'manage')) {
                throw ApiProblem::permissionDenied();
            }
        }

        $expected = $data['expected_revs'] ?? [];
        $rows = null;

        if ($expected !== [] && $foreign->isNotEmpty()) {
            $rows = File::query()
                ->where('user_id', $userId)
                ->whereIn('id', array_values(array_filter(array_map('strval', array_keys($expected)), fn (string $id) => Str::isUuid($id))))
                ->get(['id', 'rev'])
                ->concat($foreign->values());
        }

        $stale = $this->staleRevs($userId, $expected, $rows);

        if ($stale !== []) {
            throw $this->staleProblem($request, $stale);
        }

        $result = $this->actions->trash($userId, $ids);

        if ($foreign->isEmpty()) {
            return response()->json($result);
        }

        $missing = [];

        foreach ($result['missing'] as $id) {
            // Fetched again: trashing a folder may have taken it already.
            $file = $foreign->has($id) ? File::query()->find($id) : null;

            if ($file === null || $file->is_trashed) {
                $missing[] = $id;

                continue;
            }

            $file->trashTree();
            $result['trashed'][] = $id;
        }

        $result['missing'] = $missing;

        return response()->json($result);
    }

    /** POST /api/v1/trash/restore {ids} */
    public function restore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'string', 'max:64'],
        ]);

        $result = $this->actions->restore($this->userId($request), self::ids($data['ids']));

        $restored = FileItem::withMedia(FileItem::select(File::query())
            ->whereIn('id', array_map(fn (File $file) => (string) $file->id, $result['restored']))
            ->get())
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        return response()->json([
            'restored' => array_values(array_filter(array_map(
                fn (File $file) => ($row = $restored->get(strtolower((string) $file->id))) === null ? null : FileItem::from($row),
                $result['restored'],
            ))),
            'missing' => $result['missing'],
        ]);
    }

    /** POST /api/v1/trash/delete {ids}: only items in the trash, else 409 not_in_trash. */
    public function delete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'string', 'max:64'],
        ]);

        return response()->json($this->actions->deleteForever($this->userId($request), self::ids($data['ids']), strict: true));
    }

    /** DELETE /api/v1/trash */
    public function empty(Request $request): JsonResponse
    {
        return response()->json(['deleted' => $this->actions->emptyTrash($this->userId($request))]);
    }
}
