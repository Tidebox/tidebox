<?php

namespace App\Http\Resources\Api;

use App\Models\File;
use App\Models\Share;
use App\Services\MediaMetadata;
use App\Support\PhotoFields;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The shape in which the mobile API sends a file or folder ("FileItem" in
 * docs/mobile-api.md): integer sizes, ISO 8601 dates in UTC with an
 * explicit offset, the change counter `rev`, and paths of the API's own
 * byte endpoints. The browser has its own shape (App\Http\Resources\FileData).
 */
final class FileItem
{
    /**
     * The columns from() reads; listings select only these. A column that
     * from() starts to read must be added here.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'id',
        'user_id',
        'parent_id',
        'name',
        'type',
        'mime_type',
        'size',
        'disk_path',
        'thumb_path',
        'sha256',
        'rev',
        'is_starred',
        'is_trashed',
        'color',
        'icon',
        'created_at',
        'updated_at',
        'modified_at',
        'taken_at',
        'trashed_at',
    ];

    /**
     * The columns, qualified with a table name for joined queries.
     *
     * @return list<string>
     */
    public static function columns(?string $table = null): array
    {
        return $table === null
            ? self::COLUMNS
            : array_map(fn (string $column) => $table.'.'.$column, self::COLUMNS);
    }

    /**
     * Select the columns and count the links that still work.
     *
     * @param  Builder<File>  $query
     * @return Builder<File>
     */
    public static function select(Builder $query, ?string $table = null): Builder
    {
        return $query
            ->select(self::columns($table))
            ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()]);
    }

    /**
     * Set shares_count (links that still work) on rows that were loaded
     * without it, with one grouped query.
     *
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection
     */
    public static function withShareCounts(Collection $files): Collection
    {
        $ids = $files->map(fn (File $file) => (string) $file->id)->unique()->values()->all();
        $counts = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = Share::query()
                ->active()
                ->whereIn('file_id', $chunk)
                ->toBase()
                ->selectRaw('file_id, count(*) as aggregate')
                ->groupBy('file_id')
                ->get();

            foreach ($rows as $row) {
                $counts[strtolower((string) $row->file_id)] = (int) $row->aggregate;
            }
        }

        foreach ($files as $file) {
            $file->setAttribute('shares_count', $counts[strtolower((string) $file->id)] ?? 0);
        }

        return $files;
    }

    /**
     * The item. A photo or video (image/* or video/*) also carries the
     * metadata fields of photo(); load its mediaMeta relation first in
     * lists (withMedia(), done by collection()), a single item loads it.
     *
     * @return array<string, mixed>
     */
    public static function from(File $file): array
    {
        return self::item($file, self::isMedia($file));
    }

    /** Whether the item is a file the media scan inspects (image/* or video/*). */
    public static function isMedia(File $file): bool
    {
        return MediaMetadata::isMedia($file->type, $file->mime_type);
    }

    /**
     * Load the media metadata of the photos and videos among the rows, in
     * one query per 1000 (rows already loaded are skipped).
     *
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection the same collection
     */
    public static function withMedia(Collection $files): Collection
    {
        $media = $files->filter(fn (mixed $file) => $file instanceof File
            && self::isMedia($file) && ! $file->relationLoaded('mediaMeta'))->values();

        foreach ($media->chunk(1000) as $chunk) {
            (new EloquentCollection($chunk->all()))->load('mediaMeta');
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(File $file, bool $media): array
    {
        $isFolder = $file->isFolder();
        $id = (string) $file->id;
        $hasContent = ! $isFolder && (string) $file->disk_path !== '';

        $data = [
            'id' => $id,
            'parent_id' => $file->parent_id === null ? null : (string) $file->parent_id,
            'name' => $file->name,
            'type' => $file->type,
            'mime_type' => $isFolder ? null : $file->mime_type,
            'size' => $isFolder ? null : (int) $file->size,
            'sha256' => $isFolder ? null : $file->sha256,
            'etag' => $isFolder ? null : $file->etag(),
            'rev' => (int) ($file->getAttribute('rev') ?? 1),
            'is_starred' => (bool) $file->is_starred,
            'is_trashed' => (bool) $file->is_trashed,
            // Folder colour and icon names (feature folder_appearance), null = default.
            'color' => $isFolder ? $file->getAttribute('color') : null,
            'icon' => $isFolder ? $file->getAttribute('icon') : null,
            'shares_count' => (int) ($file->getAttribute('shares_count') ?? 0),
            'created_at' => self::date($file->created_at),
            'updated_at' => self::date($file->updated_at),
            'modified_at' => self::date($file->modified_at ?? $file->created_at),
            'taken_at' => self::date($file->taken_at),
            'trashed_at' => self::date($file->trashed_at),
            'content_url' => $hasContent ? self::path('api.v1.files.content', $id) : null,
            'thumbnail_url' => self::thumbnailUrl($file),
            'preview_url' => $hasContent && $file->isImage()
                ? self::path('api.v1.files.preview', $id, File::contentVersion((string) $file->disk_path))
                : null,
        ];

        if ($media) {
            // Place names in the language of Accept-Language, as the photo
            // endpoints name them (PhotoFields::useRequestLocale).
            $file->loadMissing('mediaMeta');
            $data = [...$data, ...PhotoFields::of($file, PhotoFields::requestLocale(request()))];
        }

        $attributes = $file->getAttributes();

        // Attached by the listings that span folders (FilePaths::for).
        if (array_key_exists('parent_path', $attributes)) {
            $data['parent_path'] = (string) $attributes['parent_path'];
        }

        // Attached by the changes feed on request (FilePaths::ancestorIds).
        if (array_key_exists('ancestor_ids', $attributes)) {
            $data['ancestor_ids'] = array_values((array) $attributes['ancestor_ids']);
        }

        // Folder pickers (children with type=folder).
        if (array_key_exists('has_children', $attributes)) {
            $data['has_children'] = (bool) $attributes['has_children'];
        }

        // (people_sharing) An item of another account shared with this one,
        // annotated by FileAccess::annotate(): whose it is and what the user
        // may do. The owner's star and public links are not theirs to see.
        // The user's own items never carry these keys.
        if (array_key_exists('can', $attributes)) {
            $data['is_starred'] = false;
            $data['shares_count'] = 0;
            $data['owner'] = [
                'id' => (int) $file->user_id,
                'name' => (string) ($attributes['owner_name'] ?? ''),
            ];
            $data['can'] = (array) $attributes['can'];

            if (array_key_exists('permission', $attributes)) {
                $data['permission'] = $attributes['permission'];
            }

            // The item that was shared itself: its parent is the owner's
            // folder, which the user does not reach.
            if (! empty($attributes['share_root'])) {
                $data['parent_id'] = null;
            }
        }

        // GET shared: when the item was shared with the user.
        if (array_key_exists('shared_at', $attributes)) {
            $data['shared_at'] = self::date($attributes['shared_at']);
        }

        return $data;
    }

    /**
     * A photo or video of the gallery or an album: the FileItem plus the
     * metadata fields of docs/photo-metadata.md (width, height, media_kind,
     * duration, camera, exposure, gps, place). Load the mediaMeta relation
     * first (photos()).
     *
     * @return array<string, mixed>
     */
    public static function photo(File $file): array
    {
        return self::item($file, true);
    }

    /**
     * Photo items of rows, with their metadata loaded in one query.
     *
     * @param  Collection<int, File>  $files
     * @return list<array<string, mixed>>
     */
    public static function photos(Collection $files): array
    {
        $files->loadMissing('mediaMeta');

        return array_values($files->map(fn (File $file) => self::photo($file))->all());
    }

    /**
     * @param  iterable<File>  $files
     * @return list<array<string, mixed>>
     */
    public static function collection(iterable $files): array
    {
        if ($files instanceof Collection) {
            self::withMedia($files);
        }

        $items = [];

        foreach ($files as $file) {
            $items[] = self::from($file);
        }

        return $items;
    }

    /**
     * The thumbnail of a file, versioned like File::thumbUrl(): the version
     * changes with every new thumbnail. A small image without one shows its
     * own content (versioned by the content); anything else has none.
     */
    public static function thumbnailUrl(File $file): ?string
    {
        if ($file->isFolder()) {
            return null;
        }

        if ($file->thumb_path) {
            return self::path('api.v1.files.thumbnail', (string) $file->id, File::thumbVersion((string) $file->thumb_path));
        }

        if ($file->isImage() && $file->disk_path && (int) $file->size <= File::THUMB_FALLBACK_MAX_BYTES) {
            return self::path('api.v1.files.thumbnail', (string) $file->id, File::contentVersion((string) $file->disk_path));
        }

        return null;
    }

    /** ISO 8601 in UTC with an explicit offset, whole seconds: 2026-12-06T11:25:06+00:00. */
    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! $value instanceof DateTimeInterface) {
            try {
                $value = Carbon::parse((string) $value, 'UTC');
            } catch (\Throwable) {
                return null;
            }
        }

        return Carbon::instance($value)->utc()->toIso8601String();
    }

    /** A path relative to the base URL, so it works on any host name. */
    private static function path(string $route, string $id, ?string $version = null): string
    {
        $parameters = ['file' => $id];

        if ($version !== null) {
            $parameters['v'] = $version;
        }

        return route($route, $parameters, false);
    }
}
