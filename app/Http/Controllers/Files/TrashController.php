<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Resources\FileData;
use App\Models\File;
use App\Services\FileActions;
use App\Support\FilePaths;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** The trash: list, restore, delete for good, empty. */
class TrashController extends Controller
{
    /** Used when tidebox.listing_max is missing or not a positive number. */
    private const DEFAULT_LISTING_MAX = 10000;

    /**
     * The items deleted on their own (the content of a deleted folder goes
     * with it), most recently deleted first, up to tidebox.listing_max.
     * Each item says where it was (parent_path), which is also where a
     * restore puts it back. When the list is cut, itemsMeta says how many
     * items the trash really holds; emptying the trash still removes them
     * all.
     */
    public function trash(): Response
    {
        $max = (int) config('tidebox.listing_max', self::DEFAULT_LISTING_MAX);

        if ($max < 1) {
            $max = self::DEFAULT_LISTING_MAX;
        }

        $query = File::query()
            ->where('user_id', Auth::id())
            ->trashRoots();

        // trashed_at can repeat (a bulk delete) or be missing on old rows:
        // the id makes the order total, so a cut list is a stable prefix.
        $items = (clone $query)
            ->orderByRaw('CASE WHEN trashed_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('trashed_at')
            ->orderBy('id')
            ->limit($max + 1)
            ->get();

        $meta = null;

        if ($items->count() > $max) {
            $items = $items->take($max)->values();
            $meta = ['total' => $query->count(), 'truncated' => true];
        }

        return Inertia::render('trash/Index', [
            'items' => FileData::collection(FilePaths::for($items)),
            'itemsMeta' => Inertia::always($meta),
            'retention_days' => (int) config('tidebox.trash_retention_days'),
        ]);
    }

    public function restore(File $file, FileActions $actions): RedirectResponse
    {
        $this->authorize('restore', $file);
        $actions->restore((int) $file->user_id, [(string) $file->id]);

        return back();
    }

    /**
     * Delete one item for good. Only an item in the trash: a live item is
     * "not found" here, so a stale page or a crafted request can never
     * skip the trash.
     */
    public function forceDestroy(File $file, FileActions $actions): RedirectResponse
    {
        $this->authorize('forceDelete', $file);

        abort_unless($file->is_trashed, 404);

        $actions->deleteForever((int) $file->user_id, [(string) $file->id], strict: false);

        return back();
    }

    public function emptyTrash(FileActions $actions): RedirectResponse
    {
        $actions->emptyTrash((int) Auth::id());

        return back();
    }
}
