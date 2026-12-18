<?php

namespace App\Support;

use App\Models\File;
use Illuminate\Support\Collection;

/**
 * Where items live, for listings that span folders (search, starred,
 * trash): sets the attribute parent_path on each item to the names of its
 * folders, root first, joined with " / " ("Documents / Invoices / 2024").
 * An item at the root gets ''.
 *
 * Ancestors are resolved level by level for the whole result set: one
 * query per tree depth, whatever the number of items.
 */
final class FilePaths
{
    public const SEPARATOR = ' / ';

    /** Deepest chain followed; a deeper or cyclic chain is cut there. */
    private const MAX_DEPTH = 256;

    /** Ids per query, well under the bind-parameter limits of every driver. */
    private const CHUNK = 1000;

    /**
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection the same collection, its items with parent_path set
     */
    public static function for(Collection $files): Collection
    {
        $items = $files;

        if ($items->isEmpty()) {
            return $files;
        }

        $folders = self::loadFolders($items);

        /** @var array<string, string> $paths memo: folder id => its full path */
        $paths = [];

        foreach ($items as $item) {
            $parentId = $item->parent_id === null ? null : (string) $item->parent_id;

            $item->setAttribute('parent_path', $parentId === null ? '' : self::pathOf($parentId, $folders, $paths));
        }

        return $files;
    }

    /**
     * Sets the attribute ancestor_ids on each item: the ids of its folders,
     * root first, direct parent last ([] at the root). Same level walk as
     * for(): one query per tree depth for the whole set.
     *
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection
     */
    public static function ancestorIds(Collection $files): Collection
    {
        if ($files->isEmpty()) {
            return $files;
        }

        $folders = self::loadFolders($files);

        foreach ($files as $file) {
            $file->setAttribute('ancestor_ids', self::chainOf($file->parent_id === null ? null : (string) $file->parent_id, $folders));
        }

        return $files;
    }

    /**
     * The path of one folder by id ('' for null, the root), for a single
     * lookup such as the backup folder of a device.
     */
    public static function ofFolder(?string $folderId): string
    {
        if ($folderId === null) {
            return '';
        }

        $folder = File::query()->find($folderId, ['id', 'user_id', 'parent_id', 'name']);

        if ($folder === null) {
            return '';
        }

        self::for(new Collection([$folder]));

        $parent = (string) $folder->getAttribute('parent_path');

        return $parent === '' ? (string) $folder->name : $parent.self::SEPARATOR.$folder->name;
    }

    /**
     * Every ancestor folder of the items (id => name, parent_id), level by
     * level: one query per depth.
     *
     * @param  Collection<int, File>  $items
     * @return array<string, array{name: string, parent_id: string|null}>
     */
    private static function loadFolders(Collection $items): array
    {
        $userIds = $items->pluck('user_id')->filter()->unique()->values()->all();

        /** @var array<string, array{name: string, parent_id: string|null}> $folders */
        $folders = [];
        $pending = $items->pluck('parent_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        for ($depth = 0; $pending !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $next = [];

            foreach (array_chunk($pending, self::CHUNK) as $chunk) {
                $rows = File::query()
                    ->whereIn('id', $chunk)
                    ->when($userIds !== [], fn ($query) => $query->whereIn('user_id', $userIds))
                    ->toBase()
                    ->get(['id', 'parent_id', 'name']);

                foreach ($rows as $row) {
                    $id = (string) $row->id;
                    $parentId = $row->parent_id === null ? null : (string) $row->parent_id;

                    $folders[$id] = ['name' => (string) $row->name, 'parent_id' => $parentId];

                    if ($parentId !== null && ! isset($folders[$parentId])) {
                        $next[$parentId] = true;
                    }
                }
            }

            $pending = array_values(array_diff(array_keys($next), array_keys($folders)));
        }

        return $folders;
    }

    /**
     * Ids from the root down to $id (included); a missing ancestor or a
     * cycle ends the walk.
     *
     * @param  array<string, array{name: string, parent_id: string|null}>  $folders
     * @return list<string>
     */
    private static function chainOf(?string $id, array $folders): array
    {
        $chain = [];
        $seen = [];

        while ($id !== null && isset($folders[$id]) && ! isset($seen[$id]) && count($chain) < self::MAX_DEPTH) {
            $seen[$id] = true;
            $chain[] = $id;
            $id = $folders[$id]['parent_id'];
        }

        return array_reverse($chain);
    }

    /**
     * Full path of a folder ("A / B / C" for C), from the rows loaded above.
     * A missing ancestor ends the walk there; a cycle is cut at the first
     * repeated folder.
     *
     * @param  array<string, array{name: string, parent_id: string|null}>  $folders
     * @param  array<string, string>  $paths
     */
    private static function pathOf(string $id, array $folders, array &$paths): string
    {
        if (isset($paths[$id])) {
            return $paths[$id];
        }

        $chain = [];
        $seen = [];
        $current = $id;
        $prefix = null;

        while ($current !== null && isset($folders[$current]) && ! isset($seen[$current]) && count($chain) < self::MAX_DEPTH) {
            if (isset($paths[$current])) {
                $prefix = $paths[$current];

                break;
            }

            $seen[$current] = true;
            $chain[] = $current;
            $current = $folders[$current]['parent_id'];
        }

        // Build from the top down so that every folder on the way is memoised.
        $path = $prefix;

        foreach (array_reverse($chain) as $folderId) {
            $name = $folders[$folderId]['name'];
            $path = $path === null || $path === '' ? $name : $path.self::SEPARATOR.$name;
            $paths[$folderId] = $path;
        }

        return $paths[$id] ?? '';
    }
}
