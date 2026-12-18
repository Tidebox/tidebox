<?php

namespace App\Services\Sharing;

use App\Exceptions\Files\InvalidParent;
use App\Models\File;
use App\Models\FileGrant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may do what with a file or folder of another account (people
 * sharing, App\Models\FileGrant). The one place that answers it, for the
 * web app (FilePolicy and the controllers ask here) and the mobile API
 * (App\Http\Controllers\Api\V1\ApiController, feature people_sharing).
 * WebDAV never does: it stays limited to the account's own files.
 *
 * The effective permission of an account on an item:
 *
 *   owner  the item is the account's own (files.user_id)
 *   edit   a grant "edit" on the item or on a folder above it
 *   view   a grant "view" there (and no "edit")
 *   null   nothing: the item, or a folder above it, is in the owner's
 *          trash, either account is disabled or being deleted, or no
 *          grant covers it
 *
 * Nested grants: when a folder and a folder inside it are both shared
 * with the same account, the higher of the two wins below the inner one
 * ("view" on a folder does not narrow an "edit" given on a folder above
 * it). Renaming, moving and deleting need "edit" from a folder strictly
 * above the item: the root of a share stays as the owner made it.
 *
 * Grants live as long as their item: moving an item to the trash hides
 * it from everyone it is shared with, and restoring it from the trash
 * restores its grants as they were (they are deleted only with the item,
 * or when the owner or the person removes them).
 *
 * Ancestors are read with one recursive query for any number of items
 * (a whole listing at once) and the grants with one more; both are kept
 * for the rest of the request (the service is scoped).
 */
final class FileAccess
{
    public const OWNER = 'owner';

    public const EDIT = 'edit';

    public const VIEW = 'view';

    /** Ids per query, well under the bind-parameter limits of every driver. */
    private const CHUNK = 500;

    /** Deepest chain followed; a deeper or cyclic chain is cut there. */
    private const MAX_DEPTH = 256;

    /**
     * Rows seen so far: id (lower case) => parent, owner, name, trashed.
     *
     * @var array<string, array{parent: string|null, user: int, name: string, trashed: bool}>
     */
    private array $nodes = [];

    /**
     * Grants per grantee: user id => file id => grant (permission, id,
     * created_at), null for "looked up, none".
     *
     * @var array<int, array<string, array{permission: string, id: string, created_at: string|null}|null>>
     */
    private array $grants = [];

    /** @var array<int, bool> account id => active (not disabled, not being deleted) */
    private array $active = [];

    /** @var array<int, string> account id => name */
    private array $names = [];

    /** Forget what was read (a long-running process between two steps). */
    public function forget(): void
    {
        $this->nodes = [];
        $this->grants = [];
        $this->active = [];
        $this->names = [];
    }

    /** The effective permission (see the class comment). */
    public function permission(User $user, File $file): ?string
    {
        return $this->resolve($user, $file)['permission'];
    }

    /**
     * Whether $user may do $ability with $file:
     *
     *   view     open, preview, download, copy out, see details and versions
     *   edit     change the content, restore a version, add items inside
     *   manage   rename, move inside the shared tree, move to the trash
     *   share    public links, people, delete versions, star: owner only
     */
    public function allows(User $user, File $file, string $ability): bool
    {
        $access = $this->resolve($user, $file);

        return match ($ability) {
            'view' => $access['permission'] !== null,
            'edit' => in_array($access['permission'], [self::OWNER, self::EDIT], true),
            'manage' => $access['permission'] === self::OWNER || $access['inherited'] === self::EDIT,
            default => $access['permission'] === self::OWNER,
        };
    }

    /**
     * What the browser may offer for an item the user does not own; null
     * for the user's own items (everything). All false when the user does
     * not reach the item at all: check permission() for that.
     *
     * @return array{edit: bool, rename: bool, delete: bool, move: bool, share: bool}|null
     */
    public function capabilities(User $user, File $file): ?array
    {
        $access = $this->resolve($user, $file);

        if ($access['permission'] === self::OWNER) {
            return null;
        }

        $edit = $access['permission'] === self::EDIT;
        $manage = $access['inherited'] === self::EDIT;

        return [
            'edit' => $edit,
            'rename' => $manage,
            'delete' => $manage,
            'move' => $manage,
            'share' => false,
        ];
    }

    /**
     * The effective permission, the one inherited from the folders above
     * (without the item's own grant) and the id of the topmost item of
     * the path that is shared with the user (the root they see).
     *
     * @return array{permission: string|null, inherited: string|null, root: string|null}
     */
    public function resolve(User $user, File $file): array
    {
        $none = ['permission' => null, 'inherited' => null, 'root' => null];
        $ownerId = (int) $file->user_id;

        if ($ownerId === (int) $user->getKey()) {
            return ['permission' => self::OWNER, 'inherited' => self::OWNER, 'root' => null];
        }

        if ($file->is_trashed || ! $this->isActive($user) || ! $this->isActiveId($ownerId)) {
            return $none;
        }

        $this->remember($file);
        $this->loadChains([(string) $file->parent_id]);

        $chain = $this->chainUp(strtolower((string) $file->id));

        if ($chain === null) {
            return $none;
        }

        $this->loadGrants($user, $chain);

        $grants = $this->grants[(int) $user->getKey()] ?? [];
        $inherited = null;
        $root = null;

        // From the top of the owner's tree down to the item's parent.
        foreach (array_reverse(array_slice($chain, 1)) as $id) {
            $grant = $grants[$id] ?? null;

            if ($grant !== null) {
                $root ??= $id;
                $inherited = self::higher($inherited, $grant['permission']);
            }
        }

        $own = $grants[$chain[0]] ?? null;
        $permission = self::higher($inherited, $own['permission'] ?? null);

        if ($own !== null) {
            $root ??= $chain[0];
        }

        return $permission === null
            ? $none
            : ['permission' => $permission, 'inherited' => $inherited, 'root' => $root];
    }

    /**
     * Read the access to many items at once (a listing, search results):
     * one recursive query for every ancestor, one for the grants. Later
     * calls of resolve() for these items cost nothing.
     *
     * @param  iterable<File>  $files
     */
    public function prime(User $user, iterable $files): void
    {
        $userId = (int) $user->getKey();
        $parents = [];
        $ids = [];

        foreach ($files as $file) {
            if ((int) $file->user_id === $userId) {
                continue;
            }

            $this->remember($file);
            $ids[] = strtolower((string) $file->id);

            if ($file->parent_id !== null) {
                $parents[] = (string) $file->parent_id;
            }
        }

        if ($ids === []) {
            return;
        }

        $this->loadChains($parents);

        $all = [];

        foreach ($ids as $id) {
            foreach ($this->chainUp($id) ?? [] as $node) {
                $all[$node] = true;
            }
        }

        $this->loadGrants($user, array_keys($all));
    }

    /**
     * Sets, on every item the user does not own, the attributes the
     * browser reads (App\Http\Resources\FileData): `can` (capabilities)
     * and `owner_name`. Items nobody gave the user are dropped.
     *
     * @template TCollection of Collection<int, File>
     *
     * @param  TCollection  $files
     * @return TCollection
     */
    public function annotate(User $user, Collection $files): Collection
    {
        $this->prime($user, $files);

        return $files->filter(function (File $file) use ($user): bool {
            if ((int) $file->user_id === (int) $user->getKey()) {
                return true;
            }

            $can = $this->capabilities($user, $file);

            if ($can === null || $this->permission($user, $file) === null) {
                return false;
            }

            $file->setAttribute('can', $can);
            $file->setAttribute('owner_name', $this->ownerName((int) $file->user_id));

            return true;
        })->values();
    }

    /**
     * The folders from the root the user sees (the topmost shared item of
     * the path) down to the parent of $file, root first. Empty for the
     * root itself and for items the user does not reach.
     *
     * @return list<array{id: string, name: string}>
     */
    public function pathFromRoot(User $user, File $file): array
    {
        $root = $this->resolve($user, $file)['root'];
        $chain = $this->chainUp(strtolower((string) $file->id)) ?? [];
        $path = [];

        foreach (array_slice($chain, 1) as $id) {
            $path[] = ['id' => $id, 'name' => $this->nodes[$id]['name']];

            if ($id === $root) {
                break;
            }
        }

        // The root was not above the item: it is the item itself.
        if ($root === null || $path === [] || end($path)['id'] !== $root) {
            return [];
        }

        return array_reverse($path);
    }

    /**
     * The account the user writes as when adding to this folder (null =
     * their own root): themselves for their own folders, the owner for a
     * folder shared with them for editing.
     *
     * @throws InvalidParent when it is not a live folder the user may add to
     */
    public function writableFolderOwner(User $user, ?string $folderId): int
    {
        return $this->folderOwner($user, $folderId, 'edit');
    }

    /**
     * Like writableFolderOwner(), for reading the folder's content.
     *
     * @throws InvalidParent
     */
    public function readableFolderOwner(User $user, ?string $folderId): int
    {
        return $this->folderOwner($user, $folderId, 'view');
    }

    /**
     * The live items among $ids that the user may see, in no particular
     * order, each annotated (see annotate()).
     *
     * @param  list<string>  $ids
     * @return Collection<int, File>
     */
    public function visible(User $user, array $ids, ?callable $scope = null): Collection
    {
        $ids = array_values(array_filter(array_unique(array_map(
            static fn ($id): string => strtolower((string) $id),
            $ids,
        )), static fn (string $id): bool => Str::isUuid($id)));

        $files = new Collection;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $files = $files->merge(
                File::query()
                    ->whereIn('id', $chunk)
                    ->notTrashed()
                    ->when($scope !== null, $scope)
                    ->get(),
            );
        }

        return $this->annotate($user, $files);
    }

    /** Display name of an account (the owner of shared items). */
    public function ownerName(int $userId): string
    {
        if (! isset($this->names[$userId])) {
            $this->names[$userId] = (string) (User::query()->whereKey($userId)->value('name') ?? '');
        }

        return $this->names[$userId];
    }

    /**
     * SQL that lists the ids of every live item inside the trees shared
     * with an account (the shared items themselves included), for an
     * "id IN (...)" condition. Owners that are disabled or being deleted
     * share nothing; a folder in the trash takes its content with it.
     *
     * @return array{0: string, 1: list<int>}
     */
    public static function sharedTreeSql(int $granteeId): array
    {
        $sql = <<<'SQL'
            WITH RECURSIVE shared_tree (id, user_id) AS (
                SELECT f.id, f.user_id
                FROM file_grants g
                JOIN files f ON f.id = g.file_id AND f.user_id = g.owner_id
                JOIN users o ON o.id = g.owner_id
                WHERE g.grantee_id = ?
                    AND NOT f.is_trashed
                    AND o.disabled_at IS NULL
                    AND o.deleting_at IS NULL
                UNION
                SELECT c.id, c.user_id
                FROM files c
                JOIN shared_tree t ON c.parent_id = t.id AND c.user_id = t.user_id
                WHERE NOT c.is_trashed
            )
            SELECT id FROM shared_tree
            SQL;

        return [$sql, [$granteeId]];
    }

    /** The higher of two permissions (edit over view; null is none). */
    public static function higher(?string $a, ?string $b): ?string
    {
        if ($a === self::OWNER || $b === self::OWNER) {
            return self::OWNER;
        }

        if ($a === self::EDIT || $b === self::EDIT) {
            return self::EDIT;
        }

        return $a ?? $b;
    }

    /**
     * @throws InvalidParent
     */
    private function folderOwner(User $user, ?string $folderId, string $ability): int
    {
        if ($folderId === null || $folderId === '') {
            return (int) $user->getKey();
        }

        if (! Str::isUuid($folderId)) {
            throw new InvalidParent;
        }

        $folder = File::query()
            ->whereKey(strtolower($folderId))
            ->where('type', 'folder')
            ->notTrashed()
            ->first();

        if ($folder === null || ! $this->allows($user, $folder, $ability)) {
            throw new InvalidParent;
        }

        return (int) $folder->user_id;
    }

    private function isActive(User $user): bool
    {
        return ! $user->isDisabled() && ! $user->isBeingDeleted();
    }

    private function isActiveId(int $userId): bool
    {
        if (! isset($this->active[$userId])) {
            $this->active[$userId] = User::query()
                ->whereKey($userId)
                ->whereNull('disabled_at')
                ->whereNull('deleting_at')
                ->exists();
        }

        return $this->active[$userId];
    }

    private function remember(File $file): void
    {
        $this->nodes[strtolower((string) $file->id)] = [
            'parent' => $file->parent_id === null ? null : strtolower((string) $file->parent_id),
            'user' => (int) $file->user_id,
            'name' => (string) $file->name,
            'trashed' => (bool) $file->is_trashed,
        ];
    }

    /**
     * Ids from the item up to the top of the owner's tree, the item first.
     * Null when a node on the way is in the trash or could not be read.
     *
     * @return list<string>|null
     */
    private function chainUp(string $id): ?array
    {
        $chain = [];
        $seen = [];
        $current = $id;
        $owner = $this->nodes[$id]['user'] ?? null;

        while ($current !== null) {
            $node = $this->nodes[$current] ?? null;

            // A parent of another account would be a corrupted tree: never
            // let a grant on someone else's folder reach this item.
            if ($node === null || $node['trashed'] || $node['user'] !== $owner || isset($seen[$current]) || count($chain) >= self::MAX_DEPTH) {
                return null;
            }

            $seen[$current] = true;
            $chain[] = $current;
            $current = $node['parent'];
        }

        return $chain;
    }

    /**
     * Read the rows of these folders and of every folder above them that
     * are not known yet: one recursive query per CHUNK starting points.
     * The walk stays inside one owner's rows, and UNION drops rows already
     * seen, so it ends on a corrupted parent cycle too.
     *
     * @param  list<string>  $ids
     */
    private function loadChains(array $ids): void
    {
        $pending = [];

        foreach ($ids as $id) {
            $id = strtolower($id);

            if ($id !== '' && ! isset($this->nodes[$id]) && Str::isUuid($id)) {
                $pending[$id] = true;
            }
        }

        foreach (array_chunk(array_keys($pending), self::CHUNK) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

            $rows = DB::select(<<<SQL
                WITH RECURSIVE chain (id, parent_id, user_id, name, is_trashed) AS (
                    SELECT id, parent_id, user_id, name, is_trashed FROM files WHERE id IN ({$placeholders})
                    UNION
                    SELECT f.id, f.parent_id, f.user_id, f.name, f.is_trashed
                    FROM files f
                    JOIN chain c ON f.id = c.parent_id AND f.user_id = c.user_id
                )
                SELECT id, parent_id, user_id, name, is_trashed FROM chain
                SQL, $chunk);

            foreach ($rows as $row) {
                $this->nodes[strtolower((string) $row->id)] = [
                    'parent' => $row->parent_id === null ? null : strtolower((string) $row->parent_id),
                    'user' => (int) $row->user_id,
                    'name' => (string) $row->name,
                    'trashed' => (bool) $row->is_trashed,
                ];
            }
        }
    }

    /**
     * @param  list<string>  $ids
     */
    private function loadGrants(User $user, array $ids): void
    {
        $userId = (int) $user->getKey();
        $known = $this->grants[$userId] ?? [];
        $missing = array_values(array_filter($ids, static fn (string $id): bool => ! array_key_exists($id, $known)));

        foreach (array_chunk($missing, self::CHUNK) as $chunk) {
            foreach ($chunk as $id) {
                $known[$id] = null;
            }

            $rows = FileGrant::query()
                ->where('grantee_id', $userId)
                ->whereIn('file_id', $chunk)
                ->get(['id', 'file_id', 'owner_id', 'permission', 'created_at']);

            foreach ($rows as $row) {
                $fileId = strtolower((string) $row->file_id);

                // A grant only counts on its owner's own rows.
                if (($this->nodes[$fileId]['user'] ?? null) !== (int) $row->owner_id) {
                    continue;
                }

                $known[$fileId] = [
                    'permission' => $row->permission === FileGrant::EDIT ? self::EDIT : self::VIEW,
                    'id' => (string) $row->id,
                    'created_at' => $row->created_at?->toISOString(),
                ];
            }
        }

        $this->grants[$userId] = $known;
    }
}
