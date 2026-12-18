<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateThumbnail;
use App\Models\File;
use App\Services\ThumbnailGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Regenerate thumbnail" from the files page: queues a new thumbnail for
 * the chosen files of the owner, also when one exists or an earlier
 * attempt failed. Ids of other users and folders are ignored.
 */
class RegenerateThumbsController extends Controller
{
    /** Files per request; the bulk bar never sends more than a page of them. */
    public const MAX_IDS = 1000;

    public function __invoke(Request $request, ThumbnailGenerator $generator): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'ids.*' => ['uuid'],
        ]);

        if (! ThumbnailGenerator::enabled()) {
            return $this->toast('error', __('thumbs.disabled'));
        }

        $files = File::query()
            ->where('user_id', Auth::id())
            ->whereIn('id', array_values(array_unique($data['ids'])))
            ->where('type', 'file')
            ->whereNotNull('disk_path')
            ->get();

        $queued = 0;
        $unavailable = 0;

        foreach ($files as $file) {
            $kind = $generator->kind($file);

            if ($kind === null) {
                continue;
            }

            if (! $generator->available($kind)) {
                $unavailable++;

                continue;
            }

            GenerateThumbnail::dispatch((string) $file->id, (string) $file->disk_path, true);
            $queued++;
        }

        if ($queued === 0) {
            return $this->toast('warning', $unavailable > 0 ? __('thumbs.unavailable') : __('thumbs.none'));
        }

        if ($unavailable > 0) {
            return $this->toast('warning', trans_choice('thumbs.queued', $queued, ['count' => $queued]).' '.__('thumbs.unavailable'));
        }

        return $this->toast('success', trans_choice('thumbs.queued', $queued, ['count' => $queued]));
    }

    private function toast(string $type, string $message): RedirectResponse
    {
        return back()->with('flash', ['toast' => ['type' => $type, 'message' => $message]]);
    }
}
