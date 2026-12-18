<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\NameConflict;
use App\Http\Controllers\FileTreeController;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\FileActions;
use App\Services\FileSearch;
use App\Services\FileTree;
use App\Support\FileName;
use App\Support\FolderAppearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Folders: list the children of a folder, create one folder, create
 * folder paths. (people_sharing) A folder another account shared with the
 * user is listed with "view" and takes new folders with "edit"; what is
 * made there is the owner's.
 */
class FoldersController extends ApiController
{
    public const PAGE_DEFAULT = 200;

    public const PAGE_MAX = 1000;

    /** GET /api/v1/folders/{folder}/children ({folder} = id or "root") */
    public function children(Request $request, string $folder): JsonResponse
    {
        $data = $request->validate([
            'sort' => ['sometimes', 'nullable', 'string', Rule::in(FileSearch::SORTS)],
            'type' => ['sometimes', 'nullable', 'string', Rule::in(['folder', 'file'])],
            // (files_without_media) media=hide leaves photos and videos out,
            // as the Files view does; media=only lists just them, newest
            // capture first (the pictures of one folder).
            'media' => ['sometimes', 'nullable', 'string', Rule::in(['show', 'hide', 'only'])],
        ]);

        $parent = $this->reachableFolder($request, $folder);
        $ownerId = $parent === null ? $this->userId($request) : (int) $parent->user_id;
        $sort = $data['sort'] ?? 'name';
        $type = $data['type'] ?? null;
        $media = $data['media'] ?? 'show';
        $hideMedia = $media === 'hide';
        $here = fn () => File::query()
            ->where('user_id', $ownerId)
            ->where('parent_id', $parent?->id)
            ->notTrashed();

        $query = FileItem::select($here())
            ->when($hideMedia, fn ($query) => $query->withoutMedia())
            ->when($media === 'only', fn ($query) => $query->media())
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->when($type === 'folder', fn ($query) => $query->withExists([
                'children as has_children' => fn ($children) => $children->where('type', 'folder')->where('is_trashed', false),
            ]))
            ->when($media === 'only', fn ($query) => $query->byCaptureDate(), fn ($query) => $query->searchOrder($sort));

        [$items, $next] = $this->offsetPage($request, $query, self::PAGE_DEFAULT, self::PAGE_MAX, [
            'folder' => $parent?->id,
            'sort' => $sort,
            'type' => $type,
            'media' => $media === 'show' ? null : $media,
        ]);

        if ($ownerId !== $this->userId($request)) {
            $items = $this->annotateShared($request, $items);
        }

        $body = [
            'folder' => $parent === null ? null : $this->itemJson($request, $parent),
            'items' => FileItem::collection($items),
            'next_cursor' => $next,
        ];

        if ($hideMedia) {
            // How many photos and videos were left out, directly in this folder.
            $body['hidden_media'] = $here()->media()->count();
        }

        return response()->json($body);
    }

    /** POST /api/v1/folders {parent_id, name, color?, icon?} */
    public function store(Request $request, FileActions $actions, FileTree $tree): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:1024'],
            ...FolderAppearance::rules(),
        ]);

        $userId = $this->writableOwner($request, $data['parent_id'] ?? null);

        try {
            $folder = $actions->mkdir($userId, $data['parent_id'] ?? null, $data['name'], FolderAppearance::from($data));
        } catch (NameConflict $e) {
            $parentId = $tree->resolveFolder($data['parent_id'] ?? null, $userId)?->id;
            $existing = $tree->liveChild($userId, $parentId, FileName::normalize($data['name']));

            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), [
                'existing' => $existing === null ? null : $this->itemJson($request, $this->reload($existing)),
            ]);
        }

        return response()->json(['item' => $this->itemJson($request, $this->reload($folder))], 201);
    }

    /** POST /api/v1/folders/ensure {parent_id, paths} */
    public function ensure(Request $request, FileTree $tree): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'paths' => ['required', 'array', 'min:1', 'max:1000'],
            // An empty path reaches us as null (ConvertEmptyStringsToNull);
            // it is refused below with the same code as any other bad name.
            'paths.*' => ['present', 'max:4096'],
        ]);

        $paths = FileTreeController::untrimmedPaths($request, $data['paths']);

        $folders = $tree->ensurePaths($this->writableOwner($request, $data['parent_id'] ?? null), $data['parent_id'] ?? null, $paths);

        // An object even when every key looks like a list index ("0", "1").
        return response()->json(['folders' => (object) $folders]);
    }
}
