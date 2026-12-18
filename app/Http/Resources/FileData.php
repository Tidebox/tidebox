<?php

namespace App\Http\Resources;

use App\Models\File;
use App\Services\FileTree;

/**
 * The one shape in which a file or folder is sent to the owner's browser
 * (listings, upload and save responses).
 */
final class FileData
{
    /**
     * @return array<string, mixed>
     */
    public static function from(File $file): array
    {
        $data = [
            'id' => $file->id,
            'parent_id' => $file->parent_id,
            'name' => $file->name,
            'type' => $file->type,
            'mime_type' => $file->mime_type,
            'size' => $file->formattedSize(),
            'size_raw' => $file->size,
            'is_starred' => $file->is_starred,
            // A folder's colour and icon (FolderAppearance), null = default.
            'color' => $file->getAttribute('color'),
            'icon' => $file->getAttribute('icon'),
            'is_image' => $file->isImage(),
            'thumb_url' => $file->thumbUrl(),
            'sha256' => $file->sha256,
            'etag' => $file->etag(),
            // Only present when the query asked for it (withCount).
            'shares_count' => (int) ($file->getAttribute('shares_count') ?? 0),
            'created_at' => $file->created_at?->toISOString(),
            'updated_at' => $file->updated_at?->toISOString(),
            // When the content last changed; folders and rows written before
            // the column existed fall back to their creation date.
            'modified_at' => ($file->modified_at ?? $file->created_at)?->toISOString(),
            'taken_at' => $file->taken_at?->toISOString(),
            'trashed_at' => $file->trashed_at?->toISOString(),
        ];

        // Location of the item ("Documents / Invoices"), attached by the
        // views that list items from several folders.
        if (array_key_exists('parent_path', $file->getAttributes())) {
            $data['parent_path'] = $file->getAttribute('parent_path');
        }

        // Grid extras (App\Support\ListingExtras), attached by the views
        // that render the grid: items inside a folder, length of a video.
        if (array_key_exists('child_count', $file->getAttributes())) {
            $data['child_count'] = (int) $file->getAttribute('child_count');
        }

        if (array_key_exists('duration', $file->getAttributes())) {
            $duration = $file->getAttribute('duration');
            $data['duration'] = $duration === null ? null : (float) $duration;
        }

        // Items of another account shared with the viewer
        // (App\Services\Sharing\FileAccess::annotate): what the browser may
        // offer, and whose they are. Absent on the viewer's own items.
        if (array_key_exists('can', $file->getAttributes())) {
            $data['can'] = $file->getAttribute('can');
            $data['owner_name'] = (string) $file->getAttribute('owner_name');
            // The star is the owner's own list.
            $data['is_starred'] = false;
        }

        // The grant itself, on the "Shared with me" list.
        if (array_key_exists('grant', $file->getAttributes())) {
            $data['grant'] = $file->getAttribute('grant');
        }

        // People the owner shared the item with (listings of the owner).
        if (array_key_exists('grants_count', $file->getAttributes())) {
            $data['grants_count'] = (int) $file->getAttribute('grants_count');
        }

        return $data;
    }

    /**
     * @param  iterable<File>  $files
     * @return list<array<string, mixed>>
     */
    public static function collection(iterable $files): array
    {
        $items = [];

        foreach ($files as $file) {
            $items[] = self::from($file);
        }

        return $items;
    }

    /**
     * The reduced shape shown to visitors of a public share: nothing about
     * the owner's tree, hashes or dates.
     *
     * @return array<string, mixed>
     */
    public static function forShare(File $file): array
    {
        return [
            'id' => $file->id,
            'name' => $file->name,
            'type' => $file->type,
            'mime_type' => $file->mime_type,
            'size' => $file->formattedSize(),
            'is_image' => $file->isImage(),
        ];
    }

    /**
     * Trail from the root to the given folder. The root entry carries a
     * translation key instead of text: {id: null, key: 'files.myFiles'}.
     *
     * @return list<array<string, mixed>>
     */
    public static function breadcrumbs(?File $folder): array
    {
        $crumbs = [self::rootCrumb('files.myFiles')];

        if ($folder === null) {
            return $crumbs;
        }

        foreach (app(FileTree::class)->ancestors($folder->id) as $ancestor) {
            $crumbs[] = ['id' => $ancestor->id, 'name' => $ancestor->name];
        }

        $crumbs[] = ['id' => $folder->id, 'name' => $folder->name];

        return $crumbs;
    }

    /**
     * A breadcrumb the client translates: key is a vue-i18n key, params its
     * interpolation values.
     *
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     */
    public static function rootCrumb(string $key, array $params = []): array
    {
        return $params === []
            ? ['id' => null, 'key' => $key]
            : ['id' => null, 'key' => $key, 'params' => $params];
    }
}
