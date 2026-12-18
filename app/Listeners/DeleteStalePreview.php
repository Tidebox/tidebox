<?php

namespace App\Listeners;

use App\Events\Files\FileUpdated;
use App\Models\File;
use App\Services\ThumbnailGenerator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * When a file gets new content, the preview rendition of the content it
 * had goes away (after commit, and only when no file row holds that blob
 * any more). The old blob may live on as a version; if that version is
 * restored, the thumbnail job makes its rendition again.
 *
 * Permanent deletes are bulk statements without events: their renditions
 * are removed by `tidebox:thumbs --prune-previews`, which the nightly
 * schedule runs.
 */
class DeleteStalePreview
{
    public function handleUpdated(FileUpdated $event): void
    {
        $file = $event->file;

        if (! $file->wasChanged('disk_path')) {
            return;
        }

        $old = $file->getOriginal('disk_path');

        if (! is_string($old) || $old === '') {
            return;
        }

        $userId = (int) $file->getOriginal('user_id');

        DB::afterCommit(function () use ($old, $userId): void {
            try {
                if (File::query()->where('disk_path', $old)->exists()) {
                    return;
                }
            } catch (Throwable $e) {
                // Without the check nothing is deleted.
                report($e);

                return;
            }

            ThumbnailGenerator::deleteRenditionOf($userId, $old);
        });
    }
}
