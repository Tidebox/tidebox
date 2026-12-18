<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Responses\BlobResponder;
use App\Http\Responses\PreviewResponder;
use App\Http\Responses\ThumbnailResponder;
use App\Models\Device;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bytes of a file: content (ranges, validators, HEAD), thumbnail,
 * preview, and the same content through a signed link. Content, thumbnail
 * and preview also serve items shared with the user (people_sharing);
 * signed links stay the owner's.
 */
class ContentController extends ApiController
{
    /** GET|HEAD /api/v1/files/{file}/content?disposition=inline|attachment */
    public function content(Request $request, string $file): Response
    {
        return self::send($request, $this->reachableFile($request, $file));
    }

    /** GET /api/v1/files/{file}/thumbnail?v= */
    public function thumbnail(Request $request, string $file): Response
    {
        return ThumbnailResponder::respond($request, $this->reachableItem($request, $file));
    }

    /** GET /api/v1/files/{file}/preview?v=: images only. */
    public function preview(Request $request, string $file): Response
    {
        $item = $this->reachableFile($request, $file);

        if (! $item->isImage()) {
            throw ApiProblem::notFound('Previews exist for images only; use the content.');
        }

        return PreviewResponder::respond($request, $item);
    }

    /**
     * GET|HEAD /api/v1/signed/files/{file}/content?device=&disposition=&expires=&signature=
     *
     * No token: the signature (checked by the "signed" middleware) is the
     * ticket. The device it was made for must still be paired, its account
     * enabled and not being deleted, and own the file; otherwise it is the
     * same 403 as a bad signature.
     */
    public function signed(Request $request, string $file): Response
    {
        $deviceId = $request->query('device');

        $device = is_string($deviceId) && Str::isUuid($deviceId)
            ? Device::query()->find(strtolower($deviceId))
            : null;

        if ($device === null || $device->isRevoked()) {
            throw new InvalidSignatureException;
        }

        // A disabled account's links stop working, like its device tokens.
        $owner = $device->user;
        if ($owner === null || $owner->isDisabled() || $owner->isBeingDeleted()) {
            throw new InvalidSignatureException;
        }

        $item = Str::isUuid($file)
            ? File::query()->whereKey(strtolower($file))->where('user_id', $device->user_id)->first()
            : null;

        if ($item === null || $item->isFolder()) {
            throw new InvalidSignatureException;
        }

        return self::send($request, $item);
    }

    private static function send(Request $request, File $file): Response
    {
        // A row without content, or a blob gone from the disk, is a 404.
        if (! $file->disk_path) {
            throw ApiProblem::notFound();
        }

        return BlobResponder::make($request, $file->disk_path, $file->name, [
            'mime' => $file->mime_type,
            'disposition' => $request->query('disposition') === 'attachment' ? 'attachment' : 'inline',
            'etag' => $file->etag(),
            'lastModified' => $file->modified_at ?? $file->updated_at,
        ]);
    }
}
