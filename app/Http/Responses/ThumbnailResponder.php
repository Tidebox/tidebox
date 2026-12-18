<?php

namespace App\Http\Responses;

use App\Models\File;
use App\Support\InlineSafety;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The thumbnail of a file of the owner: an image, a video frame or the
 * first page of a PDF, made by the browser at upload or by the thumbnail
 * job. Used by the web app (Files\ThumbController) and the mobile API.
 *
 * The thumbnail URL carries a version (?v=) that changes with every new
 * thumbnail, so a response for the current version is cached for good. A
 * request for another version (an old page) is answered with what there
 * is now, but only revalidated, never cached for good.
 */
final class ThumbnailResponder
{
    public const IMMUTABLE = 'private, max-age=31536000, immutable';

    private const EXTENSIONS = [
        'image/webp' => 'webp',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /** A 404 when the item is a folder or has no thumbnail and no small original. */
    public static function respond(Request $request, File $file): Response
    {
        abort_if($file->isFolder(), 404);

        $thumbs = File::thumbStorage();

        if ($file->thumb_path && self::exists($thumbs, $file->thumb_path)) {
            $type = self::thumbType($thumbs, $file->thumb_path);
            $current = $request->query('v') === File::thumbVersion($file->thumb_path);

            return BlobResponder::make($request, $file->thumb_path, self::thumbName($file, $type), [
                'mime' => $type,
                'disk' => $thumbs,
                // A regenerated thumbnail gets a new path, so the path
                // identifies its content.
                'etag' => BlobResponder::etagFor('thumb:'.$file->thumb_path),
                'cacheControl' => $current ? self::IMMUTABLE : BlobResponder::DEFAULT_CACHE_CONTROL,
            ]);
        }

        // No thumbnail (yet): a small original image stands in for it; a
        // large one is never sent as a thumbnail.
        if (! $file->isImage() || ! $file->disk_path || (int) $file->size > File::THUMB_FALLBACK_MAX_BYTES) {
            abort(404);
        }

        return BlobResponder::make($request, $file->disk_path, $file->name, [
            'mime' => $file->mime_type,
            'etag' => $file->etag(),
            'lastModified' => $file->modified_at ?? $file->updated_at,
            // The thumbnail may appear any moment: revalidate.
            'cacheControl' => BlobResponder::DEFAULT_CACHE_CONTROL,
        ]);
    }

    private static function exists(Filesystem $disk, string $path): bool
    {
        try {
            return $disk->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Thumbnails are stored as webp, jpeg or png. The type is read from the
     * bytes; a thumbnail the disk cannot classify is still sent as an image
     * instead of failing the request.
     */
    private static function thumbType(Filesystem $thumbs, string $path): string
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

    /** "holiday.heic" with a webp thumbnail is offered as "holiday.webp". */
    private static function thumbName(File $file, string $type): string
    {
        $dot = strrpos($file->name, '.');
        $base = $dot !== false && $dot > 0 ? substr($file->name, 0, $dot) : $file->name;

        return $base.'.'.(self::EXTENSIONS[$type] ?? 'img');
    }
}
