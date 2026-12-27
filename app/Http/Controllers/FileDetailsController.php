<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\MediaFacts;
use App\Models\Share;
use App\Models\User;
use App\Services\FileTree;
use App\Services\Ml\MlTexts;
use App\Services\Sharing\FileAccess;
use App\Services\Sharing\FileGrants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Everything the details side panel of the files page shows about one item
 * (path, dates, size, checksum, public links, versions), and the totals of
 * a multiple selection. Both answer JSON and only read.
 *
 * The number of queries does not grow with the tree: the location is two
 * queries (one recursive walk up, one for the names), the content of a
 * folder one recursive aggregate, links and versions one query each.
 */
class FileDetailsController extends Controller
{
    /** Newest versions listed in the panel (the totals cover all of them). */
    public const VERSIONS_SHOWN = 20;

    /** Newest public links listed in the panel (the count covers all). */
    public const SHARES_SHOWN = 50;

    public function __construct(private readonly FileTree $tree) {}

    /**
     * Resolved per call: the service keeps what it read for one request,
     * and a controller instance can outlive a request.
     */
    private function access(): FileAccess
    {
        return app(FileAccess::class);
    }

    /**
     * GET /files/{file}/details
     *
     * Fields of every item, then per type: versions, versions_count,
     * versions_size and versions_keep for a file (null for a folder);
     * folder_stats {files, folders, bytes} for a folder (null for a file),
     * counted over the live content at any depth.
     *
     * For an item another account shared with the user: the path starts
     * at the topmost shared folder, there are no public links or people,
     * and `shared` says whose it is and what the user may do.
     */
    public function show(Request $request, File $file, MlTexts $texts, FileGrants $grants): JsonResponse
    {
        $this->authorize('view', $file);

        /** @var User $user */
        $user = $request->user();
        $own = (int) $file->user_id === (int) $user->id;
        $isFolder = $file->isFolder();

        return response()->json([
            'id' => $file->id,
            'parent_id' => $file->parent_id,
            'name' => $file->name,
            'type' => $file->type,
            'mime_type' => $file->mime_type,
            'size' => $isFolder ? null : (int) $file->size,
            'is_image' => $file->isImage(),
            'thumb_url' => $file->thumbUrl(),
            'created_at' => $file->created_at?->toISOString(),
            'updated_at' => $file->updated_at?->toISOString(),
            // When the content last changed; folders and rows written before
            // the column existed fall back to their creation date.
            'modified_at' => ($file->modified_at ?? $file->created_at)?->toISOString(),
            'taken_at' => $file->taken_at?->toISOString(),
            'sha256' => $isFolder ? null : $file->sha256,
            'is_starred' => $own && (bool) $file->is_starred,
            'color' => $file->type === 'folder' ? $file->getAttribute('color') : null,
            'icon' => $file->type === 'folder' ? $file->getAttribute('icon') : null,
            'is_trashed' => (bool) $file->is_trashed,
            'trashed_at' => $file->trashed_at?->toISOString(),
            'path' => $own ? $this->path($file) : $this->access()->pathFromRoot($user, $file),
            ...($own ? $this->shares($file) : ['shares' => [], 'shares_count' => 0]),
            // The people the owner shared the item with.
            'people' => $own ? $grants->list($file) : [],
            'shared' => $own ? null : [
                'owner_name' => $this->access()->ownerName((int) $file->user_id),
                'permission' => $this->access()->permission($user, $file),
                'can' => $this->access()->capabilities($user, $file),
            ],
            // Earlier contents only for those who may restore them.
            ...($isFolder || ! $user->can('update', $file) ? $this->noVersions() : $this->versions($file)),
            'folder_stats' => $isFolder ? $this->tree->subtreeStats($file) : null,
            // Text the ML service read in the picture (task "ocr"), null
            // when there is none or the owner switched the task off.
            'picture_text' => $own && $file->isImage() ? $texts->of($file) : null,
            'description' => $own ? $this->describedAs($file) : null,
        ]);
    }

    /**
     * GET /files/{file}/description: what another service had written about
     * a photo (docs/import.md), for the photo viewer. Only for its owner.
     */
    public function description(Request $request, File $file): JsonResponse
    {
        $this->authorize('view', $file);

        return response()->json([
            'description' => (int) $file->user_id === (int) $request->user()->id ? $this->describedAs($file) : null,
        ]);
    }

    private function describedAs(File $file): ?string
    {
        return $file->isFolder() ? null : MediaFacts::of($file)?->description;
    }

    /**
     * POST /files/details/summary  {ids: [uuid, ...]}
     *
     * What a selection holds: {count, files, folders, bytes}. The selected
     * items count themselves and, for folders, their live content at any
     * depth. An item that lies inside another selected folder (possible in
     * search results) is counted once. Ids that are not the user's, are in
     * the trash or do not exist are left out; `count` says how many were
     * found.
     *
     * Up to FileTree::CHUNK ids are summed in one recursive query. Larger
     * selections are summed per chunk; only there could an item that is
     * also inside a selected folder of another chunk be counted twice.
     */
    public function summary(Request $request): JsonResponse
    {
        $max = max(FileTree::CHUNK, (int) config('tidebox.listing_max'));

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.$max],
            'ids.*' => ['required', 'string', 'uuid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $ids = array_values(array_unique(array_map(
            static fn (string $id): string => strtolower($id),
            $data['ids'],
        )));

        // The user's own items as before; items of folders shared with the
        // user (a shared listing, search results) summed per owner once
        // each was checked.
        $own = File::query()->where('user_id', $userId)->whereIn('id', $ids)->pluck('id')
            ->map(fn ($id) => strtolower((string) $id))->all();
        $byOwner = [$userId => $own];
        $foreign = array_values(array_diff($ids, $own));

        if ($foreign !== []) {
            foreach ($this->access()->visible($user, $foreign) as $file) {
                $byOwner[(int) $file->user_id][] = strtolower((string) $file->id);
            }
        }

        $totals = ['count' => 0, 'files' => 0, 'folders' => 0, 'bytes' => 0];

        foreach ($byOwner as $ownerId => $ownerIds) {
            foreach (array_chunk($ownerIds, FileTree::CHUNK) as $chunk) {
                $row = $this->sumChunk($ownerId, $chunk);

                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + (int) ($row->{$key} ?? 0);
                }
            }
        }

        return response()->json($totals);
    }

    /**
     * Folders from the root down to the direct parent of the item.
     *
     * @return list<array{id: string, name: string}>
     */
    private function path(File $file): array
    {
        if ($file->parent_id === null) {
            return [];
        }

        return $this->tree->ancestors((string) $file->id)
            ->map(fn (File $ancestor): array => [
                'id' => (string) $ancestor->id,
                'name' => (string) $ancestor->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{shares: list<array<string, mixed>>, shares_count: int}
     */
    private function shares(File $file): array
    {
        $shares = $file->shares()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $rows = $shares
            ->take(self::SHARES_SHOWN)
            ->map(fn (Share $share): array => [
                'id' => $share->id,
                'url' => $share->publicUrl(),
                'permission' => $share->permission,
                'has_password' => $share->isPasswordProtected(),
                'expires_at' => $share->expires_at?->toISOString(),
                'is_expired' => $share->isExpired(),
                'access_count' => (int) $share->access_count,
                'created_at' => $share->created_at?->toISOString(),
            ])
            ->values()
            ->all();

        return ['shares' => $rows, 'shares_count' => $shares->count()];
    }

    /**
     * @return array<string, mixed>
     */
    private function versions(File $file): array
    {
        $totals = FileVersion::query()
            ->where('file_id', $file->getKey())
            ->toBase()
            ->selectRaw('count(*) as aggregate_count, coalesce(sum(size), 0) as aggregate_size')
            ->first();

        $versions = $file->versions()
            ->limit(self::VERSIONS_SHOWN)
            ->get(['id', 'file_id', 'version', 'size', 'modified_at', 'created_at'])
            ->map(fn (FileVersion $version): array => [
                'id' => $version->id,
                'version' => (int) $version->version,
                'size' => (int) $version->size,
                'created_at' => $version->created_at?->toISOString(),
                'modified_at' => ($version->modified_at ?? $version->created_at)?->toISOString(),
            ])
            ->values()
            ->all();

        return [
            'versions' => $versions,
            'versions_count' => (int) ($totals->aggregate_count ?? 0),
            'versions_size' => (int) ($totals->aggregate_size ?? 0),
            'versions_keep' => max(0, (int) config('tidebox.versions_keep')),
        ];
    }

    /**
     * @return array<string, null>
     */
    private function noVersions(): array
    {
        return [
            'versions' => null,
            'versions_count' => null,
            'versions_size' => null,
            'versions_keep' => null,
        ];
    }

    /**
     * One recursive aggregate over the selected rows and everything below
     * them, plus a count of the selected rows that were found. UNION drops rows already reached, so nested selections and a
     * corrupted parent cycle are counted once and terminate.
     *
     * @param  list<string>  $ids
     */
    private function sumChunk(int $userId, array $ids): object
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $sql = <<<SQL
            WITH RECURSIVE tree (id) AS (
                SELECT id FROM files WHERE user_id = ? AND NOT is_trashed AND id IN ({$placeholders})
                UNION
                SELECT f.id
                FROM files f
                JOIN tree t ON f.parent_id = t.id
                WHERE f.user_id = ? AND NOT f.is_trashed
            )
            SELECT
                COALESCE(SUM(CASE WHEN f.type = 'file' THEN 1 ELSE 0 END), 0) AS files,
                COALESCE(SUM(CASE WHEN f.type = 'folder' THEN 1 ELSE 0 END), 0) AS folders,
                COALESCE(SUM(CASE WHEN f.type = 'file' THEN COALESCE(f.size, 0) ELSE 0 END), 0) AS bytes
            FROM files f
            JOIN tree t ON f.id = t.id
            SQL;

        $row = DB::selectOne($sql, [$userId, ...$ids, $userId]);

        $found = File::query()
            ->where('user_id', $userId)
            ->notTrashed()
            ->whereIn('id', $ids)
            ->count();

        return (object) [
            'count' => $found,
            'files' => (int) ($row->files ?? 0),
            'folders' => (int) ($row->folders ?? 0),
            'bytes' => (int) ($row->bytes ?? 0),
        ];
    }
}
