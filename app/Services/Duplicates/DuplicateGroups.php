<?php

namespace App\Services\Duplicates;

use App\Models\File;
use App\Models\Share;
use App\Support\FilePaths;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The groups of the duplicate finder with their members, ready to show:
 * each member with its folder, measured quality (PhotoQuality) and public
 * links, and the copy to keep with the reasons (KeepAdvisor). Used by the
 * Duplicates page and by the mobile API (bursts, docs/mobile-api.md).
 */
class DuplicateGroups
{
    /**
     * Copies listed per group. A group with more (the same small icon
     * copied thousands of times) shows the first ones and says how many
     * there are; resolving it again handles the rest.
     */
    public const MEMBERS_MAX = 200;

    /** Ids per whereIn, under the bind-parameter limits of every driver. */
    private const CHUNK = 900;

    /** Deepest folder chain followed when looking for shared ancestors. */
    private const MAX_DEPTH = 256;

    public function __construct(
        private readonly KeepAdvisor $advisor,
        private readonly SimilarFinder $finder,
        private readonly Dismissals $dismissals,
    ) {}

    /**
     * Keeps a group of different shots as it is (tier bursts or similar):
     * the finder stops offering it until a shot joins or leaves it. $ids
     * must all be shots of one current group of the tier; the whole group
     * is kept. Returns the group's ids, or null when the ids are not (or no
     * longer) one group.
     *
     * @param  list<string>  $ids
     * @return list<string>|null
     */
    public function dismiss(int $userId, string $tier, array $ids): ?array
    {
        $groups = $this->finder->groups($userId, $tier);
        $membership = $this->finder->membership($userId, $tier);
        $indexes = array_unique(array_map(
            fn ($id) => $membership[strtolower((string) $id)] ?? -1,
            $ids,
        ));

        if (count($indexes) !== 1 || reset($indexes) < 0 || ! isset($groups[reset($indexes)])) {
            return null;
        }

        $group = $groups[reset($indexes)]['ids'];
        $this->dismissals->dismiss($userId, $tier, $group);

        return $group;
    }

    /**
     * The groups of one page with their members, ready for the page.
     *
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    public function identical(int $userId, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $wanted = [];

        foreach ($rows as $row) {
            $wanted[$this->groupKey((string) $row->sha256, (int) $row->size)] = (int) $row->copies;
        }

        $members = new EloquentCollection;

        foreach (array_chunk($rows->pluck('sha256')->unique()->values()->all(), self::CHUNK) as $chunk) {
            $members = $members->merge(
                File::query()
                    ->where('user_id', $userId)
                    ->where('type', 'file')
                    ->notTrashed()
                    ->whereIn('sha256', $chunk)
                    ->select([
                        'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                        'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                        'files.sha256', 'files.modified_at', 'files.created_at', 'files.is_starred',
                        'files.is_trashed', 'files.taken_at',
                    ])
                    ->with('mediaMeta:file_id,width,height,gps_lat,camera_model,duration')
                    ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()])
                    ->get()
            );
        }

        /** @var array<string, list<File>> $byGroup */
        $byGroup = [];

        foreach ($members as $file) {
            $key = $this->groupKey((string) $file->sha256, (int) $file->size);

            if (isset($wanted[$key])) {
                $byGroup[$key][] = $file;
            }
        }

        // Oldest content first, then the order in which they were added.
        foreach ($byGroup as $key => $files) {
            usort($files, fn (File $a, File $b): int => [$this->dateOf($a), (string) $a->created_at?->toISOString(), (string) $a->id]
                <=> [$this->dateOf($b), (string) $b->created_at?->toISOString(), (string) $b->id]);
            $byGroup[$key] = array_slice($files, 0, self::MEMBERS_MAX);
        }

        $shown = new EloquentCollection(array_merge(...array_values($byGroup ?: [[]])));
        FilePaths::for($shown);
        $sharedVia = $this->shared($userId, $shown);

        $groups = [];

        foreach ($rows as $row) {
            $key = $this->groupKey((string) $row->sha256, (int) $row->size);
            $files = $byGroup[$key] ?? [];

            // Changed between the two queries (a copy trashed or edited
            // meanwhile): not a group any more.
            if (count($files) < 2) {
                continue;
            }

            $groups[] = $this->present(
                $key,
                SimilarFinder::TIER_IDENTICAL,
                $files,
                max(count($files), (int) $row->copies),
                $sharedVia,
            );
        }

        return $groups;
    }

    /**
     * The similar groups of one page with their members, ready for the page.
     *
     * @param  list<array{ids: list<string>, bytes: int, largest: int, unique: int}>  $slice
     * @return list<array<string, mixed>>
     */
    public function similar(int $userId, string $tier, array $slice): array
    {
        if ($slice === []) {
            return [];
        }

        $ids = array_values(array_unique(array_merge(...array_column($slice, 'ids'))));
        $files = new EloquentCollection;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $files = $files->merge(
                File::query()
                    ->where('user_id', $userId)
                    ->where('type', 'file')
                    ->notTrashed()
                    ->whereIn('id', $chunk)
                    ->select([
                        'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                        'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                        'files.sha256', 'files.modified_at', 'files.created_at', 'files.is_starred',
                        'files.is_trashed', 'files.taken_at',
                    ])
                    ->with('mediaMeta:file_id,width,height,gps_lat,camera_model,duration')
                    ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()])
                    ->get()
            );
        }

        $byId = $files->keyBy(fn (File $file) => strtolower((string) $file->id));
        FilePaths::for($files);
        $sharedVia = $this->shared($userId, $files);
        $quality = $tier === SimilarFinder::TIER_DOCUMENTS ? [] : $this->quality($files);
        $groups = [];

        foreach ($slice as $group) {
            $members = array_values(array_filter(array_map(fn (string $id) => $byId->get(strtolower($id)), $group['ids'])));

            if (count($members) < 2) {
                continue;
            }

            // Bursts in the order they were shot; other tiers oldest content first.
            usort($members, $tier === SimilarFinder::TIER_BURSTS
                ? fn (File $a, File $b): int => [(string) $a->taken_at?->toISOString(), $a->name, (string) $a->id] <=> [(string) $b->taken_at?->toISOString(), $b->name, (string) $b->id]
                : fn (File $a, File $b): int => [$this->dateOf($a), (string) $a->id] <=> [$this->dateOf($b), (string) $b->id]);
            $members = array_slice($members, 0, self::MEMBERS_MAX);

            $groups[] = $this->present(
                $tier.':'.md5(implode(',', $group['ids'])),
                $tier,
                $members,
                count($group['ids']),
                $sharedVia,
                $quality,
            );
        }

        return $groups;
    }

    /**
     * One group for the page: its members, the copy to keep and why.
     *
     * @param  list<File>  $files
     * @param  array<string, array{direct: bool, folder: ?string}>  $sharedVia
     * @param  array<string, array{score: int, sharpness: float, flags: list<string>}>  $quality  by lower-case file id
     * @return array<string, mixed>
     */
    private function present(string $key, string $tier, array $files, int $copies, array $sharedVia, array $quality = []): array
    {
        $members = array_map(fn (File $file) => $this->member(
            $file,
            $sharedVia[(string) $file->id] ?? null,
            $quality[strtolower((string) $file->id)] ?? null,
        ), $files);
        $visual = in_array($tier, [SimilarFinder::TIER_PHOTOS, SimilarFinder::TIER_BURSTS, SimilarFinder::TIER_SIMILAR, SimilarFinder::TIER_VIDEOS], true)
            || array_filter($members, fn (array $m): bool => $m['width'] !== null) !== [];

        $advice = $this->advisor->advise(array_map(fn (array $m): array => [
            ...$m,
            'shared' => $m['shares_count'] > 0 || $m['shared_via'] !== null,
            'time' => (string) ($m['modified_at'] ?? ''),
        ], $members), $visual, in_array($tier, SimilarFinder::SHOT_TIERS, true));

        $sizes = array_column($members, 'size', 'id');
        $kept = $advice['keep'] !== null ? (int) ($sizes[$advice['keep']] ?? 0) : 0;
        $sameSize = count(array_unique($sizes)) === 1;

        return [
            'key' => $key,
            'tier' => $tier,
            'size' => $sameSize ? (int) reset($sizes) : null,
            'copies' => $copies,
            'reclaimable' => array_sum($sizes) - $kept,
            'suggested' => $advice['keep'],
            'reasons' => $advice['reasons'],
            'members' => array_map(fn (array $m): array => [
                ...$m,
                'notes' => $advice['notes'][$m['id']] ?? [],
            ], $members),
        ];
    }

    /**
     * Sort key of a copy: when its content last changed, else when it was
     * added. An ISO string compares in time order.
     */
    private function dateOf(File $file): string
    {
        return (string) ($file->modified_at ?? $file->created_at)?->toISOString();
    }

    /**
     * @param  array{direct: bool, folder: ?string}|null  $shared
     * @param  array{score: int, sharpness: float, flags: list<string>}|null  $quality
     * @return array<string, mixed>
     */
    private function member(File $file, ?array $shared, ?array $quality = null): array
    {
        $meta = $file->relationLoaded('mediaMeta') ? $file->mediaMeta : null;

        return [
            'id' => (string) $file->id,
            'name' => $file->name,
            'size' => (int) $file->size,
            'width' => $meta?->width !== null ? (int) $meta->width : null,
            'height' => $meta?->height !== null ? (int) $meta->height : null,
            'duration' => $meta?->duration !== null ? (float) $meta->duration : null,
            'has_location' => $meta?->gps_lat !== null,
            'has_camera' => $meta?->camera_model !== null,
            'parent_id' => $file->parent_id,
            'parent_path' => (string) ($file->getAttribute('parent_path') ?? ''),
            'mime_type' => $file->mime_type,
            'is_image' => $file->isImage(),
            'thumb_url' => $file->thumbUrl(),
            'download_url' => $file->disk_path ? $file->downloadUrl() : null,
            'modified_at' => ($file->modified_at ?? $file->created_at)?->toISOString(),
            'created_at' => $file->created_at?->toISOString(),
            'taken_at' => $file->taken_at?->toISOString(),
            // Measured quality of a photo (PhotoQuality), when known.
            'quality' => $quality,
            'is_starred' => (bool) $file->is_starred,
            'shares_count' => (int) ($file->getAttribute('shares_count') ?? 0),
            // Name of the shared folder it is visible through, if any.
            'shared_via' => $shared['folder'] ?? null,
        ];
    }

    /**
     * Fresh quality measures of $files, by lower-case id: score, sharpness
     * and the flags the page shows (blurry, dark, bright).
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{score: int, sharpness: float, flags: list<string>}>
     */
    public function quality(Collection $files): array
    {
        $paths = [];

        foreach ($files as $file) {
            if ($file->disk_path !== null) {
                $paths[strtolower((string) $file->id)] = (string) $file->disk_path;
            }
        }

        $quality = [];

        foreach (array_chunk(array_keys($paths), self::CHUNK) as $chunk) {
            $rows = DB::table('file_quality')
                ->whereIn('file_id', $chunk)
                ->whereNull('error')
                ->whereNotNull('score')
                ->get(['file_id', 'source_path', 'sharpness', 'brightness', 'dark', 'bright', 'score']);

            foreach ($rows as $row) {
                $id = strtolower((string) $row->file_id);

                // Measured on content the file no longer has.
                if (($paths[$id] ?? null) !== (string) $row->source_path) {
                    continue;
                }

                $quality[$id] = [
                    'score' => (int) $row->score,
                    'sharpness' => (float) $row->sharpness,
                    'flags' => PhotoQuality::flags($row),
                ];
            }
        }

        return $quality;
    }

    /**
     * Which of $files visitors can reach through a working public link:
     * a link to the file itself, or a view/download link to one of its
     * folders (an upload-only link never shows the folder's content).
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{direct: bool, folder: ?string}> keyed by file id; files that are not shared are absent
     */
    public function shared(int $userId, Collection $files): array
    {
        if ($files->isEmpty()) {
            return [];
        }

        $ids = $files->pluck('id')->map(fn ($id) => (string) $id)->all();
        $direct = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (Share::query()->active()->whereIn('file_id', $chunk)->pluck('file_id') as $id) {
                $direct[(string) $id] = true;
            }
        }

        $sharedFolders = Share::query()
            ->active()
            ->where('permission', '!=', 'upload')
            ->whereHas('file', fn (Builder $q) => $q
                ->where('user_id', $userId)
                ->where('type', 'folder')
                ->notTrashed())
            ->pluck('file_id')
            ->map(fn ($id) => (string) $id)
            ->flip()
            ->all();

        $folders = $sharedFolders === [] ? [] : $this->ancestorRows($userId, $files);

        $info = [];

        foreach ($files as $file) {
            $id = (string) $file->id;
            $via = null;

            if ($sharedFolders !== []) {
                $current = $file->parent_id === null ? null : (string) $file->parent_id;
                $seen = [];

                while ($current !== null && isset($folders[$current]) && ! isset($seen[$current])) {
                    if (isset($sharedFolders[$current])) {
                        $via = $folders[$current]['name'];

                        break;
                    }

                    $seen[$current] = true;
                    $current = $folders[$current]['parent_id'];
                }
            }

            if (isset($direct[$id]) || $via !== null) {
                $info[$id] = ['direct' => isset($direct[$id]), 'folder' => $via];
            }
        }

        return $info;
    }

    /**
     * Every folder above $files, loaded one tree level per query.
     *
     * @param  Collection<int, File>  $files
     * @return array<string, array{name: string, parent_id: ?string}>
     */
    private function ancestorRows(int $userId, Collection $files): array
    {
        $folders = [];
        $pending = $files->pluck('parent_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        for ($depth = 0; $pending !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $next = [];

            foreach (array_chunk($pending, self::CHUNK) as $chunk) {
                $rows = File::query()
                    ->where('user_id', $userId)
                    ->whereIn('id', $chunk)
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

    private function groupKey(string $sha256, int $size): string
    {
        return strtolower($sha256).':'.$size;
    }
}
