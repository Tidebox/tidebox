<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\MlPerson;
use App\Services\Ml\MlFaces;
use App\Support\PhotoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * People (ML task "faces", capability people, docs/mobile-api.md): the
 * faces found in the photos grouped by person, and the owner's
 * corrections. The same service as the web page (App\Services\Ml\MlFaces);
 * none of this touches a file.
 *
 * With the task switched off in Settings > Intelligence, GET people
 * answers state "off" and the other endpoints 409 people_off (the data
 * stays, so switching it on again needs no new analysis).
 */
class PeopleController extends ApiController
{
    public const PAGE_DEFAULT = 120;

    public const PAGE_MAX = 500;

    public function __construct(private MlFaces $faces) {}

    /** GET /api/v1/people: every person, named first, hidden ones included. */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->userId($request);

        if (! $this->faces->shown($userId)) {
            return response()->json(['state' => 'off', 'people' => []]);
        }

        return response()->json([
            'state' => 'ok',
            'people' => array_map(fn (array $p): array => self::person($p), $this->faces->people($userId)),
        ]);
    }

    /** GET /api/v1/people/{person} */
    public function show(Request $request, string $person): JsonResponse
    {
        return response()->json(['person' => $this->current($request, $this->owned($request, $person))]);
    }

    /** GET /api/v1/people/{person}/photos?limit=&cursor=: newest capture first. */
    public function photos(Request $request, string $person): JsonResponse
    {
        PhotoFields::useRequestLocale($request);
        $target = $this->owned($request, $person);
        $info = $this->current($request, $target);
        $query = $this->faces->photos($this->userId($request), (int) $target->id);

        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $params = ['person' => (int) $target->id];
        $position = ApiCursor::decode(ApiCursor::from($request), $params);

        if ($position !== null) {
            $k = $position['k'] ?? null;

            if (! is_array($k) || count($k) !== 2 || ! is_string($k[0] ?? null) || ! is_string($k[1] ?? null)
                || ! Str::isUuid($k[1])
                || ($k[0] !== '' && preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $k[0]) !== 1)) {
                throw ApiProblem::invalidCursor();
            }

            [$date, $id] = [$k[0], strtolower($k[1])];

            // Photos without a capture date come last (descending order puts
            // null last on PostgreSQL only, so they are handled apart).
            $query->where(fn ($after) => $date === ''
                ? $after->whereNull('files.taken_at')->where('files.id', '<', $id)
                : $after->where('files.taken_at', '<', $date)
                    ->orWhere(fn ($same) => $same->where('files.taken_at', $date)->where('files.id', '<', $id))
                    ->orWhereNull('files.taken_at'));
        }

        $rows = FileItem::select($query, 'files')
            ->orderByRaw('files.taken_at is null')
            ->orderByDesc('files.taken_at')
            ->orderByDesc('files.id')
            ->limit($limit + 1)
            ->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $last = $rows->last();

        return response()->json([
            'person' => $info,
            'items' => FileItem::photos($rows),
            'next_cursor' => $more && $last !== null
                ? ApiCursor::encode(['k' => [(string) $last->getRawOriginal('taken_at'), (string) $last->id]], $params)
                : null,
        ]);
    }

    /** GET /api/v1/people/{person}/faces: the person's faces, best first (at most MlFaces::FACES_LIMIT). */
    public function faces(Request $request, string $person): JsonResponse
    {
        $target = $this->owned($request, $person);

        return response()->json([
            'faces' => array_map(fn (array $face): array => [
                'id' => $face['id'],
                'file_id' => $face['file_id'],
                'picture_url' => self::pictureUrl($face['id']),
            ], $this->faces->faces($this->userId($request), (int) $target->id)),
        ]);
    }

    /** PATCH /api/v1/people/{person} {name?, hidden?, cover_face_id?} */
    public function update(Request $request, string $person): JsonResponse
    {
        $target = $this->owned($request, $person);
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hidden' => ['sometimes', 'boolean'],
            'cover_face_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        if ($data === []) {
            throw new ApiProblem(422, 'nothing', 'Send name, hidden or cover_face_id.');
        }

        $name = array_key_exists('name', $data) ? MlFaces::validName($data['name']) : null;

        if ($name === false) {
            throw ValidationException::withMessages(['name' => 'The name may have at most '.MlFaces::NAME_MAX.' characters.']);
        }

        if (array_key_exists('cover_face_id', $data) && ! $this->faces->setCover($target, (int) $data['cover_face_id'])) {
            throw new ApiProblem(422, 'invalid_cover', 'That face is not one of this person\'s faces.');
        }

        if (array_key_exists('name', $data)) {
            $this->faces->rename($target, $name);
        }

        if (array_key_exists('hidden', $data)) {
            $this->faces->hide($target, (bool) $data['hidden']);
        }

        return response()->json(['person' => $this->current($request, $target->refresh())]);
    }

    /** POST /api/v1/people/hide {people: [id], hidden: bool} */
    public function hide(Request $request): JsonResponse
    {
        $this->ensureShown($request);
        $data = $request->validate([
            'people' => ['required', 'array', 'min:1', 'max:500'],
            'people.*' => ['integer', 'min:1'],
            'hidden' => ['required', 'boolean'],
        ]);

        return response()->json([
            'updated' => $this->faces->hideMany($this->userId($request), array_map('intval', $data['people']), (bool) $data['hidden']),
        ]);
    }

    /**
     * POST /api/v1/people/merge {into: id, people: [id]}: the faces of the
     * people join "into", which keeps its name (or takes the first one
     * among the others when it has none).
     */
    public function merge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'into' => ['required', 'integer', 'min:1'],
            'people' => ['required', 'array', 'min:1', 'max:500'],
            'people.*' => ['integer', 'min:1'],
        ]);
        $into = $this->owned($request, (string) $data['into']);
        $result = $this->faces->merge($this->userId($request), (int) $into->id, array_map('intval', $data['people']));

        return response()->json(['person' => $this->current($request, $result)]);
    }

    /**
     * POST /api/v1/people/{person}/faces/move {faces: [id], to: id|null}:
     * moves faces of this person to another one, or to a new person when
     * "to" is null ("not this person"). Grouping never moves them again.
     */
    public function moveFaces(Request $request, string $person): JsonResponse
    {
        $source = $this->owned($request, $person);
        $data = $request->validate([
            'faces' => ['required', 'array', 'min:1', 'max:'.MlFaces::FACES_LIMIT],
            'faces.*' => ['integer', 'min:1'],
            'to' => ['present', 'nullable', 'integer', 'min:1', Rule::notIn([(int) $source->id])],
        ]);

        if ($data['to'] !== null) {
            $this->owned($request, (string) $data['to']);
        }

        $userId = $this->userId($request);
        $moved = $this->faces->move($userId, array_map('intval', $data['faces']), $data['to'] === null ? null : (int) $data['to']);
        $left = $this->faces->person($userId, (int) $source->id);

        return response()->json([
            'person' => $moved === null ? null : $this->current($request, $moved),
            // null: the person has no face left (it is gone, unless it had a name).
            'source' => $left === null ? null : self::person($left),
        ]);
    }

    /** GET /api/v1/faces/{face}/picture: the small WebP picture of a face. */
    public function picture(Request $request, string $face): Response
    {
        $bytes = ctype_digit($face) ? $this->faces->crop($this->userId($request), (int) $face) : null;

        if ($bytes === null) {
            throw ApiProblem::notFound('No such face.');
        }

        $etag = '"'.substr(hash('sha256', $bytes), 0, 32).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=604800, immutable'];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response($bytes, 200, $headers + [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function pictureUrl(?int $faceId): ?string
    {
        return $faceId === null ? null : '/api/v1/faces/'.$faceId.'/picture';
    }

    /**
     * A person as the API shows it.
     *
     * @param  array<string, mixed>  $p  from MlFaces::people() or person()
     * @return array<string, mixed>
     */
    private static function person(array $p): array
    {
        $out = [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'hidden' => (bool) $p['hidden'],
            'photos' => (int) $p['photos'],
            'faces' => (int) $p['faces'],
            'cover_face_id' => $p['cover_face_id'],
            'cover_url' => self::pictureUrl($p['cover_face_id']),
        ];

        if (array_key_exists('from', $p)) {
            $out['from'] = $p['from'];
            $out['to'] = $p['to'];
        }

        return $out;
    }

    /**
     * The person with counts and dates; a person left without a live face
     * (its photos are in the trash) is shown with zero counts.
     *
     * @return array<string, mixed>
     */
    private function current(Request $request, MlPerson $person): array
    {
        return self::person($this->faces->person($this->userId($request), (int) $person->id) ?? [
            'id' => (int) $person->id,
            'name' => $person->name,
            'hidden' => (bool) $person->hidden,
            'photos' => 0,
            'faces' => 0,
            'cover_face_id' => null,
            'from' => null,
            'to' => null,
        ]);
    }

    /**
     * A person of the user, with the task switched on.
     *
     * @throws ApiProblem 409 people_off, 404 not_found
     */
    private function owned(Request $request, string $id): MlPerson
    {
        $this->ensureShown($request);

        $person = ctype_digit($id) && strlen($id) <= 18
            ? MlPerson::query()->where('user_id', $this->userId($request))->find((int) $id)
            : null;

        return $person ?? throw ApiProblem::notFound('No such person.');
    }

    private function ensureShown(Request $request): void
    {
        if (! $this->faces->shown($this->userId($request))) {
            throw new ApiProblem(409, 'people_off', 'People is switched off in Settings > Intelligence.');
        }
    }
}
