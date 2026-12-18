<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Services\MediaMetadata;
use App\Services\Ml\PhotoContentSearch;
use App\Services\PhotoTimeline;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;
use Throwable;

/**
 * The gallery: every photo and video of the owner outside the trash, newest
 * capture first (files.taken_at, see App\Services\MediaMetadata), loaded a
 * page at a time while the owner scrolls.
 *
 * ?folder=<id> limits it to the media directly inside one folder ("Open as
 * gallery"); with &subfolders=1 the media of every folder below it are
 * included as well.
 *
 * Only rows that have a capture date are listed: the cursor walks
 * (taken_at desc, id desc), so pages never overlap or skip a row. Rows
 * without one (written before capture dates existed, or whose date could
 * not be read) are counted in `undated`, and dateMedia() gives them one.
 */
class PhotosController extends Controller
{
    /** Items per page of the infinite scroll. */
    public const PER_PAGE = 120;

    /** Name of the cursor query parameter. */
    public const CURSOR = 'cursor';

    /**
     * dateMedia() starts no new row after this many seconds, so a request
     * stays well inside PHP's time limit even when the last row is a video
     * that ffprobe takes its full timeout on.
     */
    private const DATING_BUDGET_SECONDS = 12;

    /** Rows dateMedia() reads per database query. */
    private const DATING_CHUNK = 100;

    public function index(Request $request): Response
    {
        $userId = (int) Auth::id();
        $folder = $this->requestedFolder($request);
        $subfolders = $folder !== null && $request->boolean('subfolders');
        $chip = $request->query('kind');
        $chip = is_string($chip) && in_array($chip, PhotoTimeline::CHIPS, true) ? $chip : 'all';

        $timeline = app(PhotoTimeline::class);
        $all = fn (): Builder => $this->mediaQuery($userId, $folder, $subfolders);
        $media = fn (): Builder => $timeline->chip($all(), $chip);

        return Inertia::render('photos/Index', [
            'photos' => Inertia::scroll(
                fn () => $this->page($media()),
                'data',
                fn (array $page) => new ScrollMetadata(
                    self::CURSOR,
                    $page['previous_cursor'],
                    $page['next_cursor'],
                    $page['current_cursor'],
                ),
            )->matchOn('data.id'),
            // Counting tens of thousands of rows should not hold up the
            // first tiles: the counts arrive in one follow-up request.
            'total' => Inertia::defer(fn () => $media()->whereNotNull('taken_at')->count(), 'counts'),
            // The undated rows are few (only files with no date at all), and
            // the notice they open sits above the grid: with the page, so
            // the grid is not pushed down once it is on screen.
            'undated' => fn () => $all()->whereNull('taken_at')->count(),
            // Rows per type chip (Tutto, Foto, Video, Screenshot, ...).
            'kindCounts' => Inertia::defer(fn () => $timeline->chipCounts($all()), 'counts'),
            // The date rail: every month of the chip shown, with its cursor.
            // Sent with the page (one grouped query), so the rail is drawn
            // in the first frame with the grid and never narrows it later.
            // Partial reloads (next pages, counts) leave it out.
            'months' => fn () => $timeline->months($media()),
            'kind' => $chip,
            'folder' => $folder === null ? null : [
                'id' => $folder->id,
                'name' => $folder->name,
                'parent_id' => $folder->parent_id,
            ],
            'subfolders' => $subfolders,
            // Search by content (optional ML service). Two cheap checks,
            // sent with the page so the field does not pop in later and
            // push the header.
            'contentSearch' => fn () => $folder === null && app(PhotoContentSearch::class)->enabled($userId),
        ]);
    }

    /**
     * Gives a capture date to the owner's photos and videos that have none,
     * as tidebox:media-scan does: the date written in the file, else its
     * modification date. Works for a bounded time per request; the page
     * offers to continue while rows remain.
     */
    public function dateMedia(MediaMetadata $metadata): RedirectResponse
    {
        $userId = (int) Auth::id();
        $started = microtime(true);
        $dated = 0;
        $failed = [];
        $outOfTime = false;

        do {
            $files = File::query()
                ->where('user_id', $userId)
                ->media()
                ->notTrashed()
                ->whereNull('taken_at')
                // Rows that failed in this request are not tried again.
                ->when($failed !== [], fn (Builder $q) => $q->whereNotIn('id', $failed))
                ->orderBy('id')
                ->limit(self::DATING_CHUNK)
                ->get(['id', 'type', 'mime_type', 'disk_path', 'modified_at', 'created_at', 'taken_at']);

            foreach ($files as $file) {
                if (microtime(true) - $started > self::DATING_BUDGET_SECONDS) {
                    $outOfTime = true;

                    break;
                }

                try {
                    $date = $metadata->takenAtOfFile($file) ?? $metadata->fallbackDate($file);

                    // Only taken_at, without model events or updated_at:
                    // reading a date is not an edit of the file. The
                    // whereNull keeps a date written meanwhile (by an
                    // upload or media-scan) untouched.
                    $dated += File::query()
                        ->whereKey($file->getKey())
                        ->whereNull('taken_at')
                        ->toBase()
                        ->update(['taken_at' => $date]);
                } catch (Throwable $e) {
                    report($e);
                    $failed[] = (string) $file->id;
                }
            }
        } while (! $outOfTime && $files->count() === self::DATING_CHUNK);

        $remaining = File::query()
            ->where('user_id', $userId)
            ->media()
            ->notTrashed()
            ->whereNull('taken_at')
            ->count();

        Inertia::flash('photoDates', [
            'dated' => $dated,
            'failed' => count($failed),
            'remaining' => $remaining,
        ]);

        return back();
    }

    /**
     * The folder named by ?folder=, or null for the whole gallery. A
     * malformed, unknown, trashed or non-folder id is a 404; someone else's
     * folder is a 403.
     */
    private function requestedFolder(Request $request): ?File
    {
        if (! $request->filled('folder')) {
            return null;
        }

        $id = $request->query('folder');

        if (! is_string($id) || ! Str::isUuid($id)) {
            abort(404);
        }

        $folder = File::query()->find($id);

        if ($folder === null) {
            abort(404);
        }

        // The owner's gallery only: shared folders stay out of Photos.
        $this->authorize('own', $folder);

        if (! $folder->isFolder() || $folder->is_trashed) {
            abort(404);
        }

        return $folder;
    }

    /** The owner's dated and undated gallery media, limited to a folder when one is given. */
    private function mediaQuery(int $userId, ?File $folder, bool $subfolders): Builder
    {
        return app(PhotoTimeline::class)->query($userId, $folder, $subfolders);
    }

    /**
     * One page of the gallery and the cursors around it. The cursors are
     * read from the models before they become arrays: the next cursor
     * carries the raw taken_at of the last row.
     *
     * @return array{data: list<array<string, mixed>>, previous_cursor: ?string, next_cursor: ?string, current_cursor: int|string}
     */
    private function page(Builder $query): array
    {
        /** @var CursorPaginator<int, File> $paginator */
        $paginator = app(PhotoTimeline::class)->dated($query)
            ->cursorPaginate(self::PER_PAGE, [
                'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
                'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path',
                'files.taken_at', 'files.is_starred',
            ], self::CURSOR);

        $paginator->getCollection()->load('mediaMeta');

        $next = $paginator->nextCursor()?->encode();
        $previous = $paginator->previousCursor()?->encode();
        $current = $paginator->onFirstPage()
            ? 1
            : (CursorPaginator::resolveCurrentCursor(self::CURSOR)?->encode() ?? 1);

        $data = [];

        foreach ($paginator->items() as $file) {
            $data[] = $this->item($file);
        }

        return [
            'data' => $data,
            'previous_cursor' => $previous,
            'next_cursor' => $next,
            'current_cursor' => $current,
        ];
    }

    /**
     * One tile of the gallery, with the metadata fields of
     * docs/photo-metadata.md (the lightbox reads them).
     *
     * @return array<string, mixed>
     */
    private function item(File $file): array
    {
        $mime = strtolower((string) $file->mime_type);

        return [
            ...PhotoFields::of($file),
            'id' => $file->id,
            'name' => $file->name,
            'kind' => str_starts_with($mime, 'video/') ? 'video' : 'image',
            'mime_type' => $file->mime_type,
            'size' => $file->formattedSize(),
            'size_raw' => $file->size,
            // The original (null for a row without content).
            'url' => $file->url(),
            // Mid-size rendition of a large photo, else the original.
            'preview_url' => $file->previewUrl(),
            'download_url' => $file->disk_path ? $file->downloadUrl() : null,
            // Thumbnail of a photo, poster frame of a video.
            'thumb_url' => $file->thumbUrl(),
            'taken_at' => $file->taken_at?->toISOString(),
            'parent_id' => $file->parent_id,
            'is_starred' => (bool) $file->is_starred,
        ];
    }
}
