<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\Device;
use App\Models\File;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Helpers of the file API controllers: the authenticated user and device,
 * the owner's items, the items other accounts shared with the user
 * (people sharing: FileAccess decides, 404 not_found without any access,
 * 403 permission_denied when reachable but not for that action), the rev
 * preconditions and offset paging.
 */
abstract class ApiController extends Controller
{
    protected function userId(Request $request): int
    {
        return (int) $request->user()->getKey();
    }

    protected function device(Request $request): Device
    {
        return AuthenticateDevice::device($request);
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * Resolved per call: the service keeps what it read for one request,
     * and a controller instance can outlive a request.
     */
    protected function access(): FileAccess
    {
        return app(FileAccess::class);
    }

    /**
     * An item of the user, in the trash or not, with the FileItem columns
     * and its link count. For the endpoints that stay the owner's alone:
     * an item another account shared with the user (people sharing) is
     * 403 permission_denied there, anything else 404.
     *
     * @throws ApiProblem 404 not_found, 403 permission_denied
     */
    protected function ownedItem(Request $request, string $id): File
    {
        if (! Str::isUuid($id)) {
            throw ApiProblem::notFound();
        }

        $file = FileItem::select(File::query())
            ->whereKey(strtolower($id))
            ->where('user_id', $this->userId($request))
            ->first();

        if ($file !== null) {
            return $file;
        }

        $other = File::query()->whereKey(strtolower($id))->first();

        if ($other !== null && $this->access()->permission($this->user($request), $other) !== null) {
            throw ApiProblem::permissionDenied('This item is shared with you; only its owner can do this.');
        }

        throw ApiProblem::notFound();
    }

    /**
     * An item of the user, or one another account shared with them
     * (people sharing) that they may $ability (FileAccess: view, edit,
     * manage). The user's own items come in the trash or not, exactly as
     * ownedItem(); a shared item is never in the trash.
     *
     * The row is not annotated (it may be written to): send it with
     * itemJson().
     *
     * @throws ApiProblem 404 not_found (no access at all), 403 permission_denied
     */
    protected function reachableItem(Request $request, string $id, string $ability = 'view'): File
    {
        if (! Str::isUuid($id)) {
            throw ApiProblem::notFound();
        }

        $file = FileItem::select(File::query())->whereKey(strtolower($id))->first();

        if ($file === null) {
            throw ApiProblem::notFound();
        }

        if ((int) $file->user_id === $this->userId($request)) {
            return $file;
        }

        $user = $this->user($request);

        if ($this->access()->permission($user, $file) === null) {
            throw ApiProblem::notFound();
        }

        if (! $this->access()->allows($user, $file, $ability)) {
            throw ApiProblem::permissionDenied();
        }

        return $file;
    }

    /**
     * A file (not a folder), see reachableItem().
     *
     * @throws ApiProblem 404 not_found, 403 permission_denied
     */
    protected function reachableFile(Request $request, string $id, string $ability = 'view'): File
    {
        $file = $this->reachableItem($request, $id, $ability);

        if ($file->isFolder()) {
            throw ApiProblem::notFound();
        }

        return $file;
    }

    /**
     * A live folder of the user or shared with them, or null for "root".
     *
     * @throws ApiProblem 404 not_found, 409 trashed, 403 permission_denied
     */
    protected function reachableFolder(Request $request, string $id, string $ability = 'view'): ?File
    {
        if ($id === 'root') {
            return null;
        }

        $folder = $this->reachableItem($request, $id, $ability);

        if (! $folder->isFolder()) {
            throw ApiProblem::notFound();
        }

        if ($folder->is_trashed) {
            throw ApiProblem::trashed('The folder is in the trash. Restore it first.');
        }

        return $folder;
    }

    /**
     * The account new items in $parentId belong to: the user, or the owner
     * of a folder shared with the user for editing (the items, the quota
     * and the trash are the owner's). Anything that is not such a folder
     * is left to the caller's usual checks (parent_invalid).
     *
     * @throws ApiProblem 403 permission_denied for a folder shared for viewing only
     */
    protected function writableOwner(Request $request, ?string $parentId): int
    {
        $user = $this->user($request);

        if ($parentId === null || ! Str::isUuid($parentId)) {
            return (int) $user->getKey();
        }

        $folder = File::query()->whereKey(strtolower($parentId))->first();

        if ($folder === null || (int) $folder->user_id === (int) $user->getKey() || ! $folder->isFolder()) {
            return (int) $user->getKey();
        }

        $permission = $this->access()->permission($user, $folder);

        if ($permission === null) {
            return (int) $user->getKey();
        }

        if (! $this->access()->allows($user, $folder, 'edit')) {
            throw ApiProblem::permissionDenied('This folder is shared with you for viewing only.');
        }

        return (int) $folder->user_id;
    }

    /**
     * Sets on every item of another account (people sharing) what the
     * FileItem of such an item carries: can, owner, permission. Items the
     * user does not reach are dropped; the user's own are left alone.
     *
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection
     */
    protected function annotateShared(Request $request, Collection $files): Collection
    {
        $user = $this->user($request);
        $access = $this->access();
        $files = $access->annotate($user, $files);

        foreach ($files as $file) {
            if ((int) $file->user_id !== (int) $user->getKey()) {
                $resolved = $access->resolve($user, $file);
                $file->setAttribute('permission', $resolved['permission']);
                // The item shared itself: its parent is the owner's, not the user's.
                $file->setAttribute('share_root', $resolved['root'] === strtolower((string) $file->id));
            }
        }

        return $files;
    }

    /**
     * The FileItem of one item, annotated when it is another account's.
     * Never pass a row that is written to afterwards: the annotations are
     * attributes of the model.
     *
     * @return array<string, mixed>
     *
     * @throws ApiProblem 404 not_found for another account's item the user does not reach
     */
    protected function itemJson(Request $request, File $file): array
    {
        if ((int) $file->user_id === $this->userId($request)) {
            return FileItem::from($file);
        }

        // Not reachable (any more): never serialise somebody else's row as is.
        $annotated = $this->annotateShared($request, new Collection([$file]))->first();

        if ($annotated === null) {
            throw ApiProblem::notFound();
        }

        return FileItem::from($annotated);
    }

    /**
     * A file (not a folder) of the user.
     *
     * @throws ApiProblem 404 not_found
     */
    protected function ownedFile(Request $request, string $id): File
    {
        $file = $this->ownedItem($request, $id);

        if ($file->isFolder()) {
            throw ApiProblem::notFound();
        }

        return $file;
    }

    /**
     * A live folder of the user, or null for "root".
     *
     * @throws ApiProblem 404 not_found (no such folder, or a file), 409 trashed
     */
    protected function ownedFolder(Request $request, string $id): ?File
    {
        if ($id === 'root') {
            return null;
        }

        $folder = $this->ownedItem($request, $id);

        if (! $folder->isFolder()) {
            throw ApiProblem::notFound();
        }

        if ($folder->is_trashed) {
            throw ApiProblem::trashed('The folder is in the trash. Restore it first.');
        }

        return $folder;
    }

    /** The item as the database has it now (rev is set by a trigger). */
    protected function reload(File $file): File
    {
        return FileItem::select(File::query())->whereKey($file->getKey())->first() ?? $file;
    }

    /**
     * The If-Match precondition of a single-item write: "r<rev>" (the
     * ETag of GET /api/v1/files/{id}). Absent: the write is unconditional.
     *
     * @throws ApiProblem 412 precondition_failed with the current item
     */
    protected function checkIfMatch(Request $request, File $file): void
    {
        $header = $request->header('If-Match');

        if ($header === null || trim($header) === '' || trim($header) === '*') {
            return;
        }

        $current = '"r'.(int) $file->rev.'"';

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $current) {
                return;
            }
        }

        throw ApiProblem::preconditionFailed(['item' => $this->itemJson($request, $file)]);
    }

    /**
     * Compare an expected_revs map ({id: rev}) with the rows as they are
     * now; the ids whose rev differs (or that are gone) are returned.
     *
     * @param  array<string, mixed>  $expected
     * @param  Collection<int, File>|null  $rows  the rows to compare with; read when null
     * @return list<string> ids that do not match
     */
    protected function staleRevs(int $userId, array $expected, ?Collection $rows = null): array
    {
        if ($expected === []) {
            return [];
        }

        $wanted = [];

        foreach ($expected as $id => $rev) {
            $wanted[strtolower((string) $id)] = (int) $rev;
        }

        $rows ??= File::query()
            ->where('user_id', $userId)
            ->whereIn('id', array_keys(array_filter($wanted, fn ($rev, $id) => Str::isUuid($id), ARRAY_FILTER_USE_BOTH)))
            ->get(['id', 'rev']);

        $current = $rows->mapWithKeys(fn (File $file) => [strtolower((string) $file->id) => (int) $file->rev]);

        $stale = [];

        foreach ($wanted as $id => $rev) {
            if (! $current->has($id) || $current->get($id) !== $rev) {
                $stale[] = $id;
            }
        }

        return $stale;
    }

    /**
     * 412 with the current FileItems of the stale ids.
     *
     * @param  list<string>  $ids
     */
    protected function staleProblem(Request $request, array $ids): ApiProblem
    {
        $userId = $this->userId($request);
        $rows = FileItem::select(File::query())
            ->whereIn('id', array_values(array_filter($ids, fn ($id) => Str::isUuid($id))))
            ->get();

        // The user's own rows, and (people_sharing) the other accounts' rows
        // the user reaches, annotated; anything else is left out.
        [$own, $foreign] = $rows->partition(fn (File $file) => (int) $file->user_id === $userId);
        $items = $own->values()->concat($this->annotateShared($request, $foreign->values()));

        return ApiProblem::preconditionFailed(['items' => FileItem::collection($items)]);
    }

    /**
     * One page of an ordered query, by offset: the rows and the cursor of
     * the next page (null on the last one). $params are the filter and
     * sort parameters the cursor is bound to.
     *
     * @param  Builder<File>  $query  ordered so that the order is total
     * @param  array<string, mixed>  $params
     * @return array{0: Collection<int, File>, 1: ?string}
     */
    protected function offsetPage(Request $request, Builder $query, int $default, int $max, array $params = []): array
    {
        $limit = ApiCursor::limit($request, $default, $max);
        $offset = ApiCursor::offset(ApiCursor::from($request), $params);

        $rows = $query->offset($offset)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return [$rows, $more ? ApiCursor::encode(['o' => $offset + $limit], $params) : null];
    }

    /**
     * The ids of a JSON list field: 1..$max UUIDs (validated by the
     * caller's rules), lower case, without duplicates.
     *
     * @param  array<int, mixed>  $ids
     * @return list<string>
     */
    protected static function ids(array $ids): array
    {
        $unique = [];

        foreach ($ids as $id) {
            if (is_string($id)) {
                $unique[strtolower($id)] = true;
            }
        }

        return array_keys($unique);
    }
}
