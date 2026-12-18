<?php

namespace App\Services;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Models\File;
use App\Support\FileName;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Create folders, rename, star, trash, restore and delete for good: the
 * rules shared by the web app (Files\ManageController, Files\TrashController)
 * and the mobile API.
 */
class FileActions
{
    public function __construct(private FileTree $tree) {}

    /**
     * A new folder in $parentId (null = the root), with an optional colour
     * and icon (validated against FolderAppearance).
     *
     * @param  array{color?: string|null, icon?: string|null}  $appearance
     *
     * @throws InvalidFileName
     * @throws InvalidParent
     * @throws NameConflict when a live item already has the name
     */
    public function mkdir(int $userId, ?string $parentId, string $name, array $appearance = []): File
    {
        $name = FileName::clean($name);
        $parentId = $this->tree->resolveFolder($parentId, $userId)?->id;

        if ($this->tree->nameTaken($userId, $parentId, $name)) {
            throw new NameConflict;
        }

        return $this->tree->guarded(fn () => File::create([
            'user_id' => $userId,
            'parent_id' => $parentId,
            'name' => $name,
            'type' => 'folder',
            'color' => $appearance['color'] ?? null,
            'icon' => $appearance['icon'] ?? null,
        ]));
    }

    /**
     * Rename, star and (folders only) change the colour and icon. Only
     * these attributes can be changed here: moving an item is a separate
     * operation with its own checks. Null leaves the name or star as it is;
     * $appearance holds only the fields to change (FolderAppearance::from).
     *
     * @param  array{color?: string|null, icon?: string|null}  $appearance
     *
     * @throws InvalidFileName
     * @throws NameConflict
     * @throws InvalidArgumentException when $appearance is given for a file
     */
    public function update(File $file, ?string $name = null, ?bool $starred = null, array $appearance = []): File
    {
        $changes = [];

        // Colour and icon belong to folders only (FolderAppearance).
        if ($appearance !== [] && $file->type !== 'folder') {
            throw new InvalidArgumentException('Only a folder has a colour and an icon.');
        }

        foreach ($appearance as $field => $value) {
            if ($value !== $file->getAttribute($field)) {
                $changes[$field] = $value;
            }
        }

        if ($starred !== null && $starred !== (bool) $file->is_starred) {
            $changes['is_starred'] = $starred;
        }

        if ($name !== null) {
            $name = FileName::clean($name);

            if ($name !== $file->name) {
                // Items in the trash do not compete for names with live ones.
                if (! $file->is_trashed
                    && $this->tree->nameTaken((int) $file->user_id, $file->parent_id, $name, (string) $file->id)) {
                    throw new NameConflict;
                }

                $changes['name'] = $name;
            }
        }

        if ($changes !== []) {
            $this->tree->guarded(fn () => $file->update($changes));
        }

        return $file;
    }

    /**
     * Move items (with everything inside them) to the trash. Ids that do
     * not exist, belong to someone else or are in the trash already are
     * returned as missing.
     *
     * @param  list<string>  $ids
     * @return array{trashed: list<string>, missing: list<string>}
     */
    public function trash(int $userId, array $ids): array
    {
        $trashed = [];
        $missing = [];

        foreach ($this->normalizeIds($ids) as $id) {
            // Fetched one at a time: trashing a folder may already have
            // taken an id of the list with it.
            $file = Str::isUuid($id) ? File::query()->where('user_id', $userId)->find($id) : null;

            if ($file === null || $file->is_trashed) {
                $missing[] = $id;

                continue;
            }

            $file->trashTree();
            $trashed[] = $id;
        }

        return ['trashed' => $trashed, 'missing' => $missing];
    }

    /**
     * Take items out of the trash (see File::restoreTree()). Ids that are
     * not in the trash (any more) are returned as missing.
     *
     * @param  list<string>  $ids
     * @return array{restored: list<File>, missing: list<string>}
     */
    public function restore(int $userId, array $ids): array
    {
        $restored = [];
        $missing = [];

        foreach ($this->normalizeIds($ids) as $id) {
            $file = Str::isUuid($id) ? File::query()->where('user_id', $userId)->find($id) : null;

            if ($file === null || ! $file->is_trashed) {
                $missing[] = $id;

                continue;
            }

            $file->restoreTree();
            $restored[] = $file;
        }

        return ['restored' => $restored, 'missing' => $missing];
    }

    /**
     * Delete items in the trash for good, with their content, versions and
     * links. Only items in the trash: with $strict a live id refuses the
     * whole request before anything is deleted (409 not_in_trash), without
     * it live ids are left alone and reported as missing.
     *
     * @param  list<string>  $ids
     * @return array{deleted: list<string>, missing: list<string>}
     *
     * @throws ApiProblem 409 not_in_trash
     */
    public function deleteForever(int $userId, array $ids, bool $strict = true): array
    {
        $ids = $this->normalizeIds($ids);
        $valid = array_values(array_filter($ids, fn (string $id) => Str::isUuid($id)));

        $live = [];

        foreach (array_chunk($valid, FileTree::CHUNK) as $chunk) {
            array_push($live, ...File::query()
                ->where('user_id', $userId)
                ->whereIn('id', $chunk)
                ->notTrashed()
                ->pluck('id')
                ->map(fn ($id) => strtolower((string) $id))
                ->all());
        }

        if ($live !== [] && $strict) {
            throw new ApiProblem(409, 'not_in_trash', 'Only items in the trash can be deleted for good.', ['ids' => $live]);
        }

        $deleted = [];
        $missing = [];

        foreach ($ids as $id) {
            $file = in_array($id, $valid, true) && ! in_array($id, $live, true)
                ? File::query()->where('user_id', $userId)->trashed()->find($id)
                : null;

            if ($file === null) {
                $missing[] = $id;

                continue;
            }

            $file->forceDeleteTree();
            $deleted[] = $id;
        }

        return ['deleted' => $deleted, 'missing' => $missing];
    }

    /** Empty the trash; returns how many items deleted on their own went. */
    public function emptyTrash(int $userId): int
    {
        $roots = File::query()
            ->where('user_id', $userId)
            ->trashRoots()
            ->get();

        foreach ($roots as $file) {
            $file->forceDeleteTree();
        }

        return $roots->count();
    }

    /**
     * Lower case, without duplicates, in the order given.
     *
     * @param  array<int, mixed>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids): array
    {
        $unique = [];

        foreach ($ids as $id) {
            if (is_string($id)) {
                $unique[strtolower($id)] = true;
            }
        }

        return array_keys($unique);
    }
}
