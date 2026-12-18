<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\NameConflict;
use App\Http\Resources\Api\FileItem;
use App\Services\FileActions;
use App\Services\FileTree;
use App\Support\FileName;
use App\Support\FolderAppearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One item: read it (with its rev as ETag), its trail from the root,
 * rename and star it.
 */
class FilesController extends ApiController
{
    /** GET /api/v1/files/{file}: the item, in the trash or not. */
    public function show(Request $request, string $file): Response
    {
        $item = $this->ownedItem($request, $file);
        $etag = '"r'.(int) $item->rev.'"';

        $response = response()->json(['item' => FileItem::from($item)]);
        $response->headers->set('ETag', $etag);

        $ifNoneMatch = array_map('trim', explode(',', (string) $request->header('If-None-Match', '')));

        // rev does not move when the media scan fills the metadata in: a
        // photo or video not inspected yet is always sent in full.
        $pending = FileItem::isMedia($item) && $item->getRelation('mediaMeta') === null;

        if (! $pending && (in_array($etag, $ifNoneMatch, true) || in_array('W/'.$etag, $ifNoneMatch, true))) {
            $response->setNotModified();
        }

        return $response;
    }

    /** GET /api/v1/files/{file}/path: root first, the item last. */
    public function path(Request $request, string $file, FileTree $tree): JsonResponse
    {
        $item = $this->ownedItem($request, $file);

        $path = [['id' => null, 'name' => null]];

        foreach ($tree->ancestors((string) $item->id) as $ancestor) {
            $path[] = ['id' => (string) $ancestor->id, 'name' => $ancestor->name, 'is_trashed' => (bool) $ancestor->is_trashed];
        }

        $path[] = ['id' => (string) $item->id, 'name' => $item->name, 'is_trashed' => (bool) $item->is_trashed];

        return response()->json(['path' => $path]);
    }

    /** PATCH /api/v1/files/{file} {name?, is_starred?, color?, icon?} with an optional If-Match: "r<rev>". */
    public function update(Request $request, string $file, FileActions $actions, FileTree $tree): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:1024'],
            'is_starred' => ['sometimes', 'boolean'],
            ...FolderAppearance::rules(),
        ]);

        $appearance = FolderAppearance::from($data);

        if (! array_key_exists('name', $data) && ! array_key_exists('is_starred', $data) && $appearance === []) {
            throw ValidationException::withMessages(['name' => 'Send a new name, is_starred, color or icon.']);
        }

        $item = $this->ownedItem($request, $file);

        if ($item->is_trashed) {
            throw ApiProblem::trashed();
        }

        if ($appearance !== [] && $item->type !== 'folder') {
            throw ValidationException::withMessages(['color' => __('files.appearance_folders_only')]);
        }

        $this->checkIfMatch($request, $item);

        try {
            $actions->update(
                $item,
                isset($data['name']) ? (string) $data['name'] : null,
                array_key_exists('is_starred', $data) ? (bool) $data['is_starred'] : null,
                $appearance,
            );
        } catch (NameConflict $e) {
            $existing = $tree->liveChild((int) $item->user_id, $item->parent_id, FileName::normalize((string) $data['name']), (string) $item->id);

            throw new ApiProblem(409, 'name_conflict', $e->getMessage(), [
                'existing' => $existing === null ? null : FileItem::from($this->reload($existing)),
            ]);
        }

        $fresh = $this->reload($item);

        $response = response()->json(['item' => FileItem::from($fresh)]);
        $response->headers->set('ETag', '"r'.(int) $fresh->rev.'"');

        return $response;
    }
}
