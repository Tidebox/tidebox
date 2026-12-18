<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Responses\BlobResponder;
use App\Models\File;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bytes of one file of the owner: inline or as a download. Both support
 * byte ranges and revalidation, see BlobResponder.
 */
class StreamController extends Controller
{
    public function stream(Request $request, File $file): Response
    {
        $this->authorize('view', $file);

        return $this->respond($request, $file, 'inline');
    }

    /** $request is absent when another controller hands a file over. */
    public function download(File $file, ?Request $request = null): Response
    {
        $this->authorize('view', $file);

        if ($file->isFolder()) {
            return app()->call([app(ZipController::class), 'folder'], ['file' => $file]);
        }

        return $this->respond($request ?? request(), $file, 'attachment');
    }

    private function respond(Request $request, File $file, string $disposition): Response
    {
        // A folder, or a row without content, has nothing to send; a blob
        // that is gone from the disk is a 404 from the responder.
        if ($file->isFolder() || ! $file->disk_path) {
            abort(404);
        }

        return BlobResponder::make($request, $file->disk_path, $file->name, [
            'mime' => $file->mime_type,
            'disposition' => $disposition,
            'etag' => $file->etag(),
            'lastModified' => $file->modified_at ?? $file->updated_at,
        ]);
    }
}
