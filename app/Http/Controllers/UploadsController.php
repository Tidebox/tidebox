<?php

namespace App\Http\Controllers;

use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\UploadRejected;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use App\Services\UploadSessionService;
use App\Services\UploadSource;
use App\Services\WriteOptions;
use App\Services\WriteResult;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * JSON endpoints of the resumable upload protocol (see
 * App\Services\UploadSessionService). Every error answer is
 * {code, message} plus fields the client needs to act on it (the server
 * offset after a 409 offset_mismatch, the existing item after a conflict).
 *
 * A folder another account shared with the user for editing takes uploads
 * too: the file is the owner's and counts against the owner's quota, the
 * session remembers who uploaded (see UploadSessionService::start()).
 */
class UploadsController extends Controller
{
    public function __construct(private UploadSessionService $uploads) {}

    /**
     * Resolved per call: the service keeps what it read for one request,
     * and a controller instance can outlive a request.
     */
    private function access(): FileAccess
    {
        return app(FileAccess::class);
    }

    /** POST /uploads/check: which of up to 2000 items would clash with an existing name. */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['nullable', 'string', 'max:64'],
            'items' => ['present', 'array', 'max:'.UploadSessionService::CHECK_MAX],
            'items.*' => ['array'],
            'items.*.name' => ['required', 'string', 'max:1024'],
            'items.*.relative_path' => ['nullable', 'string', 'max:4096'],
        ]);

        return $this->guard(fn () => response()->json(
            $this->uploads->check($this->owner($request, $data['parent_id'] ?? null), $data['parent_id'] ?? null, $data['items']),
        ));
    }

    /** POST /uploads: open an upload (or resume the same one, or finish an empty file). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:1024'],
            'size' => ['required', 'integer', 'min:0'],
            'parent_id' => ['nullable', 'string', 'max:64'],
            'relative_path' => ['nullable', 'string', 'max:4096'],
            'mime' => ['nullable', 'string', 'max:255'],
            'last_modified' => ['nullable', 'numeric'],
            'on_conflict' => ['nullable', 'string', Rule::in(WriteOptions::POLICIES)],
            'thumb' => ['nullable', 'file', 'mimetypes:image/webp,image/jpeg,image/png', 'max:2048'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $result = $this->uploads->start(
                $this->owner($request, $data['parent_id'] ?? null),
                $data,
                $request->file('thumb'),
                null,
                UploadSource::fromBrowserRequest($request),
                $this->user($request),
            );

            if ($result instanceof WriteResult || $result->isComplete()) {
                return $this->json($this->uploads->presentCompletion($result), 200, $result instanceof UploadSession ? $result : null);
            }

            return $this->json($this->uploads->present($result), $result->wasRecentlyCreated ? 201 : 200, $result);
        });
    }

    /** GET|HEAD /uploads/{upload}: the offset the server has (finishes an interrupted finalize). */
    public function show(Request $request, string $upload): JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $session = $this->uploads->settle($this->uploads->find($this->user($request), $upload, shared: true));

            return $this->answer($session);
        });
    }

    /** PATCH /uploads/{upload}: raw bytes at the offset in the Upload-Offset header. */
    public function append(Request $request, string $upload): JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $session = $this->uploads->find($this->user($request), $upload, shared: true);

            $session = $this->uploads->append(
                $session,
                $request->header('Upload-Offset'),
                $request->header('Content-Length') ?? $request->server('CONTENT_LENGTH'),
                $request->header('Content-Type'),
                $request->getContent(true),
            );

            return $this->answer($session);
        });
    }

    /** DELETE /uploads/{upload}: give the upload up. */
    public function destroy(Request $request, string $upload): Response|JsonResponse
    {
        return $this->guard(function () use ($request, $upload) {
            $this->uploads->cancel($this->uploads->find($this->user($request), $upload, shared: true));

            return response()->noContent();
        });
    }

    private function answer(UploadSession $session): JsonResponse
    {
        return $session->isComplete()
            ? $this->json($this->uploads->presentCompletion($session), 200, $session)
            : $this->json($this->uploads->present($session), 200, $session);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function json(array $body, int $status, ?UploadSession $session): JsonResponse
    {
        $response = response()->json($body, $status);
        $response->headers->set('Cache-Control', 'no-store');

        if ($session !== null) {
            $response->headers->set('Upload-Offset', (string) (int) $session->received);
            $response->headers->set('Upload-Length', (string) (int) $session->size);
        }

        return $response;
    }

    /**
     * Run an action and turn the domain exceptions into JSON answers.
     *
     * @param  Closure(): SymfonyResponse  $action
     */
    private function guard(Closure $action): mixed
    {
        try {
            return $action();
        } catch (UploadRejected $e) {
            return $this->error($e->status, $e->reason, $e->getMessage(), $e->extra);
        } catch (PathBlocked $e) {
            return $this->error(409, 'path_conflict', $e->getMessage(), ['path' => $e->path]);
        } catch (NameConflict $e) {
            return $this->error(409, $e->reason === 'name_conflict' ? 'conflict' : $e->reason, $e->getMessage());
        } catch (QuotaExceeded $e) {
            return $this->error(422, $e->reason, $e->getMessage());
        } catch (IncompleteUpload $e) {
            return $this->error(422, $e->reason, $e->getMessage());
        } catch (InvalidParent $e) {
            return $this->error(422, $e->reason, $e->getMessage());
        } catch (InvalidPath $e) {
            return $this->error(422, 'invalid_path', $e->getMessage(), ['reason' => $e->reason, 'path' => $e->path]);
        } catch (InvalidFileName $e) {
            return $this->error(422, 'invalid_name', $e->getMessage(), ['reason' => $e->reason]);
        } catch (StoreUnavailable $e) {
            report($e);

            return $this->error(503, $e->reason, $e->getMessage());
        } catch (StorageWriteFailed $e) {
            report($e);

            return $this->error(500, $e->reason, $e->userMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        $response = response()->json(['code' => $code, 'message' => $message] + $extra, $status);
        $response->headers->set('Cache-Control', 'no-store');

        if (isset($extra['offset']) && is_int($extra['offset'])) {
            $response->headers->set('Upload-Offset', (string) $extra['offset']);
        }

        return $response;
    }

    /**
     * Whose tree the upload goes into: the user's, or the owner of a folder
     * shared with the user for editing.
     *
     * @throws InvalidParent
     */
    private function owner(Request $request, ?string $parentId): User
    {
        $user = $this->user($request);
        $ownerId = $this->access()->writableFolderOwner($user, $parentId);

        return $ownerId === (int) $user->id ? $user : User::query()->findOrFail($ownerId);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
