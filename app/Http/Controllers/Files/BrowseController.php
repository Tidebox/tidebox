<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Resources\FileData;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use App\Support\FilePaths;
use App\Support\ListingExtras;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Folder listings: the root, a folder, starred items, and the folders of
 * other accounts shared with the user (people sharing).
 */
class BrowseController extends Controller
{
    /**
     * The columns App\Http\Resources\FileData reads. A listing can hold
     * thousands of rows, so nothing else is fetched. A column that FileData
     * starts to read must be added here, or it arrives as null.
     *
     * @var list<string>
     */
    private const LISTING_COLUMNS = [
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

    /** Used when tidebox.listing_max is missing or not a positive number. */
    private const DEFAULT_LISTING_MAX = 10000;

    public function index(Request $request): Response|RedirectResponse
    {
        $q = $request->query('q');

        // Old links and the header search box still send /files?q=.
        if (is_string($q) && trim($q) !== '') {
            return redirect()->route('search.index', ['q' => trim($q)]);
        }

        return $this->listing(null);
    }

    public function show(File $folder, FileAccess $access): Response
    {
        $this->authorize('view', $folder);

        // A file id or a folder in the trash is not a place to browse.
        abort_unless($folder->isFolder() && ! $folder->is_trashed, 404);

        /** @var User $user */
        $user = Auth::user();

        return (int) $folder->user_id === (int) $user->id
            ? $this->listing($folder)
            : $this->sharedListing($user, $folder, $access);
    }

    public function starred(): Response
    {
        [$items, $meta] = $this->capped(
            File::query()
                ->where('user_id', Auth::id())
                ->notTrashed()
                ->starred(),
        );

        return Inertia::render('files/Index', [
            'folder' => null,
            // Starred items come from every folder: each one says where it is.
            'items' => FileData::collection(ListingExtras::for(FilePaths::for(collect($items)->values()))),
            'itemsMeta' => Inertia::always($meta),
            'breadcrumbs' => [FileData::rootCrumb('files.starredTitle')],
            'view' => 'starred',
        ]);
    }

    /**
     * A folder of another account shared with the user: everything it
     * holds, photos and videos included (they do not enter the user's own
     * Photos view), with what the user may do with each item. The trail
     * starts at "Shared with me" and the topmost folder shared with them:
     * nothing of the owner's tree above it is shown.
     */
    private function sharedListing(User $user, File $folder, FileAccess $access): Response
    {
        [$items, $meta] = $this->capped(
            File::query()
                ->where('user_id', $folder->user_id)
                ->where('parent_id', $folder->id)
                ->notTrashed(),
            own: false,
        );

        $items = $access->annotate($user, collect($items)->values());
        $resolved = $access->resolve($user, $folder);

        $breadcrumbs = [['id' => null, 'key' => 'sharedWithMe.title', 'href' => '/shared']];

        foreach ($access->pathFromRoot($user, $folder) as $crumb) {
            $breadcrumbs[] = $crumb;
        }

        $breadcrumbs[] = ['id' => $folder->id, 'name' => $folder->name];

        return Inertia::render('files/Index', [
            'folder' => [
                'id' => $folder->id,
                'name' => $folder->name,
                'color' => $folder->getAttribute('color'),
                'icon' => $folder->getAttribute('icon'),
                'can' => $access->capabilities($user, $folder),
            ],
            'items' => FileData::collection(ListingExtras::for($items, withMedia: true)),
            'itemsMeta' => Inertia::always($meta),
            'breadcrumbs' => $breadcrumbs,
            'view' => 'files',
            'shared' => [
                'owner_name' => $access->ownerName((int) $folder->user_id),
                'permission' => $resolved['permission'],
                'root_id' => $resolved['root'],
                'root_name' => $breadcrumbs[1]['name'] ?? $folder->name,
            ],
            'inside_shared' => false,
            'shared_via' => null,
        ]);
    }

    private function listing(?File $folder): Response
    {
        // Photos and videos are seen in the Photos view, not here (owner
        // decision 2026-12-18).
        [$items, $meta] = $this->capped(
            File::query()
                ->where('user_id', Auth::id())
                ->where('parent_id', $folder?->id)
                ->notTrashed()
                ->withoutMedia(),
        );

        $breadcrumbs = FileData::breadcrumbs($folder);
        $sharedVia = $this->sharedVia($folder, $breadcrumbs);

        return Inertia::render('files/Index', [
            'folder' => $folder ? [
                'id' => $folder->id,
                'name' => $folder->name,
                'color' => $folder->getAttribute('color'),
                'icon' => $folder->getAttribute('icon'),
            ] : null,
            'items' => FileData::collection(ListingExtras::for(collect($items)->values())),
            // Sent with every response, partial reloads of `items` included,
            // so the notice about a cut listing never outlives the listing
            // it was computed for.
            'itemsMeta' => Inertia::always($meta),
            'breadcrumbs' => $breadcrumbs,
            'view' => 'files',
            // Whether what is put here is visible through a public link of
            // this folder or of one above it, and which folder that is.
            'inside_shared' => $sharedVia !== null,
            'shared_via' => $sharedVia,
        ]);
    }

    /**
     * The nearest folder, among the listed one and its ancestors, that has
     * an active public link through which visitors see its content. Links
     * that only accept uploads show nothing and do not count.
     *
     * The ancestors are the ones of the breadcrumb trail (already resolved
     * with one recursive query), so this costs one more query whatever the
     * depth.
     *
     * @param  list<array<string, mixed>>  $breadcrumbs  root first, the folder last
     * @return array{id: string, name: string, parent_id: string|null, is_current: bool}|null
     */
    private function sharedVia(?File $folder, array $breadcrumbs): ?array
    {
        if ($folder === null) {
            return null;
        }

        /** @var list<array{id: string, name: string, parent_id: string|null}> $chain */
        $chain = [];
        $parentId = null;

        foreach ($breadcrumbs as $crumb) {
            $id = $crumb['id'] ?? null;

            if (! is_string($id) || $id === '') {
                continue;
            }

            $chain[] = ['id' => $id, 'name' => (string) ($crumb['name'] ?? ''), 'parent_id' => $parentId];
            $parentId = $id;
        }

        if ($chain === []) {
            return null;
        }

        $shared = Share::query()
            ->active()
            ->where('permission', '!=', 'upload')
            ->whereIn('file_id', array_column($chain, 'id'))
            ->whereHas('file', fn (Builder $file) => $file
                ->where('user_id', $folder->user_id)
                ->notTrashed())
            ->pluck('file_id')
            ->map(fn ($id) => strtolower((string) $id))
            ->flip();

        if ($shared->isEmpty()) {
            return null;
        }

        foreach (array_reverse($chain) as $node) {
            if ($shared->has(strtolower($node['id']))) {
                return [
                    'id' => $node['id'],
                    'name' => $node['name'],
                    'parent_id' => $node['parent_id'],
                    'is_current' => $node['id'] === $folder->id,
                ];
            }
        }

        return null;
    }

    /**
     * The whole listing in one response, up to tidebox.listing_max rows.
     *
     * The page sorts, selects and steps through the items in the browser, so
     * it gets all of them and renders them a part at a time; pages fetched
     * on demand would break select-all, shift ranges and previous / next in
     * the preview. The order (folders, then name, then id) is total, which
     * makes a cut listing a stable prefix of the full one.
     *
     * One row more than the limit is fetched to learn whether the listing
     * was cut; only then a COUNT tells how many items there really are.
     *
     * @param  Builder<File>  $query  the filter, without columns or order
     * @param  bool  $own  the user's own items: with their public links and people
     * @return array{0: iterable<File>, 1: array{total: int, truncated: true}|null}
     */
    private function capped(Builder $query, bool $own = true): array
    {
        $max = (int) config('tidebox.listing_max', self::DEFAULT_LISTING_MAX);

        if ($max < 1) {
            $max = self::DEFAULT_LISTING_MAX;
        }

        $items = (clone $query)
            ->select(self::LISTING_COLUMNS)
            // Live links and people per item, for the "shared" badges and
            // actions; the owner's business only.
            ->when($own, fn (Builder $own) => $own->withCount([
                'shares as shares_count' => fn (Builder $shares) => $shares->active(),
                'grants as grants_count',
            ]))
            ->foldersFirst()
            ->orderBy('id')
            ->limit($max + 1)
            ->get();

        if ($items->count() <= $max) {
            return [$items, null];
        }

        return [
            $items->take($max),
            ['total' => $query->count(), 'truncated' => true],
        ];
    }
}
