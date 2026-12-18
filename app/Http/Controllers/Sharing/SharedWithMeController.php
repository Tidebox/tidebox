<?php

namespace App\Http\Controllers\Sharing;

use App\Http\Controllers\Controller;
use App\Http\Resources\FileData;
use App\Models\FileGrant;
use App\Models\User;
use App\Services\Sharing\FileGrants;
use App\Support\ListingExtras;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Shared with me": the files and folders other accounts of the server
 * shared with the user, drawn by the files page (view "shared"), and
 * leaving one of them (only the user's own grant goes).
 */
class SharedWithMeController extends Controller
{
    /** Most shares listed; the rest is reached through search. */
    private const MAX = 1000;

    public function __construct(private FileGrants $grants) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $items = $this->grants->sharedWith($user, self::MAX);

        return Inertia::render('files/Index', [
            'folder' => null,
            'items' => FileData::collection(ListingExtras::for($items, withMedia: true)),
            'itemsMeta' => Inertia::always(null),
            'breadcrumbs' => [FileData::rootCrumb('sharedWithMe.title')],
            'view' => 'shared',
        ]);
    }

    /**
     * DELETE /shared/{grant}: take an item off the list (the owner keeps
     * it). JSON for the files page, which removes several in a row.
     */
    public function leave(Request $request, string $grant): JsonResponse|RedirectResponse
    {
        $row = FileGrant::query()
            ->whereKey(strtolower($grant))
            ->where('grantee_id', $request->user()->id)
            ->firstOrFail();

        $this->grants->revoke($row);

        return $request->wantsJson()
            ? response()->json(['left' => strtolower($grant)])
            : back();
    }
}
