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
 * folder paths.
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
        ]);

        $parent = $this->ownedFolder($request, $folder);
        $sort = $data['sort'] ?? 'name';
        $type = $data['type'] ?? null;

        $query = FileItem::select(File::query())
            ->where('user_id', $this->userId($request))
            ->where('parent_id', $parent?->id)
            ->notTrashed()
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->when($type === 'folder', fn ($query) => $query->withExists([
                'children as has_children' => fn ($children) => $children->where('type', 'folder')->where('is_trashed', false),
            ]))
            ->searchOrder($sort);

        [$items, $next] = $this->offsetPage($request, $query, self::PAGE_DEFAULT, self::PAGE_MAX, [
            'folder' => $parent?->id,
            'sort' => $sort,
            'type' => $type,
        ]);

        return response()->json([
            'folder' => $parent === null ? null : FileItem::from($parent),
            'items' => FileItem::collection($items),
            'next_cursor' => $next,
        ]);
    }

    /** POST /api/v1/folders {parent_id, name, color?, icon?} */
    public function store(Request $request, FileActions $actions, FileTree $tree): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:1024'],
            ...FolderAppearance::rules(),
        ]);

        $userId = $this->userId($request);

        try {
            $folder = $actions->mkdir($userId, $data['parent_id'] ?? null, $data['name'], FolderAppearance::from($data));
        } catch (NameConflict $e) {
            $parentId = $tree->resolveFolder($data['parent_id'] ?? null, $userId)?->id;
            $existing = $tree->liveChild($userId, $parentId, FileName::normalize($data['name']));

            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), [
                'existing' => $existing === null ? null : FileItem::from($this->reload($existing)),
            ]);
        }

        return response()->json(['item' => FileItem::from($this->reload($folder))], 201);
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

        $folders = $tree->ensurePaths($this->userId($request), $data['parent_id'] ?? null, $paths);

        // An object even when every key looks like a list index ("0", "1").
        return response()->json(['folders' => (object) $folders]);
    }
}
