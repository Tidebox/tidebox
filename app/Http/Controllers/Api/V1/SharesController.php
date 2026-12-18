<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\Share;
use App\Services\ShareManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner's public links (ShareManager does the work).
 */
class SharesController extends ApiController
{
    public function __construct(private ShareManager $shares) {}

    /** GET /api/v1/shares: every link of the account, newest first. */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $limit = ApiCursor::limit($request, FoldersController::PAGE_DEFAULT, FoldersController::PAGE_MAX);
        $offset = ApiCursor::offset(ApiCursor::from($request), ['shares' => true]);

        $rows = Share::query()
            ->ownedBy($userId)
            ->with('file:id,user_id,parent_id,name,type,mime_type,is_trashed')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit + 1)
            ->get();

        $more = $rows->count() > $limit;

        return response()->json([
            'items' => $rows->take($limit)->map(fn (Share $share) => $this->row($share))->values(),
            'next_cursor' => $more ? ApiCursor::encode(['o' => $offset + $limit], ['shares' => true]) : null,
            'counts' => $this->shares->counts($userId),
        ]);
    }

    /** GET /api/v1/files/{file}/shares */
    public function forFile(Request $request, string $file): JsonResponse
    {
        $item = $this->ownedItem($request, $file);

        $shares = $item->shares()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Share $share) => $share->setRelation('file', $item))
            ->map(fn (Share $share) => $this->row($share))
            ->values();

        return response()->json([
            'file' => [
                'id' => (string) $item->id,
                'name' => $item->name,
                'type' => $item->type,
                'is_trashed' => (bool) $item->is_trashed,
            ],
            'shares' => $shares,
            'upload_available' => $item->isFolder(),
        ]);
    }

    /** POST /api/v1/shares {file_id, permission, password?, expires_at?} */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['file_id' => ['required', 'string', 'max:64'], ...$this->shares->rules(creating: true)]);

        $file = $this->ownedItem($request, (string) $data['file_id']);

        if ($file->is_trashed) {
            throw ApiProblem::trashed();
        }

        $share = $this->guardPermission(fn () => $this->shares->create($file, $data));

        return response()->json(['share' => $this->row($share)], 201);
    }

    /** PATCH /api/v1/shares/{share} */
    public function update(Request $request, string $share): JsonResponse
    {
        $row = $this->owned($request, $share);
        $data = $this->validated($request, $this->shares->rules(creating: false));

        $this->guardPermission(fn () => $this->shares->update($row, $data, $request->boolean('remove_password')));

        return response()->json(['share' => $this->row($row->refresh()->load('file'))]);
    }

    /** DELETE /api/v1/shares/{share} */
    public function destroy(Request $request, string $share): JsonResponse
    {
        $row = $this->owned($request, $share);

        $this->shares->revoke($row);

        return response()->json(['deleted' => (string) $row->id]);
    }

    private function owned(Request $request, string $id): Share
    {
        $share = Str::isUuid($id)
            ? Share::query()->whereKey(strtolower($id))->ownedBy($this->userId($request))->with('file')->first()
            : null;

        return $share ?? throw ApiProblem::notFound('No such link.');
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return Validator::make($request->all(), $rules, $this->shares->messages())->validate();
    }

    /**
     * An upload link on a file is its own code in the API.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function guardPermission(callable $action): mixed
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            if (array_key_exists('permission', $e->errors())) {
                throw new ApiProblem(422, 'upload_folder_only', 'Upload links are for folders only.', [], [], $e);
            }

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function row(Share $share): array
    {
        return $this->shares->row($share, fn ($date) => FileItem::date($date));
    }
}
