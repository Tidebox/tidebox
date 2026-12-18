<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\FileItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * POST /api/v1/files/{file}/links: a short-lived signed URL of the
 * content, for apps that cannot send the token (DownloadManager, an
 * external player). It names the device, so removing the device voids it.
 */
class LinksController extends ApiController
{
    public const TTL_MIN = 60;

    public const TTL_MAX = 86400;

    public const TTL_DEFAULT = 3600;

    public function store(Request $request, string $file): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['sometimes', 'nullable', 'string', 'in:download,stream'],
            'ttl' => ['sometimes', 'nullable', 'integer', 'min:'.self::TTL_MIN, 'max:'.self::TTL_MAX],
        ]);

        $item = $this->ownedFile($request, $file);
        $expires = Carbon::now()->startOfSecond()->addSeconds((int) ($data['ttl'] ?? self::TTL_DEFAULT));

        // Signed over the path only, so the link works on whatever host
        // name the other app reaches the server on.
        $path = URL::temporarySignedRoute('api.v1.signed.content', $expires, [
            'file' => (string) $item->id,
            'device' => (string) $this->device($request)->id,
            'disposition' => ($data['purpose'] ?? 'download') === 'stream' ? 'inline' : 'attachment',
        ], absolute: false);

        return response()->json([
            'url' => url($path),
            'expires_at' => FileItem::date($expires),
        ], 201);
    }
}
