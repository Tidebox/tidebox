<?php

namespace App\Models\Concerns;

use App\Models\File;

/**
 * Presentation helpers of App\Models\File: kind checks, readable size, URLs.
 *
 * @mixin File
 */
trait FileUrls
{
    /** Largest original an image without thumbnail is shown by as its own thumbnail. */
    public const THUMB_FALLBACK_MAX_BYTES = 2 * 1024 * 1024;

    public function isFolder(): bool
    {
        return $this->type === 'folder';
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    public function formattedSize(): string
    {
        if ($this->size === null) {
            return '';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $size = $this->size;

        while ($size >= 1024 && $i < 4) {
            $size /= 1024;
            $i++;
        }

        return round($size, 1).' '.$units[$i];
    }

    public function url(): ?string
    {
        if (! $this->disk_path) {
            return null;
        }

        return route('files.stream', $this->id);
    }

    public function downloadUrl(): ?string
    {
        if (! $this->isFolder() && ! $this->disk_path) {
            return null;
        }

        return route('files.download', $this->id);
    }

    /**
     * The thumbnail of any file that has one (image, video, PDF). The URL
     * carries a version taken from the thumbnail path, which changes with
     * every new thumbnail, so the response can be cached for good.
     *
     * An image without a thumbnail (not made yet, or failed) falls back to
     * the original only while that is small; otherwise the listing shows
     * an icon rather than loading a large original as a thumbnail.
     */
    public function thumbUrl(): ?string
    {
        if ($this->isFolder()) {
            return null;
        }

        if ($this->thumb_path) {
            return route('files.thumb', ['file' => $this->id, 'v' => self::thumbVersion($this->thumb_path)]);
        }

        if ($this->isImage() && $this->disk_path && (int) $this->size <= self::THUMB_FALLBACK_MAX_BYTES) {
            return $this->url();
        }

        return null;
    }

    /**
     * The image to show in the preview: the mid-size rendition of a large
     * image when there is one, the original otherwise (see
     * PreviewController). The version follows the content.
     */
    public function previewUrl(): ?string
    {
        if ($this->isFolder() || ! $this->disk_path) {
            return null;
        }

        return route('files.preview', ['file' => $this->id, 'v' => self::contentVersion($this->disk_path)]);
    }

    /** Version token of a thumbnail URL: the first 8 hex digits of sha1(thumb_path). */
    public static function thumbVersion(string $thumbPath): string
    {
        return substr(sha1($thumbPath), 0, 8);
    }

    /**
     * Version token of a content URL: the first 8 hex digits of the file's
     * ETag (md5 of the blob path), so the browser can build it from `etag`.
     */
    public static function contentVersion(string $diskPath): string
    {
        return substr(md5($diskPath), 0, 8);
    }
}
