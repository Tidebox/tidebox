<?php

namespace App\Http\Controllers\Photos;

use App\Http\Controllers\AlbumsController;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\MlPerson;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlFaces;
use App\Services\Ml\MlTasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * People (ML task "faces", App\Services\Ml\MlFaces): the People tab of the
 * Photos page, one person with its photos and faces, and the owner's
 * corrections (name, hide, cover, merge, move faces to another person).
 *
 * None of this touches a file. With the task switched off in Settings >
 * Intelligence the pages say how to switch it on, and the changes are
 * refused (the data stays, as for text in pictures).
 */
class PeopleController extends Controller
{
    public const PER_PAGE = 120;

    public const CURSOR = 'cursor';

    public function __construct(private MlFaces $faces) {}

    /** GET /photos/people */
    public function index(MlClient $client): Response
    {
        $userId = (int) Auth::id();
        $shown = $this->faces->shown($userId);

        return Inertia::render('photos/People', [
            'enabled' => $shown,
            // Why the page is empty: the service is off, or still working.
            'service' => $client->configured(),
            'allowed' => in_array(MlTasks::FACES, MlTasks::allowed(), true),
            'people' => fn () => $shown ? $this->withCovers($this->faces->people($userId)) : [],
        ]);
    }

    /** GET /photos/people/{person} */
    public function show(int $person): Response
    {
        $userId = (int) Auth::id();
        abort_unless($this->faces->shown($userId), 404);
        $info = $this->faces->person($userId, $person);
        abort_if($info === null, 404);

        return Inertia::render('photos/Person', [
            'person' => fn () => $this->withCover($this->faces->person($userId, $person) ?? $info),
            'photos' => Inertia::scroll(
                fn () => $this->page($this->faces->photos($userId, $person)),
                'data',
                fn (array $page) => new ScrollMetadata(self::CURSOR, null, $page['next_cursor'], $page['current_cursor']),
            )->matchOn('data.id'),
            // The Faces tab and the "Merge with" and "Move to" pickers load
            // these when they open.
            'faces' => Inertia::optional(fn () => array_map(
                fn (array $face): array => [...$face, 'url' => self::faceUrl($face['id'])],
                $this->faces->faces($userId, $person),
            )),
            'others' => Inertia::optional(fn () => array_values(array_filter(
                $this->withCovers($this->faces->people($userId)),
                fn (array $p): bool => $p['id'] !== $person,
            ))),
        ]);
    }

    /** PATCH /photos/people/{person} {name?, hidden?, cover_face_id?} */
    public function update(Request $request, int $person): RedirectResponse
    {
        $target = $this->owned($person);
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hidden' => ['sometimes', 'boolean'],
            'cover_face_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (array_key_exists('name', $data)) {
            $name = MlFaces::validName($data['name']);

            if ($name === false) {
                throw ValidationException::withMessages(['name' => __('people.nameTooLong', ['max' => MlFaces::NAME_MAX])]);
            }

            $this->faces->rename($target, $name);
        }

        if (array_key_exists('hidden', $data)) {
            $this->faces->hide($target, (bool) $data['hidden']);
        }

        if (array_key_exists('cover_face_id', $data) && ! $this->faces->setCover($target, (int) $data['cover_face_id'])) {
            throw ValidationException::withMessages(['cover_face_id' => __('people.notTheirFace')]);
        }

        return back();
    }

    /**
     * POST /photos/people/hide {people: [id], hidden: bool}: hides or shows
     * several people at once (People page selection).
     */
    public function hideMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'people' => ['required', 'array', 'min:1', 'max:500'],
            'people.*' => ['integer', 'min:1'],
            'hidden' => ['required', 'boolean'],
        ]);
        $this->ensureShown();

        MlPerson::query()->where('user_id', (int) Auth::id())
            ->whereIn('id', $data['people'])
            ->update(['hidden' => (bool) $data['hidden']]);

        return back();
    }

    /**
     * POST /photos/people/merge {into: id, people: [id], open?: bool}: the
     * faces of the people join "into". With open, goes to that person's
     * page (the page the request came from may be one of those merged).
     */
    public function merge(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'into' => ['required', 'integer', 'min:1'],
            'people' => ['required', 'array', 'min:1', 'max:500'],
            'people.*' => ['integer', 'min:1'],
            'open' => ['sometimes', 'boolean'],
        ]);
        $into = $this->owned((int) $data['into']);
        $result = $this->faces->merge((int) Auth::id(), (int) $into->id, array_map('intval', $data['people']));

        Inertia::flash('peopleMerged', ['id' => $result->id, 'name' => $result->name]);

        return ($data['open'] ?? false)
            ? redirect()->route('photos.people.show', $result->id)
            : back();
    }

    /**
     * POST /photos/people/{person}/faces {faces: [id], to: id|null}: moves
     * faces of this person to another one, or to a new person when "to"
     * is null ("not this person").
     */
    public function moveFaces(Request $request, int $person): RedirectResponse
    {
        $this->owned($person);
        $data = $request->validate([
            'faces' => ['required', 'array', 'min:1', 'max:'.MlFaces::FACES_LIMIT],
            'faces.*' => ['integer', 'min:1'],
            'to' => ['present', 'nullable', 'integer', 'min:1', Rule::notIn([$person])],
        ]);

        if ($data['to'] !== null) {
            $this->owned((int) $data['to']);
        }

        $moved = $this->faces->move((int) Auth::id(), array_map('intval', $data['faces']), $data['to'] === null ? null : (int) $data['to']);

        Inertia::flash('facesMoved', [
            'count' => count($data['faces']),
            'to' => $moved?->id,
            'name' => $moved?->name,
        ]);

        // The person may have no face left.
        return $this->faces->person((int) Auth::id(), $person) === null
            ? redirect()->route('photos.people')
            : back();
    }

    /** GET /photos/people/faces/{face}: the small picture of a face. */
    public function face(Request $request, int $face): HttpResponse
    {
        $bytes = $this->faces->crop((int) Auth::id(), $face);
        abort_if($bytes === null, 404);

        $etag = '"'.substr(hash('sha256', $bytes), 0, 32).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag, 'Cache-Control' => 'private, max-age=604800']);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) strlen($bytes),
            // A face's picture never changes: a new analysis makes new faces.
            'Cache-Control' => 'private, max-age=604800, immutable',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function faceUrl(?int $faceId): ?string
    {
        return $faceId === null ? null : route('photos.people.face', $faceId, false);
    }

    /**
     * @param  list<array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function withCovers(array $people): array
    {
        return array_map(fn (array $p): array => $this->withCover($p), $people);
    }

    /**
     * @param  array<string, mixed>  $person
     * @return array<string, mixed>
     */
    private function withCover(array $person): array
    {
        return [...$person, 'cover_url' => self::faceUrl($person['cover_face_id'] ?? null)];
    }

    /** A person of the signed-in owner, with the task switched on. */
    private function owned(int $person): MlPerson
    {
        $this->ensureShown();

        return MlPerson::query()->where('user_id', (int) Auth::id())->findOrFail($person);
    }

    private function ensureShown(): void
    {
        abort_unless($this->faces->shown((int) Auth::id()), 404);
    }

    /**
     * One page, newest first, as gallery tiles.
     *
     * @param  Builder<File>  $query
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string, current_cursor: int|string}
     */
    private function page(Builder $query): array
    {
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
