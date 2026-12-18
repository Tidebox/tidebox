<?php

namespace App\Http\Controllers\Photos;

use App\Http\Controllers\AlbumsController;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Services\Albums;
use App\Services\AutoAlbums;
use App\Services\PhotoPlaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;

/**
 * Automatic albums (App\Services\AutoAlbums): the list (the Automatic
 * albums tab), one album in the album page, "Save as album" and the home
 * place trips are measured from.
 */
class AutoAlbumsController extends Controller
{
    public const PER_PAGE = 120;

    public const CURSOR = 'cursor';

    public function __construct(private AutoAlbums $albums) {}

    /** GET /photos/auto */
    public function index(PhotoPlaces $places): Response
    {
        $userId = (int) Auth::id();

        return Inertia::render('photos/AutoAlbums', [
            'albums' => fn () => $this->albums->list($userId),
            'home' => fn () => $this->homeData($userId),
            // The cities the home can be set to, when the picker opens.
            'homeOptions' => Inertia::optional(fn () => $this->homeOptions($userId, $places)),
        ]);
    }

    /**
     * The owner's cities, most photos first, for the home picker.
     *
     * @return list<array{place_id: int, name: string, country: string, count: int}>
     */
    private function homeOptions(int $userId, PhotoPlaces $places): array
    {
        $options = [];

        foreach ($places->places($userId) as $country) {
            foreach ($country['cities'] as $city) {
                $options[] = [
                    'place_id' => $city['id'],
                    'name' => $city['name'],
                    'country' => $country['name'],
                    'count' => $city['count'],
                ];
            }
        }

        usort($options, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_slice($options, 0, 200);
    }

    /** GET /photos/auto/{key}: the album page, read-only, with "Save as album". */
    public function show(string $key): Response
    {
        $userId = (int) Auth::id();
        $album = $this->albums->find($userId, $key);

        abort_if($album === null, 404);

        // Every request (partial reloads after a trash included) counts
        // again: find() above runs each time.
        return Inertia::render('photos/Album', [
            'album' => fn () => [
                'id' => $key,
                'name' => $album['title'],
                'count' => $album['count'],
                'cover_file_id' => null,
                'cover' => $album['cover'],
                'created_at' => null,
                'updated_at' => null,
            ],
            'auto' => [
                'key' => $key,
                'type' => $album['type'],
                'from' => $album['from'],
                'to' => $album['to'],
                'save_max' => AutoAlbums::SAVE_MAX,
            ],
            'photos' => Inertia::scroll(
                fn () => $this->page($this->albums->query($userId, $key)),
                'data',
                fn (array $page) => new ScrollMetadata(self::CURSOR, null, $page['next_cursor'], $page['current_cursor']),
            )->matchOn('data.id'),
        ]);
    }

    /**
     * POST /photos/auto/{key}/save {name?}: a manual album with the photos
     * of this one (at most AutoAlbums::SAVE_MAX, newest first).
     */
    public function save(Request $request, string $key, Albums $manual): JsonResponse
    {
        $userId = (int) Auth::id();
        $album = $this->albums->find($userId, $key);
        $query = $this->albums->query($userId, $key);

        if ($album === null || $query === null) {
            return response()->json(['code' => 'not_found', 'message' => 'This album does not exist.'], 404);
        }

        $name = $manual->validName($request->filled('name') ? $request->input('name') : $album['title']);

        if ($name === null) {
            return response()->json(['code' => 'invalid_name', 'message' => 'An album needs a name of 1 to 120 characters.'], 422);
        }

        $ids = $query->orderByDesc('files.taken_at')->orderByDesc('files.id')
            ->limit(AutoAlbums::SAVE_MAX)
            ->pluck('files.id')
            ->map(fn ($id) => strtolower((string) $id))
            ->all();

        $result = DB::transaction(fn () => $manual->create($userId, $name, $ids));

        return response()->json([
            'album' => ['id' => $result['album']->id, 'name' => $result['album']->name],
            'added' => $result['added'],
            'url' => route('albums.show', $result['album']->id, false),
        ], 201);
    }

    /** PATCH /photos/auto/home {place_id: int|null}: where trips are measured from (null: automatic). */
    public function home(Request $request): JsonResponse
    {
        $userId = (int) Auth::id();
        $placeId = $request->input('place_id');

        if ($placeId !== null && (! is_int($placeId) || $placeId <= 0)) {
            return response()->json(['code' => 'invalid_place', 'message' => 'Send a place id or null.'], 422);
        }

        // Only a place among the owner's photos (its position is theirs).
        if ($placeId !== null && ! $this->ownsPlace($userId, $placeId)) {
            return response()->json(['code' => 'invalid_place', 'message' => 'None of your photos was taken there.'], 422);
        }

        $this->albums->setHome($userId, $placeId);
        $this->albums->rebuild($userId);

        return response()->json(['home' => $this->homeData($userId)]);
    }

    /** @return array<string, mixed>|null */
    private function homeData(int $userId): ?array
    {
        $home = $this->albums->cached($userId)['home'];

        if ($home === null) {
            return null;
        }

        $italian = str_starts_with(app()->getLocale(), 'it');

        return [
            'place_id' => $home['place_id'],
            'city' => $italian ? ($home['city_it'] ?? $home['city']) : $home['city'],
            'country_code' => $home['country'],
            'automatic' => $home['automatic'],
        ];
    }

    private function ownsPlace(int $userId, int $placeId): bool
    {
        return File::query()
            ->where('files.user_id', $userId)
            ->join('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->where('media_metadata.place_id', $placeId)
            ->exists();
    }

    /**
     * One page, newest first, as gallery tiles.
     *
     * @param  Builder<File>|null  $query
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string, current_cursor: int|string}
     */
    private function page(?Builder $query): array
    {
        if ($query === null) {
            return ['data' => [], 'next_cursor' => null, 'current_cursor' => 1];
        }

        /** @var CursorPaginator<int, File> $paginator */
        $paginator = $query
            ->orderByDesc('files.taken_at')
            ->orderByDesc('files.id')
            ->cursorPaginate(self::PER_PAGE, [
                'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                'files.taken_at', 'files.is_starred',
            ], self::CURSOR);

        $paginator->getCollection()->load('mediaMeta');

        return [
            'data' => array_values(array_map(fn (File $file) => AlbumsController::item($file), $paginator->items())),
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'current_cursor' => $paginator->onFirstPage()
                ? 1
                : (CursorPaginator::resolveCurrentCursor(self::CURSOR)?->encode() ?? 1),
        ];
    }
}
