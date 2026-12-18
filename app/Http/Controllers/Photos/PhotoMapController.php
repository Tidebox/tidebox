<?php

namespace App\Http\Controllers\Photos;

use App\Http\Controllers\AlbumsController;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Services\PhotoPlaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Map tab of the Photos page: every geotagged photo and video on an
 * OpenStreetMap map (Leaflet, clustered). The page loads the points as
 * JSON (compact rows), and the photos of a cluster the owner opens.
 */
class PhotoMapController extends Controller
{
    /** Most ids one request for the photos of a cluster may carry. */
    public const ITEMS_MAX = 500;

    public function __construct(private PhotoPlaces $places) {}

    /** GET /photos/map */
    public function index(): Response
    {
        return Inertia::render('photos/Map');
    }

    /** GET /photos/map/points: [[id, lat, lng, thumb version|null, video 0/1], ...] */
    public function points(): JsonResponse
    {
        return response()->json(['points' => $this->places->points((int) Auth::id())]);
    }

    /** POST /photos/map/items {ids}: the photos of a cluster, newest first, as gallery tiles. */
    public function items(Request $request): JsonResponse
    {
        $ids = $request->input('ids');

        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::ITEMS_MAX) {
            return response()->json(['code' => 'invalid_ids', 'message' => 'Send at most '.self::ITEMS_MAX.' ids.'], 422);
        }

        $ids = array_values(array_unique(array_map('strtolower', array_filter($ids, fn ($id) => is_string($id) && Str::isUuid($id)))));

        return response()->json([
            'items' => $this->places->items((int) Auth::id(), $ids)
                ->map(fn (File $file) => AlbumsController::item($file))
                ->values()
                ->all(),
        ]);
    }
}
