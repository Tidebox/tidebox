<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\AutoAlbums;
use App\Services\Ml\MlTexts;
use App\Services\Ml\PhotoContentSearch;
use App\Services\PhotoPlaces;
use App\Support\PhotoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Places, map points and automatic albums of the gallery
 * (docs/photo-metadata.md, docs/mobile-api.md). Covers are
 * {id, kind, thumbnail_url} like album covers. Names follow the request
 * locale (Accept-Language: it or en).
 */
class PhotoIntelController extends ApiController
{
    public const PAGE_DEFAULT = 120;

    public const PAGE_MAX = 500;

    /** GET /api/v1/photos/places */
    public function places(Request $request, PhotoPlaces $places): JsonResponse
    {
        PhotoFields::useRequestLocale($request);

        return response()->json([
            'countries' => $places->places($this->userId($request), null, self::cover(...)),
        ]);
    }

    /** GET /api/v1/photos/map: [[id, lat, lng, thumbnail version|null, video 0/1], ...] */
    public function map(Request $request, PhotoPlaces $places): JsonResponse
    {
        return response()->json(['points' => $places->points($this->userId($request))]);
    }

    /** GET /api/v1/photos/auto-albums */
    public function autoAlbums(Request $request, AutoAlbums $albums): JsonResponse
    {
        PhotoFields::useRequestLocale($request);
        $userId = $this->userId($request);
        $home = $albums->cached($userId)['home'];

        return response()->json([
            'albums' => $albums->list($userId, null, self::cover(...)),
            'home' => $home === null ? null : [
                'place_id' => $home['place_id'],
                'city' => str_starts_with(app()->getLocale(), 'it') ? ($home['city_it'] ?? $home['city']) : $home['city'],
                'country_code' => $home['country'],
                'automatic' => $home['automatic'],
            ],
        ]);
    }

    /** GET /api/v1/photos/auto-albums/{key}/items?limit=&cursor= */
    public function autoAlbumItems(Request $request, AutoAlbums $albums, string $key): JsonResponse
    {
        PhotoFields::useRequestLocale($request);
        $userId = $this->userId($request);
        $album = $albums->find($userId, $key, null, self::cover(...));
        $query = $albums->query($userId, $key);

        if ($album === null || $query === null) {
            throw ApiProblem::notFound('This album does not exist.');
        }

        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $params = ['auto' => $key];
        $position = ApiCursor::decode(ApiCursor::from($request), $params);

        if ($position !== null) {
            $k = $position['k'] ?? null;

            if (! is_array($k) || count($k) !== 2 || ! is_string($k[0] ?? null) || ! is_string($k[1] ?? null)
                || preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $k[0]) !== 1 || ! Str::isUuid($k[1])) {
                throw ApiProblem::invalidCursor();
            }

            [$date, $id] = [$k[0], strtolower($k[1])];
            $query->where(fn ($after) => $after->where('files.taken_at', '<', $date)
                ->orWhere(fn ($same) => $same->where('files.taken_at', $date)->where('files.id', '<', $id)));
        }

        $rows = FileItem::select($query, 'files')
            ->orderByDesc('files.taken_at')
            ->orderByDesc('files.id')
            ->limit($limit + 1)
            ->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $last = $rows->last();

        return response()->json([
            'album' => $album,
            'items' => FileItem::photos($rows),
            'next_cursor' => $more && $last !== null
                ? ApiCursor::encode(['k' => [(string) $last->getRawOriginal('taken_at'), (string) $last->id]], $params)
                : null,
        ]);
    }

    /**
     * GET /api/v1/files/{file}/text: the text the ML task "ocr" read in a
     * picture (capability picture_text). text is null when nothing was
     * read, the picture was not analysed yet, the item is not a picture,
     * or the owner switched the task off. 404 for an item that is not the
     * user's.
     */
    public function text(Request $request, string $file, MlTexts $texts): JsonResponse
    {
        $item = $this->ownedItem($request, $file);
        $text = $item->isImage() ? $texts->of($item) : null;

        return response()->json([
            'id' => $item->id,
            'text' => $text,
            'lines' => $text === null ? [] : explode("\n", $text),
        ]);
    }

    /**
     * GET /api/v1/photos/search?q=: photos that show the words (ML task
     * "clip", capability photo_content_search), best match first. state is
     * ok, off (no service, task switched off, nothing analysed yet) or
     * unavailable (the service does not answer); items are empty unless
     * ok. Offset cursor.
     */
    public function search(Request $request, PhotoContentSearch $search): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:'.PhotoContentSearch::MAX_TEXT]]);
        PhotoFields::useRequestLocale($request);
        $userId = $this->userId($request);
        $q = trim((string) $data['q']);
        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $params = ['photo_search' => mb_strtolower($q)];
        $offset = ApiCursor::offset(ApiCursor::from($request), $params);

        $result = $search->search($userId, $q);
        $ids = array_slice($result['ids'], $offset, $limit);
        $rows = $ids === [] ? collect() : FileItem::select(File::query()->where('files.user_id', $userId)
            ->where('files.is_trashed', false)
            ->whereIn('files.id', $ids), 'files')
            ->get()
            ->keyBy(fn (File $file): string => strtolower((string) $file->id));
        $ordered = collect($ids)->map(fn (string $id) => $rows->get(strtolower($id)))->filter()->values();
        $more = $offset + $limit < count($result['ids']);

        return response()->json([
            'state' => $result['state'],
            'total' => count($result['ids']),
            'items' => FileItem::photos($ordered),
            'next_cursor' => $more ? ApiCursor::encode(['o' => $offset + $limit], $params) : null,
        ]);
    }

    /** @return array{id: string, kind: string, thumbnail_url: ?string} */
    private static function cover(File $file): array
    {
        return [
            'id' => (string) $file->id,
            'kind' => str_starts_with(strtolower((string) $file->mime_type), 'video/') ? 'video' : 'image',
            'thumbnail_url' => FileItem::thumbnailUrl($file),
        ];
    }
}
