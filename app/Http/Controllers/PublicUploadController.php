<?php

namespace App\Http\Controllers;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\UploadRejected;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\PublicShareAccess;
use App\Services\PublicUploadScope;
use App\Services\UploadSessionService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The resumable upload protocol for visitors of an upload-only link
 * (/s/{token}/uploads...), see routes/web/share-upload.php. It is the same
 * protocol as the owner's (App\Http\Controllers\UploadsController), with a
 * scope instead of a signed-in user:
 *
 *  - the files belong to the owner of the shared folder and always land
 *    in that folder (no parent_id, no relative_path is read);
 *  - a taken name is never replaced: the new file is kept as "name (2)";
 *  - no thumbnail is accepted from the browser;
 *  - each upload is bound to the link and to the visitor's session, so
 *    another visitor gets a 404 for it;
 *  - nothing about the folder ever goes back: a running upload reports its
 *    progress, a finished one only {name, size} of what was sent.
 *
 * Guards, in this order: the link exists (404); it is an upload link (403);
 * it has not expired (403); a protected link was unlocked by this visitor
 * (403); the shared folder is alive (404); then the owner's quota (422,
 * share.cannot_accept) and the free disk (507) when an upload opens.
 */
class PublicUploadController extends Controller
{
    /** Fields of an error answer a visitor may see (no free space, no existing item). */
    private const PUBLIC_EXTRA = ['offset', 'size', 'max', 'max_chunk'];

    public function __construct(
        private PublicShareAccess $access,
        private UploadSessionService $uploads,
    ) {}

    /** POST /s/{token}/uploads: open an upload (or resume the same one, or store an empty file). */
    public function store(Request $request, string $token): JsonResponse
    {
        $scope = $this->scope($request, $token);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:1024'],
            'size' => ['required', 'integer', 'min:0'],
            'mime' => ['nullable', 'string', 'max:255'],
            'last_modified' => ['nullable', 'numeric'],
        ]);

        return $this->guard(function () use ($scope, $data) {
            $session = $this->uploads->startPublic($scope, $data);

            return $this->json(
                $this->uploads->presentForGuest($session),
                $session->wasRecentlyCreated && ! $session->isComplete() ? 201 : 200,
                $session,
            );
        });
    }

    /** GET|HEAD /s/{token}/uploads/{upload}: the offset the server has (finishes an interrupted finalize). */
    public function show(Request $request, string $token, string $upload): JsonResponse
    {
        $scope = $this->scope($request, $token);

        return $this->guard(function () use ($scope, $upload) {
            $session = $this->uploads->settle($this->uploads->findForGuest($scope, $upload));

            return $this->json($this->uploads->presentForGuest($session), 200, $session);
        });
    }

    /** PATCH /s/{token}/uploads/{upload}: raw bytes at the offset in the Upload-Offset header. */
    public function append(Request $request, string $token, string $upload): JsonResponse
    {
        $scope = $this->scope($request, $token);

        return $this->guard(function () use ($request, $scope, $upload) {
            $session = $this->uploads->append(
                $this->uploads->findForGuest($scope, $upload),
                $request->header('Upload-Offset'),
                $request->header('Content-Length') ?? $request->server('CONTENT_LENGTH'),
                $request->header('Content-Type'),
                $request->getContent(true),
            );

            return $this->json($this->uploads->presentForGuest($session), 200, $session);
        });
    }

    /** DELETE /s/{token}/uploads/{upload}: give the upload up (a stored file stays). */
    public function destroy(Request $request, string $token, string $upload): Response|JsonResponse
    {
        $scope = $this->scope($request, $token);

        return $this->guard(function () use ($scope, $upload) {
            $this->uploads->cancel($this->uploads->findForGuest($scope, $upload));

            return response()->noContent();
        });
    }

    /**
     * Every guard up to the shared folder, then who the visitor is: the
     * sha1 of their session id, so their uploads are theirs alone.
     */
    private function scope(Request $request, string $token): PublicUploadScope
    {
        $share = $this->access->accessible($request, $token, PublicShareAccess::UPLOAD);
        $folder = $this->access->uploadFolder($share);
        $owner = User::query()->find($folder->user_id);

        abort_if($owner === null, 404);

        return new PublicUploadScope($share, $folder, $owner, $this->guestKey($request));
    }

    private function guestKey(Request $request): string
    {
        $session = $request->session();

        // A brand-new visitor's session is only stored at the end of this
        // request; give it something to keep so the id stays the same.
        if (! $session->has('share_upload_visitor')) {
            $session->put('share_upload_visitor', true);
        }

        return sha1((string) $session->getId());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function json(array $body, int $status, UploadSession $session): JsonResponse
    {
        $response = response()->json($body, $status);
        $response->headers->set('Cache-Control', 'no-store');

        if (! $session->isComplete()) {
            $response->headers->set('Upload-Offset', (string) (int) $session->received);
            $response->headers->set('Upload-Length', (string) (int) $session->size);
        }

        return $response;
    }

    /**
     * Run an action and turn the domain exceptions into JSON answers a
     * visitor may see: the code, a message and nothing about the folder,
     * the owner's quota or the server's disks.
     *
     * @param  Closure(): SymfonyResponse  $action
     */
    private function guard(Closure $action): mixed
    {
        try {
            return $action();
        } catch (UploadRejected $e) {
            if ($e->reason === 'disk_full') {
                return $this->error(507, 'disk_full', __('share.cannot_accept'));
            }

            $extra = array_intersect_key($e->extra, array_flip(self::PUBLIC_EXTRA));

            if (in_array($e->reason, ['parent_missing', 'conflict', 'type_conflict'], true)) {
                // The folder went away or changed under the upload.
                return $this->error($e->status, $e->reason, __('share.upload_failed'));
            }

            return $this->error($e->status, $e->reason, $e->getMessage(), $extra);
        } catch (QuotaExceeded) {
            return $this->error(422, 'cannot_accept', __('share.cannot_accept'));
        } catch (DiskFull) {
            return $this->error(507, 'disk_full', __('share.cannot_accept'));
        } catch (InvalidFileName $e) {
            return $this->error(422, 'invalid_name', __('share.invalid_name'), ['reason' => $e->reason]);
        } catch (IncompleteUpload $e) {
            return $this->error(422, $e->reason, __('share.upload_failed'));
        } catch (InvalidParent|PathBlocked) {
            return $this->error(404, 'folder_gone', __('share.folder_gone'));
        } catch (NameConflict) {
            // keep_both picks another name; a race lost twice is just retried.
            return $this->error(409, 'conflict', __('share.upload_failed'));
        } catch (StoreUnavailable $e) {
            report($e);

            return $this->error(503, 'store_unavailable', __('share.upload_unavailable'));
        } catch (StorageWriteFailed $e) {
            report($e);

            return $this->error(500, 'write_failed', __('share.upload_failed'));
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
}
