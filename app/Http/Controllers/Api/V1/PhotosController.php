<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Services\PhotoTimeline;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * GET /api/v1/photos?folder_id=&subfolders=&kind=&limit=&cursor=: the
 * gallery, newest capture first (App\Services\PhotoTimeline), optionally
 * one type chip (kind=photo|video|screenshot|selfie|panorama|raw). Keyset
 * paging over (taken_at, id), so pages never overlap or skip a row. Items
 * carry the photo metadata fields (docs/photo-metadata.md).
 */
class PhotosController extends ApiController
{
    public const PAGE_DEFAULT = 120;

    public const PAGE_MAX = 500;

    public function __invoke(Request $request, PhotoTimeline $timeline): JsonResponse
    {
        $request->validate([
            'folder_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'subfolders' => ['sometimes', 'nullable', 'in:true,false,1,0'],
            'kind' => ['sometimes', 'nullable', 'in:'.implode(',', PhotoTimeline::CHIPS)],
        ]);

        $chip = (string) ($request->query('kind') ?: 'all');
        PhotoFields::useRequestLocale($request);

        $folderId = $request->query('folder_id');
        $folder = is_string($folderId) && $folderId !== '' ? $this->ownedFolder($request, $folderId) : null;
        $subfolders = $folder !== null && filter_var($request->query('subfolders'), FILTER_VALIDATE_BOOLEAN);

        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        // Without a chip the cursor is the one older clients hold.
        $params = ['folder' => $folder?->id, 'subfolders' => $subfolders, ...($chip !== 'all' ? ['kind' => $chip] : [])];
        $position = ApiCursor::decode(ApiCursor::from($request), $params);

        $userId = $this->userId($request);
        $query = $timeline->chip(FileItem::select($timeline->query($userId, $folder, $subfolders), 'files'), $chip);

        if ($position !== null) {
            $key = $position['k'] ?? null;

            if (! is_array($key) || count($key) !== 2 || ! is_string($key[0] ?? null) || ! is_string($key[1] ?? null)
                || preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $key[0]) !== 1 || ! Str::isUuid($key[1])) {
                throw ApiProblem::invalidCursor();
            }

            [$date, $id] = [$key[0], strtolower($key[1])];

            $query->where(function (Builder $after) use ($date, $id): void {
                $after->where('files.taken_at', '<', $date)
                    ->orWhere(fn (Builder $same) => $same->where('files.taken_at', $date)->where('files.id', '<', $id));
            });
        }

        $rows = $timeline->dated($query)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $last = $rows->last();

        return response()->json([
            'items' => FileItem::photos($rows),
            'next_cursor' => $more && $last !== null
                ? ApiCursor::encode(['k' => [(string) $last->getRawOriginal('taken_at'), (string) $last->id]], $params)
                : null,
            'undated' => $position === null ? $timeline->undated($timeline->query($userId, $folder, $subfolders)) : null,
        ]);
    }
}
