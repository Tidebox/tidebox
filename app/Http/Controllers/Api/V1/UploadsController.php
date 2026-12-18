<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\UploadRejected;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\UploadSessionService;
use App\Services\UploadSource;
use App\Services\WriteOptions;
use App\Services\WriteResult;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The resumable upload protocol of the web app (App\Services\UploadSessionService)
 * with the device token: the same calls as App\Http\Controllers\UploadsController,
 * answered in the shapes of the mobile API (FileItem instead of the
 * browser's FileData, ISO dates, modified_at instead of last_modified).
 *
 * (people_sharing) A folder another account shared with the user for
 * editing takes uploads too, as in the web app: the file is the owner's and
 * counts against the owner's quota, the session remembers who uploaded
 * (uploaded_by) and only that account finds it; the service's limits for
 * such uploads apply (UploadSessionService::start()).
 */
class UploadsController extends ApiController
{
    public function __construct(private UploadSessionService $uploads) {}

    /** POST /api/v1/uploads/check */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'items' => ['present', 'array', 'max:'.UploadSessionService::CHECK_MAX],
            'items.*' => ['array'],
            'items.*.name' => ['required', 'string', 'max:1024'],
            'items.*.relative_path' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $result = $this->uploads->check($this->owner($request, $data['parent_id'] ?? null), $data['parent_id'] ?? null, $data['items']);

        $ids = array_values(array_filter(array_map(fn (array $conflict) => $conflict['existing']['id'] ?? null, $result['conflicts'])));
        $existing = $ids === [] ? collect() : $this->annotateShared($request, FileItem::withMedia(FileItem::select(File::query())
            ->whereIn('id', $ids)
            ->get()))
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        $result['conflicts'] = array_map(function (array $conflict) use ($existing): array {
            if (isset($conflict['existing']['id'])) {
                $row = $existing->get(strtolower((string) $conflict['existing']['id']));
                $conflict['existing'] = $row === null ? null : FileItem::from($row);
            }

            return $conflict;
        }, $result['conflicts']);

        return response()->json($result);
    }

    /** POST /api/v1/uploads: open an upload (or resume the same one, or finish an empty file). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:1024'],
            'size' => ['required', 'integer', 'min:0'],
            'parent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'relative_path' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'mime' => ['sometimes', 'nullable', 'string', 'max:255'],
            'modified_at' => ['sometimes', 'nullable', 'date'],
            'sha256' => ['sometimes', 'nullable', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/'],
            'on_conflict' => ['sometimes', 'nullable', 'string', Rule::in([...WriteOptions::POLICIES, 'rename'])],
            'replace_if_etag' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        if (($data['on_conflict'] ?? null) === 'rename') {
            $data['on_conflict'] = WriteOptions::KEEP_BOTH;
        }

        // The service takes the browser's File.lastModified (milliseconds).
        if (isset($data['modified_at'])) {
            $data['last_modified'] = Carbon::parse((string) $data['modified_at'])->getTimestampMs();
        }

        unset($data['modified_at']);

        return $this->guard(function () use ($request, $data) {
            $result = $this->uploads->start(
                $this->owner($request, $data['parent_id'] ?? null),
                $data,
                null,
                null,
                UploadSource::fromApiRequest($request),
                $this->user($request),
            );

            if ($result instanceof WriteResult) {
                return $this->json($this->completion($result, (int) $data['size']), 200, null);
            }

            if ($result->isComplete()) {
                return $this->json($this->completion($result), 200, $result);
            }

            return $this->json($this->present($result), $result->wasRecentlyCreated ? 201 : 200, $result);
        });
    }

    /** GET|HEAD /api/v1/uploads/{upload}: the offset the server has (finishes an interrupted finalize). */
    public function show(Request $request, string $upload): JsonResponse
    {
        return $this->guard(fn () => $this->answer($this->uploads->settle($this->find($request, $upload))));
    }

    /** HEAD /api/v1/uploads/{upload}: as GET (counted as a transfer); the body is dropped. */
    public function head(Request $request, string $upload): JsonResponse
    {
        return $this->show($request, $upload);
    }

    /** PATCH /api/v1/uploads/{upload}: raw bytes at the offset in the Upload-Offset header. */
    public function append(Request $request, string $upload): JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $session = $this->uploads->append(
                $this->find($request, $upload),
                $request->header('Upload-Offset'),
                $request->header('Content-Length') ?? $request->server('CONTENT_LENGTH'),
                $request->header('Content-Type'),
                $request->getContent(true),
            );

            return $this->answer($session);
        });
    }

    /** POST /api/v1/uploads/{upload}/finalize: the completion, or 409 not_fully_received. */
    public function finalize(Request $request, string $upload): JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $session = $this->uploads->settle($this->find($request, $upload));

            if (! $session->isComplete()) {
                throw new UploadRejected(409, 'not_fully_received', ['offset' => (int) $session->received]);
            }

            return $this->answer($session);
        });
    }

    /** DELETE /api/v1/uploads/{upload}: give the upload up. */
    public function destroy(Request $request, string $upload): Response|JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $this->uploads->cancel($this->find($request, $upload));

            return response()->noContent();
        });
    }

    private function find(Request $request, string $upload): UploadSession
    {
        if (! Str::isUuid($upload)) {
            throw new UploadRejected(404, 'not_found');
        }

        // Also the user's uploads into folders shared with them (uploaded_by).
        return $this->uploads->find($this->user($request), $upload, shared: true);
    }

    private function answer(UploadSession $session): JsonResponse
    {
        return $session->isComplete()
            ? $this->json($this->completion($session), 200, $session)
            : $this->json($this->present($session), 200, $session);
    }

    /**
     * A session that is still receiving bytes.
     *
     * @return array<string, mixed>
     */
    private function present(UploadSession $session): array
    {
        $body = $this->uploads->present($session);
        $body['expires_at'] = FileItem::date($body['expires_at'] ?? null);

        return $body;
    }

    /**
     * A finished upload: what happened and the file it became.
     *
     * @return array<string, mixed>
     */
    private function completion(UploadSession|WriteResult $done, ?int $size = null): array
    {
        if ($done instanceof WriteResult) {
            $file = $this->reload($done->file);

            return [
                'id' => null,
                'complete' => true,
                'outcome' => $done->outcome,
                'offset' => $size ?? (int) $file->size,
                'size' => $size ?? (int) $file->size,
                'item' => $this->itemJson(request(), $file),
            ];
        }

        $file = $done->file_id === null ? null : FileItem::select(File::query())->whereKey($done->file_id)->first();

        return [
            'id' => (string) $done->id,
            'complete' => true,
            'outcome' => $done->outcome,
            'offset' => (int) $done->size,
            'size' => (int) $done->size,
            'item' => $file === null ? null : $this->itemJson(request(), $file),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function json(array $body, int $status, ?UploadSession $session): JsonResponse
    {
        $response = response()->json($body, $status);

        if ($session !== null) {
            $response->headers->set('Upload-Offset', (string) (int) $session->received);
            $response->headers->set('Upload-Length', (string) (int) $session->size);
        }

        return $response;
    }

    /**
     * Run an action and give the exceptions whose code differs in the
     * upload protocol their upload code; App\Support\ApiErrors renders
     * them (and everything else).
     *
     * @param  Closure(): SymfonyResponse  $action
     */
    private function guard(Closure $action): mixed
    {
        try {
            return $action();
        } catch (UploadRejected $e) {
            if (! array_key_exists('existing', $e->extra)) {
                throw $e;
            }

            // The service describes the item in the way with the browser's
            // shape; the app gets a FileItem.
            $extra = $e->extra;
            $id = is_array($extra['existing'] ?? null) ? ($extra['existing']['id'] ?? null) : null;
            $row = is_string($id) ? FileItem::select(File::query())->whereKey($id)->first() : null;
            $extra['existing'] = $row === null ? null : $this->itemJson(request(), $row);

            throw new ApiProblem($e->status, $e->reason, $e->getMessage(), $extra, [], $e);
        } catch (PathBlocked $e) {
            throw new ApiProblem(409, 'path_conflict', $e->getMessage(), ['path' => $e->path], [], $e);
        } catch (NameConflict $e) {
            throw new ApiProblem(409, $e->reason === 'name_conflict' ? 'conflict' : $e->reason, $e->getMessage(), [], [], $e);
        } catch (InvalidPath $e) {
            throw new ApiProblem(422, 'invalid_path', $e->getMessage(), ['reason' => $e->reason, 'path' => $e->path], [], $e);
        }
    }

    /**
     * Whose tree the upload goes into: the user's, or the owner of a folder
     * shared with the user for editing (403 permission_denied for one
     * shared for viewing only).
     */
    private function owner(Request $request, ?string $parentId): User
    {
        $user = $this->user($request);
        $ownerId = $this->writableOwner($request, $parentId);

        return $ownerId === (int) $user->getKey() ? $user : User::query()->findOrFail($ownerId);
    }
}
