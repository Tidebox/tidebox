<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\Device;
use App\Models\File;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Helpers of the file API controllers: the authenticated user and device,
 * the owner's items (anything else is 404 not_found, never 403), the
 * rev preconditions and offset paging.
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

    /**
     * An item of the user, in the trash or not, with the FileItem columns
     * and its link count.
     *
     * @throws ApiProblem 404 not_found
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

        return $file ?? throw ApiProblem::notFound();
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

        throw ApiProblem::preconditionFailed(['item' => FileItem::from($file)]);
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
    protected function staleProblem(int $userId, array $ids): ApiProblem
    {
        $items = FileItem::select(File::query())
            ->where('user_id', $userId)
            ->whereIn('id', array_values(array_filter($ids, fn ($id) => Str::isUuid($id))))
            ->get();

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
