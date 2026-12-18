<?php

namespace App\Services;

use App\Http\Resources\FileData;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who may see what through a public share link: finding the share, the
 * password gate, and keeping every request inside the shared tree.
 */
class PublicShareAccess
{
    public function __construct(private FileTree $tree) {}

    /**
     * The share behind a token, or a 404. Links of an account an admin
     * disabled are a 404 too, until it is enabled again.
     */
    public function find(string $token): Share
    {
        return Share::with('file')
            ->where('token', $token)
            ->whereHas('file', fn (Builder $query) => $query->whereIn(
                'user_id',
                User::query()->select('id')->whereNull('disabled_at'),
            ))
            ->firstOrFail();
    }

    /** Capability: see the shared content inline (raw, thumbnails). */
    public const READ = 'read';

    /** Capability: download the shared content. */
    public const DOWNLOAD = 'download';

    /** Capability: add files to the shared folder (upload-only links). */
    public const UPLOAD = 'upload';

    /**
     * The share behind a token for a request that needs $capability, in
     * this order: 404 when there is no such link; 403 when the link does
     * not grant the capability (an upload-only link never shows or serves
     * its folder's content, a view or download link never takes uploads,
     * a view link never offers downloads), when it has expired, and when
     * it is password protected and this visitor has not unlocked it.
     */
    public function accessible(Request $request, string $token, string $capability): Share
    {
        $share = $this->find($token);

        abort_unless($this->grants($share, $capability), 403);
        abort_if($share->isExpired(), 403);
        abort_if($share->isPasswordProtected() && ! $this->isUnlocked($request, $share), 403);

        return $share;
    }

    /** Whether the link's permission allows the capability. */
    public function grants(Share $share, string $capability): bool
    {
        return match ($capability) {
            self::READ => in_array($share->permission, ['view', 'download'], true),
            self::DOWNLOAD => $share->permission === 'download',
            self::UPLOAD => $share->permission === 'upload',
            default => false,
        };
    }

    /**
     * The folder an upload-only link receives files into: a live folder of
     * the link's owner, or a 404 (deleted, in the trash, or a file).
     */
    public function uploadFolder(Share $share): File
    {
        $root = $share->file;

        abort_if($root === null || $root->is_trashed || ! $root->isFolder(), 404);

        return $root;
    }

    /**
     * Whether this visitor unlocked the link with its CURRENT password. The
     * session keeps the password's fingerprint, not a plain flag, so a new
     * or removed password locks out everyone who unlocked the old one.
     */
    public function isUnlocked(Request $request, Share $share): bool
    {
        $expected = $share->unlockFingerprint();
        $stored = $request->session()->get($this->sessionKey($share));

        return $expected !== null && is_string($stored) && hash_equals($expected, $stored);
    }

    public function unlock(Request $request, Share $share): void
    {
        $fingerprint = $share->unlockFingerprint();

        if ($fingerprint !== null) {
            $request->session()->put($this->sessionKey($share), $fingerprint);
        }
    }

    private function sessionKey(Share $share): string
    {
        return "share_unlocked_{$share->token}";
    }

    /**
     * The item a share page request asks for: ?file= (a file to preview)
     * wins over ?folder= (a folder to list); either may name the other
     * kind, the page shows whatever the id turns out to be. No parameter
     * is the shared item itself.
     */
    public function requested(Share $share, Request $request): File
    {
        $fileId = $request->query('file');

        if ($fileId === null || $fileId === '') {
            $fileId = $request->query('folder');
        }

        return $this->resolve($share, $fileId);
    }

    /**
     * A live FILE inside the share (the shared file itself or a descendant
     * of the shared folder), for the requests that read content. A folder,
     * or anything outside the tree, is a 404.
     */
    public function resolveFile(Share $share, mixed $fileId): File
    {
        $file = $this->resolve($share, $fileId);

        abort_if($file->isFolder(), 404);

        return $file;
    }

    /**
     * Resolve the requested item: the shared item itself, or one of its live
     * descendants. Anything else (another user's file, a sibling, a
     * malformed id) is a 404.
     */
    public function resolve(Share $share, mixed $fileId): File
    {
        $root = $share->file;
        abort_if($root === null || $root->is_trashed, 404);

        if ($fileId === null || $fileId === '' || $fileId === $root->id) {
            return $root;
        }

        // Arrays (?file[]=) and malformed ids never reach the uuid column.
        abort_unless(is_string($fileId) && Str::isUuid($fileId), 404);

        $file = File::query()
            ->whereKey($fileId)
            ->where('user_id', $root->user_id)
            ->notTrashed()
            ->first();

        abort_if($file === null || ! $this->tree->isInside($file->id, $root->id), 404);

        return $file;
    }

    /**
     * Trail from the shared item (shown by name, id null) down to $current.
     *
     * @return list<array{id: string|null, name: string}>
     */
    public function breadcrumbs(Share $share, File $current): array
    {
        $root = $share->file;
        $crumbs = [['id' => null, 'name' => $root->name]];

        if ($current->id === $root->id) {
            return $crumbs;
        }

        $below = false;

        foreach ($this->tree->ancestors($current->id) as $ancestor) {
            if ($below) {
                $crumbs[] = ['id' => $ancestor->id, 'name' => $ancestor->name];
            }

            $below = $below || $ancestor->id === $root->id;
        }

        $crumbs[] = ['id' => $current->id, 'name' => $current->name];

        return $crumbs;
    }

    /**
     * Largest number of rows a public folder listing shows. A stopgap for
     * very large folders: the page says the listing is cut, and the rest
     * stays reachable through a download of the folder.
     */
    public const LISTING_CAP = 2000;

    /**
     * Live children of a shared folder, folders first, at most LISTING_CAP
     * of them.
     *
     * @return array{items: list<array<string, mixed>>, truncated: bool}
     */
    public function children(Share $share, File $folder): array
    {
        $rows = $folder->children()
            ->notTrashed()
            ->foldersFirst()
            ->limit(self::LISTING_CAP + 1)
            ->get();

        $truncated = $rows->count() > self::LISTING_CAP;

        return [
            'items' => $rows
                ->take(self::LISTING_CAP)
                ->map(fn (File $file) => $this->item($share, $file))
                ->values()
                ->all(),
            'truncated' => $truncated,
        ];
    }

    /**
     * One item as a visitor sees it: the reduced share shape plus what the
     * page needs to preview it. parent_id is relative to the share: null
     * for the shared item and for the items directly inside it, so the
     * owner's tree above the share never shows.
     *
     * @return array<string, mixed>
     */
    public function item(Share $share, File $file): array
    {
        $root = $share->file;
        $isRoot = $root !== null && $file->id === $root->id;
        $parentIsRoot = $root !== null && $file->parent_id === $root->id;

        return FileData::forShare($file) + [
            'size_raw' => $file->isFolder() ? null : (int) ($file->size ?? 0),
            'has_thumb' => $this->hasThumb($file),
            'thumb_v' => $this->thumbVersion($file),
            'parent_id' => $isRoot || $parentIsRoot ? null : $file->parent_id,
        ];
    }

    /**
     * Whether /s/{token}/thumb can answer for this file: it has a thumbnail
     * (image, video frame, PDF page), or it is an image small enough to
     * stand in for its own thumbnail. Decided from the row alone, so a
     * listing does not touch the disk once per item.
     */
    public function hasThumb(File $file): bool
    {
        if ($file->isFolder() || ! $file->disk_path) {
            return false;
        }

        if ($file->thumb_path) {
            return true;
        }

        return $file->isImage() && (int) $file->size <= File::THUMB_FALLBACK_MAX_BYTES;
    }

    /**
     * Version token for the thumbnail URL of a listing: changes with a new
     * thumbnail or new content, so a cached thumbnail is never stale.
     */
    public function thumbVersion(File $file): ?string
    {
        if ($file->thumb_path) {
            return File::thumbVersion($file->thumb_path);
        }

        return $file->disk_path ? File::contentVersion($file->disk_path) : null;
    }

    /**
     * Previous and next file of the folder a previewed file lies in, in the
     * order of the folder listing (files after folders, by name), so a
     * visitor can step through a shared folder of photos. Null when the
     * file is the shared item itself.
     *
     * @return array{previous: string|null, next: string|null, index: int, total: int}|null
     */
    public function neighbours(Share $share, File $file): ?array
    {
        $root = $share->file;

        if ($root === null || $file->id === $root->id || $file->parent_id === null) {
            return null;
        }

        $ids = File::query()
            ->where('parent_id', $file->parent_id)
            ->where('user_id', $file->user_id)
            ->where('type', 'file')
            ->notTrashed()
            ->foldersFirst()
            ->limit(self::LISTING_CAP)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $index = array_search((string) $file->id, $ids, true);

        if ($index === false) {
            return null;
        }

        return [
            'previous' => $ids[$index - 1] ?? null,
            'next' => $ids[$index + 1] ?? null,
            'index' => $index,
            'total' => count($ids),
        ];
    }
}
