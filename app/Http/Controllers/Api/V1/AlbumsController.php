<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\Album;
use App\Models\File;
use App\Services\Albums;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Photo albums (App\Services\Albums does the work). Album:
 * {id, name, count, cover_file_id, cover: {id, kind, thumbnail_url}|null,
 * created_at, updated_at}.
 */
class AlbumsController extends ApiController
{
    public const PAGE_DEFAULT = 120;

    public const PAGE_MAX = 500;

    /** Most ids one add or remove request may carry. */
    public const MAX_IDS = 1000;

    public function __construct(private Albums $albums) {}

    /** GET /api/v1/albums: most recently changed first. */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'albums' => array_map(fn (array $pair) => $this->album(...$pair), $this->albums->summaries($this->userId($request))),
        ]);
    }

    /** POST /api/v1/albums {name, ids?} */
    public function store(Request $request): JsonResponse
    {
        $name = $this->albums->validName($request->input('name'));

        if ($name === null) {
            throw $this->invalidName();
        }

        $ids = $this->albums->requestedIds($request->input('ids'), false, self::MAX_IDS);

        if ($ids === null) {
            throw $this->invalidIds();
        }

        $result = $this->albums->create($this->userId($request), $name, $ids);

        return response()->json([
            'album' => $this->album(...$this->albums->summary($result['album'])),
            'added' => $result['added'],
            'already' => $result['already'],
            'ignored' => $result['ignored'],
        ], 201);
    }

    /** PATCH /api/v1/albums/{album} {name?, cover_file_id?} */
    public function update(Request $request, string $album): JsonResponse
    {
        $row = $this->owned($request, $album);

        $error = $this->albums->update(
            $row,
            $request->exists('name'),
            $request->input('name'),
            $request->exists('cover_file_id'),
            $request->input('cover_file_id'),
        );

        match ($error) {
            'nothing' => throw new ApiProblem(422, 'nothing', 'Send a new name or a cover.'),
            'invalid_name' => throw $this->invalidName(),
            'invalid_cover' => throw new ApiProblem(422, 'invalid_cover', 'The cover must be a photo or video of this album.'),
            default => null,
        };

        return response()->json(['album' => $this->album(...$this->albums->summary($row))]);
    }

    /** DELETE /api/v1/albums/{album}: its files stay. */
    public function destroy(Request $request, string $album): JsonResponse
    {
        $this->albums->delete($this->owned($request, $album));

        return response()->json(['deleted' => 1]);
    }

    /** GET /api/v1/albums/{album}/items: newest capture first. */
    public function items(Request $request, string $album): JsonResponse
    {
        PhotoFields::useRequestLocale($request);
        $row = $this->owned($request, $album);
        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $position = ApiCursor::decode(ApiCursor::from($request), ['album' => $row->id]);
        $after = null;

        if ($position !== null) {
            $key = $position['k'] ?? null;

            if (! is_array($key) || count($key) !== 2 || ! Albums::validPosition($key[0] ?? null, $key[1] ?? null)) {
                throw ApiProblem::invalidCursor();
            }

            $after = [(string) $key[0], strtolower((string) $key[1])];
        }

        $rows = $this->albums->page($row, $after, $limit);
        $more = $rows->count() > $limit;
        $rows = FileItem::withShareCounts($rows->take($limit)->values());
        $last = $rows->last();

        return response()->json([
            'album' => $this->album(...$this->albums->summary($row)),
            'items' => FileItem::photos($rows),
            'next_cursor' => $more && $last !== null
                ? ApiCursor::encode(['k' => [(string) $last->getAttribute('sort_at'), (string) $last->id]], ['album' => $row->id])
                : null,
        ]);
    }

    /** POST /api/v1/albums/{album}/items {ids} */
    public function addItems(Request $request, string $album): JsonResponse
    {
        $row = $this->owned($request, $album);
        $ids = $this->albums->requestedIds($request->input('ids'), true, self::MAX_IDS);

        if ($ids === null) {
            throw $this->invalidIds();
        }

        try {
            $result = $this->albums->attach($row, $ids);
        } catch (ModelNotFoundException) {
            throw ApiProblem::notFound('This album no longer exists.');
        }

        return response()->json([
            'album' => $this->album(...$this->albums->summary($row->refresh())),
            ...$result,
        ]);
    }

    /** POST /api/v1/albums/{album}/items/remove {ids} */
    public function removeItems(Request $request, string $album): JsonResponse
    {
        $row = $this->owned($request, $album);
        $ids = $this->albums->requestedIds($request->input('ids'), true, self::MAX_IDS);

        if ($ids === null) {
            throw $this->invalidIds();
        }

        $removed = $this->albums->detach($row, $ids);

        return response()->json([
            'album' => $this->album(...$this->albums->summary($row->refresh())),
            'removed' => $removed,
        ]);
    }

    private function owned(Request $request, string $id): Album
    {
        $album = Str::isUuid($id)
            ? Album::query()->whereKey(strtolower($id))->ownedBy($this->userId($request))->first()
            : null;

        return $album ?? throw ApiProblem::notFound('No such album.');
    }

    /** @return array<string, mixed> */
    private function album(Album $album, ?File $cover): array
    {
        return [
            'id' => (string) $album->id,
            'name' => $album->name,
            'count' => (int) ($album->items_count ?? 0),
            // The cover the owner chose, null for the automatic one.
            'cover_file_id' => $album->cover_file_id,
            'cover' => $cover === null ? null : [
                'id' => (string) $cover->id,
                'kind' => Albums::kind($cover),
                'thumbnail_url' => FileItem::thumbnailUrl($cover),
            ],
            'created_at' => FileItem::date($album->created_at),
            'updated_at' => FileItem::date($album->updated_at),
        ];
    }

    private function invalidName(): ApiProblem
    {
        return new ApiProblem(422, 'invalid_name', 'An album needs a name of 1 to '.Album::NAME_MAX.' characters.');
    }

    private function invalidIds(): ApiProblem
    {
        return new ApiProblem(422, 'invalid_ids', 'Send the ids as a list of 1 to '.self::MAX_IDS.' entries.');
    }
}
