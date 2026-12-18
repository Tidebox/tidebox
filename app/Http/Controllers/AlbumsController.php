<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\File;
use App\Services\Albums;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;
use Throwable;

/**
 * Photo albums: named sets of the owner's photos and videos, taken from any
 * folder. An album only references its files; adding, removing or deleting
 * never moves, changes or deletes a file.
 *
 * The two pages (the album list and one album) are Inertia pages; every
 * change answers JSON. Errors carry a stable machine code next to an
 * English message:
 *
 *   422 invalid_name   the name is empty, too long or has control characters
 *   422 invalid_ids    ids is not a list (or holds more than MAX_IDS entries)
 *   422 invalid_cover  the cover is not a photo or video shown in the album
 *   422 nothing        an update without name or cover
 *   404 not_found      the album was deleted meanwhile
 *
 * Ids that are malformed, someone else's, in the trash, folders or not a
 * photo or video are ignored (and counted), never an error: a selection
 * may mix them freely.
 */
class AlbumsController extends Controller
{
    /** Items per page of the album grid. */
    public const PER_PAGE = 120;

    /** Name of the cursor query parameter. */
    public const CURSOR = 'cursor';

    /** Most ids one add or remove request may carry; the client splits larger selections. */
    public const MAX_IDS = Albums::MAX_IDS;

    public function __construct(private Albums $albums) {}

    /** GET /photos/albums: the album list (the Albums tab of the Photos page). */
    public function index(): Response
    {
        return Inertia::render('photos/Albums', [
            'albums' => fn () => $this->summaries($this->userId()),
        ]);
    }

    /** GET /photos/albums/list: the same list as JSON, for the "Add to album" dialog. */
    public function list(): JsonResponse
    {
        return response()->json([
            'albums' => $this->summaries($this->userId()),
        ]);
    }

    /**
     * POST /photos/albums {name, ids?}: a new album, with the given photos
     * and videos in it when ids are sent.
     */
    public function store(Request $request): JsonResponse
    {
        $name = $this->albums->validName($request->input('name'));

        if ($name === null) {
            return $this->invalidName();
        }

        $ids = $this->albums->requestedIds($request->input('ids'), false);

        if ($ids === null) {
            return $this->invalidIds();
        }

        ['album' => $album] = $result = $this->albums->create($this->userId(), $name, $ids);
        unset($result['album']);

        return response()->json([
            'album' => $this->summary($album),
            ...$result,
        ], 201);
    }

    /**
     * GET /photos/albums/{album}: one album, its items newest capture first,
     * a page at a time like the gallery.
     */
    public function show(Request $request, Album $album): Response
    {
        $this->authorize('view', $album);

        return Inertia::render('photos/Album', [
            'album' => fn () => $this->summary($album->refresh()),
            'photos' => Inertia::scroll(
                fn () => $this->page($album, $request->query(self::CURSOR)),
                'data',
                fn (array $page) => new ScrollMetadata(
                    self::CURSOR,
                    null,
                    $page['next_cursor'],
                    $page['current_cursor'],
                ),
            )->matchOn('data.id'),
        ]);
    }

    /**
     * PATCH /photos/albums/{album} {name?, cover_file_id?}: rename, choose
     * the cover, or go back to the automatic cover (cover_file_id null).
     */
    public function update(Request $request, Album $album): JsonResponse
    {
        $this->authorize('update', $album);

        $error = $this->albums->update(
            $album,
            $request->exists('name'),
            $request->input('name'),
            $request->exists('cover_file_id'),
            $request->input('cover_file_id'),
        );

        return match ($error) {
            'nothing' => $this->error(422, 'nothing', 'Send a new name or a cover.'),
            'invalid_name' => $this->invalidName(),
            'invalid_cover' => $this->error(422, 'invalid_cover', 'The cover must be a photo or video of this album.'),
            default => response()->json(['album' => $this->summary($album)]),
        };
    }

    /**
     * DELETE /photos/albums/{album}: the album goes, its photos and videos
     * stay where they are. Only rows of albums and album_file are deleted.
     */
    public function destroy(Album $album): JsonResponse
    {
        $this->authorize('delete', $album);

        $this->albums->delete($album);

        return response()->json(['deleted' => 1]);
    }

    /** POST /photos/albums/{album}/items {ids}: add photos and videos. */
    public function addItems(Request $request, Album $album): JsonResponse
    {
        $this->authorize('update', $album);

        $ids = $this->albums->requestedIds($request->input('ids'), true);

        if ($ids === null) {
            return $this->invalidIds();
        }

        try {
            $result = $this->albums->attach($album, $ids);
        } catch (ModelNotFoundException) {
            return $this->error(404, 'not_found', 'This album no longer exists.');
        }

        return response()->json([
            'album' => $this->summary($album->refresh()),
            ...$result,
        ]);
    }

    /**
     * DELETE /photos/albums/{album}/items {ids}: take items out of the
     * album. The files themselves are not touched.
     */
    public function removeItems(Request $request, Album $album): JsonResponse
    {
        $this->authorize('update', $album);

        $ids = $this->albums->requestedIds($request->input('ids'), true);

        if ($ids === null) {
            return $this->invalidIds();
        }

        $removed = $this->albums->detach($album, $ids);

        return response()->json([
            'album' => $this->summary($album->refresh()),
            'removed' => $removed,
        ]);
    }

    // ── Presentation ────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private function summaries(int $userId): array
    {
        return array_map(
            fn (array $pair) => $this->summaryData(...$pair),
            $this->albums->summaries($userId),
        );
    }

    /** @return array<string, mixed> */
    private function summary(Album $album): array
    {
        return $this->summaryData(...$this->albums->summary($album));
    }

    /** @return array<string, mixed> */
    private function summaryData(Album $album, ?File $cover): array
    {
        return [
            'id' => $album->id,
            'name' => $album->name,
            'count' => (int) ($album->items_count ?? 0),
            // The cover the owner chose, null for the automatic one.
            'cover_file_id' => $album->cover_file_id,
            'cover' => $cover === null ? null : [
                'id' => $cover->id,
                'kind' => Albums::kind($cover),
                'thumb_url' => $cover->thumbUrl(),
            ],
            'created_at' => $album->created_at?->toISOString(),
            'updated_at' => $album->updated_at?->toISOString(),
        ];
    }

    /**
     * One page of an album, newest first, and the cursor of the next one.
     * The cursor is the sort key and id of the last row (keyset), so items
     * removed or added meanwhile never make a page skip or repeat a row.
     *
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string, current_cursor: int|string}
     */
    private function page(Album $album, mixed $cursor): array
    {
        $position = is_string($cursor) ? $this->decodeCursor($cursor) : null;

        $rows = $this->albums->page($album, $position, self::PER_PAGE);
        $rows->load('mediaMeta');

        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $last = $rows->last();

        return [
            'data' => $rows->map(fn (File $file) => self::item($file))->values()->all(),
            'next_cursor' => $more && $last !== null
                ? $this->encodeCursor((string) $last->getAttribute('sort_at'), (string) $last->id)
                : null,
            'current_cursor' => $position === null ? 1 : (string) $cursor,
        ];
    }

    /**
     * One tile, in the shape of the gallery (PhotosController), so the grid
     * and the lightbox are shared, with the metadata fields of
     * docs/photo-metadata.md (the mediaMeta relation is loaded by the
     * caller). taken_at is the date the album is ordered by, so month
     * headers follow the order.
     *
     * @return array<string, mixed>
     */
    public static function item(File $file): array
    {
        return [
            ...PhotoFields::of($file),
            'id' => $file->id,
            'name' => $file->name,
            'kind' => Albums::kind($file),
            'mime_type' => $file->mime_type,
            'size' => $file->formattedSize(),
            'size_raw' => $file->size,
            'url' => $file->url(),
            'preview_url' => $file->previewUrl(),
            'download_url' => $file->disk_path ? $file->downloadUrl() : null,
            'thumb_url' => $file->thumbUrl(),
            'taken_at' => self::isoDate($file->getAttribute('sort_at')) ?? $file->taken_at?->toISOString(),
            'parent_id' => $file->parent_id,
            'is_starred' => (bool) $file->is_starred,
        ];
    }

    private static function isoDate(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '' || str_starts_with($raw, '1970-01-01')) {
            return null;
        }

        try {
            return Carbon::parse($raw, 'UTC')->toISOString();
        } catch (Throwable) {
            return null;
        }
    }

    private function encodeCursor(string $date, string $id): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['d' => $date, 'i' => $id])), '+/', '-_'), '=');
    }

    /**
     * The (sort key, id) a cursor stands for; null for anything that is
     * not a cursor this controller wrote (the first page is shown then).
     *
     * @return array{0: string, 1: string}|null
     */
    private function decodeCursor(string $cursor): ?array
    {
        if ($cursor === '' || strlen($cursor) > 300) {
            return null;
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! Albums::validPosition($data['d'] ?? null, $data['i'] ?? null)) {
            return null;
        }

        return [$data['d'], strtolower($data['i'])];
    }

    private function userId(): int
    {
        return (int) Auth::id();
    }

    private function invalidName(): JsonResponse
    {
        return $this->error(422, 'invalid_name', 'An album needs a name of 1 to '.Album::NAME_MAX.' characters.');
    }

    private function invalidIds(): JsonResponse
    {
        return $this->error(422, 'invalid_ids', 'Send the ids as a list of at most '.self::MAX_IDS.' entries.');
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
