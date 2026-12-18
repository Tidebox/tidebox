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
 * rename and star it. (people_sharing) Items other accounts shared with the
 * user too: read with "view", renamed (and a folder's look changed) with
 * "edit" from a folder above them; the star stays the owner's.
 */
class FilesController extends ApiController
{
    /** GET /api/v1/files/{file}: the item, in the trash or not. */
    public function show(Request $request, string $file): Response
    {
        $item = $this->reachableItem($request, $file);
        $etag = '"r'.(int) $item->rev.'"';

        $response = response()->json(['item' => $this->itemJson($request, $item)]);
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

    /**
     * GET /api/v1/files/{file}/path: root first, the item last. For an item
     * shared with the user: from the topmost folder shared with them (no
     * root entry, nothing of the owner's tree above it) and "shared": true.
     */
    public function path(Request $request, string $file, FileTree $tree): JsonResponse
    {
        $item = $this->reachableItem($request, $file);

        if ((int) $item->user_id !== $this->userId($request)) {
            $path = [];

            foreach ($this->access()->pathFromRoot($this->user($request), $item) as $crumb) {
                $path[] = ['id' => $crumb['id'], 'name' => $crumb['name'], 'is_trashed' => false];
            }

            $path[] = ['id' => (string) $item->id, 'name' => $item->name, 'is_trashed' => false];

            return response()->json(['path' => $path, 'shared' => true]);
        }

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

        $item = $this->reachableItem($request, $file);

        if ($item->is_trashed) {
            throw ApiProblem::trashed();
        }

        // Someone else's item: the star is the owner's own mark, a new name
        // or look needs "edit" from a folder above it (never the shared item
        // itself).
        if ((int) $item->user_id !== $this->userId($request)) {
            $user = $this->user($request);

            if (array_key_exists('is_starred', $data)) {
                throw ApiProblem::permissionDenied('Only the owner can star this item.');
            }

            if (! $this->access()->allows($user, $item, 'manage')) {
                throw ApiProblem::permissionDenied();
            }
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
                'existing' => $existing === null ? null : $this->itemJson($request, $this->reload($existing)),
            ]);
        }

        $fresh = $this->reload($item);

        $response = response()->json(['item' => $this->itemJson($request, $fresh)]);
        $response->headers->set('ETag', '"r'.(int) $fresh->rev.'"');

        return $response;
    }
}
