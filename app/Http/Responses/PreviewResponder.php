<?php

namespace App\Http\Responses;

use App\Models\File;
use App\Services\ThumbnailGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The image shown in a preview: the 2048 px WebP rendition of a large
 * image when it has been made, the original otherwise. Used by the web app
 * (Files\PreviewController) and the mobile API.
 *
 * The preview URL is versioned with the content (?v=), and the rendition
 * belongs to exactly one content, so a rendition for the current version
 * is cached for good. The original stand-in is only revalidated: its
 * rendition may be written a moment later.
 */
final class PreviewResponder
{
    /** A 404 for a folder or a row without content. */
    public static function respond(Request $request, File $file): Response
    {
        if ($file->isFolder() || ! $file->disk_path) {
            abort(404);
        }

        $rendition = ThumbnailGenerator::renditionPath($file);
        $disk = File::thumbStorage();

        try {
            $hasRendition = $rendition !== null && $disk->exists($rendition);
        } catch (Throwable) {
            $hasRendition = false;
        }

        if ($hasRendition) {
            $current = $request->query('v') === File::contentVersion($file->disk_path);

            return BlobResponder::make($request, $rendition, self::renditionName($file), [
                'mime' => 'image/webp',
                'disk' => $disk,
                'etag' => BlobResponder::etagFor('preview:'.$rendition),
                'lastModified' => $file->modified_at ?? $file->updated_at,
                'cacheControl' => $current ? ThumbnailResponder::IMMUTABLE : BlobResponder::DEFAULT_CACHE_CONTROL,
            ]);
        }

        return BlobResponder::make($request, $file->disk_path, $file->name, [
            'mime' => $file->mime_type,
            'etag' => $file->etag(),
            'lastModified' => $file->modified_at ?? $file->updated_at,
            'cacheControl' => BlobResponder::DEFAULT_CACHE_CONTROL,
        ]);
    }

    /** "IMG_0042.JPG" shown from its rendition is "IMG_0042.webp". */
    private static function renditionName(File $file): string
    {
        $dot = strrpos($file->name, '.');
        $base = $dot !== false && $dot > 0 ? substr($file->name, 0, $dot) : $file->name;

        return $base.'.webp';
    }
}
