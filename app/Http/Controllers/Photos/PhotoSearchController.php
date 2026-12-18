<?php

namespace App\Http\Controllers\Photos;

use App\Http\Controllers\AlbumsController;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Services\Ml\PhotoContentSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Search photos by content (ML task "clip"): the results page of the
 * gallery, and the row of photos above the file search results.
 */
class PhotoSearchController extends Controller
{
    /** Photos sent with the page; the rest are loaded while scrolling. */
    public const FIRST_PAGE = 60;

    /** Photos in the row above the file search results. */
    public const QUICK = 8;

    public function index(Request $request, PhotoContentSearch $search): Response
    {
        $userId = (int) Auth::id();
        $q = $this->text($request);
        $result = $q === '' ? ['state' => PhotoContentSearch::STATE_OK, 'ids' => [], 'scores' => []] : $search->search($userId, $q);

        if ($q === '' && ! $search->enabled($userId)) {
            $result['state'] = PhotoContentSearch::STATE_OFF;
        }

        return Inertia::render('photos/Search', [
            'q' => $q,
            'state' => $result['state'],
            'ids' => $result['ids'],
            'items' => $search->files($userId, array_slice($result['ids'], 0, self::FIRST_PAGE))
                ->map(fn (File $file) => AlbumsController::item($file))
                ->all(),
        ]);
    }

    public function quick(Request $request, PhotoContentSearch $search): JsonResponse
    {
        $userId = (int) Auth::id();
        $q = $this->text($request);
        $result = $search->search($userId, $q);
        $clear = array_keys(array_filter($result['scores'], fn (float $s): bool => $s >= PhotoContentSearch::QUICK_MIN_SCORE));
        $ids = array_slice($result['ids'], 0, count($clear));

        return response()->json([
            'state' => $result['state'],
            'total' => $ids === [] ? 0 : count($result['ids']),
            'items' => $search->files($userId, array_slice($ids, 0, self::QUICK))
                ->map(fn (File $file) => [
                    'id' => $file->id,
                    'name' => $file->name,
                    'thumb_url' => $file->thumbUrl(),
                ])
                ->all(),
        ]);
    }

    private function text(Request $request): string
    {
        $q = $request->query('q');

        return is_string($q) ? mb_substr(trim($q), 0, PhotoContentSearch::MAX_TEXT) : '';
    }
}
