<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\UploadActivity;
use App\Services\UploadSource;
use App\Support\Appearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /activity: what the user's other clients are uploading and where the
 * file change log is (App\Services\UploadActivity). Polled by the web app
 * every 2 s while something is going on, every 10 s otherwise, never from
 * a hidden tab: it must answer in a few milliseconds and never hold a
 * worker (no long polling, no server-sent events).
 *
 * Query: client (the tab's upload key, its own uploads are left out),
 * since (the "cursor" of the previous answer), seq (the change log
 * position the tab has seen).
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request, UploadActivity $activity): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $since = $request->query('since');
        $seq = $request->query('seq');

        $body = $activity->snapshot(
            $user,
            UploadSource::cleanKey($request->query('client')),
            is_string($since) && ctype_digit($since) && strlen($since) <= 12 ? (int) $since : null,
            is_string($seq) && ctype_digit($seq) && strlen($seq) <= 18 ? (int) $seq : null,
        );

        // The theme of the account, so an open tab follows a change made in
        // another browser or in the Android app (null: never chosen).
        $body['appearance'] = Appearance::of($user);

        return response()->json($body, 200, ['Cache-Control' => 'no-store']);
    }
}
