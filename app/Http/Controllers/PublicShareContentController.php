<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Files\ZipController;
use App\Http\Responses\BlobResponder;
use App\Models\File;
use App\Services\FileZipper;
use App\Services\PublicShareAccess;
use App\Support\PublicZipLimit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The bytes behind a share link: inline view and download. */
class PublicShareContentController extends Controller
{
    public function __construct(private PublicShareAccess $access) {}

    public function raw(string $token, Request $request): Response
    {
        $share = $this->access->accessible($request, $token, PublicShareAccess::READ);
        $file = $this->access->resolveFile($share, $request->query('file'));

        return $this->respond($request, $file, 'inline');
    }

    public function download(string $token, Request $request, FileZipper $zipper, PublicZipLimit $zipLimit): Response
    {
        $share = $this->access->accessible($request, $token, PublicShareAccess::DOWNLOAD);

        $file = $this->access->resolve($share, $request->query('file'));

        if ($file->isFolder()) {
            // The archive is streamed while it is built, with no temporary
            // file; the cap still bounds how long a stranger's click can keep
            // a PHP worker busy, and a folder above it is refused before any
            // byte is written. Single files stay downloadable one by one.
            if ($zipLimit->exceeds($file)) {
                abort(413, $zipLimit->message());
            }

            // Entry times in the owner's zone: the visitor's is unknown.
            return ZipController::streamResponse($zipper, [$file], $file->name.'.zip');
        }

        return $this->respond($request, $file, 'attachment');
    }

    /**
     * One shared file, with byte ranges and revalidation. Uploaded content
     * is never allowed to run on the share page's origin: see InlineSafety.
     */
    private function respond(Request $request, File $file, string $disposition): Response
    {
        if (! $file->disk_path) {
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
