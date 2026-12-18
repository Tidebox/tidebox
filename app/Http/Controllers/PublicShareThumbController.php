<?php

namespace App\Http\Controllers;

use App\Http\Responses\BlobResponder;
use App\Models\File;
use App\Services\PublicShareAccess;
use App\Services\ThumbnailGenerator;
use App\Support\InlineSafety;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Small images for the public share page: the thumbnails of a shared
 * folder's grid (?file=) and the mid-size rendition a large shared image is
 * previewed from (?file=&size=preview).
 *
 * Same access rules as the raw content of the share: 403 while the link is
 * expired, locked by its password or upload-only; 404 for anything that is
 * not a live file inside the shared tree, and for folders.
 *
 * The page puts a version (?v=) in the URL that changes with the thumbnail
 * or the content, so the response for the current version may be kept by
 * the visitor's browser for a day. Never by a shared cache: 'private'.
 */
class PublicShareThumbController extends Controller
{
    private const CACHED = 'private, max-age=86400';

    private const EXTENSIONS = [
        'image/webp' => 'webp',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(private PublicShareAccess $access) {}

    public function __invoke(string $token, Request $request): Response
    {
        $share = $this->access->accessible($request, $token, PublicShareAccess::READ);
        $file = $this->access->resolveFile($share, $request->query('file'));

        abort_unless($file->disk_path, 404);

        return $request->query('size') === 'preview'
            ? $this->preview($request, $file)
            : $this->thumb($request, $file);
    }

    private function thumb(Request $request, File $file): Response
    {
        $thumbs = File::thumbStorage();

        if ($file->thumb_path && $this->exists($thumbs, $file->thumb_path)) {
            $type = $this->thumbType($thumbs, $file->thumb_path);
            $current = $request->query('v') === File::thumbVersion($file->thumb_path);

            return BlobResponder::make($request, $file->thumb_path, $this->renamed($file, self::EXTENSIONS[$type] ?? 'img'), [
                'mime' => $type,
                'disk' => $thumbs,
                'etag' => BlobResponder::etagFor('thumb:'.$file->thumb_path),
                'cacheControl' => $current ? self::CACHED : BlobResponder::DEFAULT_CACHE_CONTROL,
            ]);
        }

        // No thumbnail (yet): a small original image stands in for it; a
        // large one is never sent as a thumbnail.
        abort_if(! $file->isImage() || (int) $file->size > File::THUMB_FALLBACK_MAX_BYTES, 404);

        return $this->original($request, $file);
    }

    /**
     * The image a visitor previews: the 2048 px rendition of a large photo
     * when it exists, the original otherwise. Images only.
     */
    private function preview(Request $request, File $file): Response
    {
        abort_unless($file->isImage(), 404);

        $rendition = ThumbnailGenerator::renditionPath($file);
        $disk = File::thumbStorage();

        if ($rendition !== null && $this->exists($disk, $rendition)) {
            $current = $request->query('v') === File::contentVersion((string) $file->disk_path);

            return BlobResponder::make($request, $rendition, $this->renamed($file, 'webp'), [
                'mime' => 'image/webp',
                'disk' => $disk,
                'etag' => BlobResponder::etagFor('preview:'.$rendition),
                'lastModified' => $file->modified_at ?? $file->updated_at,
                'cacheControl' => $current ? self::CACHED : BlobResponder::DEFAULT_CACHE_CONTROL,
            ]);
        }

        return $this->original($request, $file);
    }

    /** The original content, revalidated: its thumbnail may appear any moment. */
    private function original(Request $request, File $file): Response
    {
        return BlobResponder::make($request, (string) $file->disk_path, $file->name, [
            'mime' => $file->mime_type,
            'etag' => $file->etag(),
            'lastModified' => $file->modified_at ?? $file->updated_at,
            'cacheControl' => BlobResponder::DEFAULT_CACHE_CONTROL,
        ]);
    }

    private function exists(Filesystem $disk, string $path): bool
    {
        try {
            return $disk->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Thumbnails are stored as webp, jpeg or png. The type is read from the
     * bytes; one the disk cannot classify is still sent as an image.
     */
    private function thumbType(Filesystem $thumbs, string $path): string
    {
        try {
            $type = $thumbs->mimeType($path);
        } catch (Throwable) {
            $type = null;
        }

        return is_string($type) && str_starts_with($type, 'image/') && InlineSafety::isSafeInline($type)
            ? $type
            : 'image/webp';
    }

    /** "holiday.heic" shown from a webp is offered as "holiday.webp". */
    private function renamed(File $file, string $extension): string
    {
        $dot = strrpos($file->name, '.');
        $base = $dot !== false && $dot > 0 ? substr($file->name, 0, $dot) : $file->name;

        return $base.'.'.$extension;
    }
}
