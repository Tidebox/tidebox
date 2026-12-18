<?php

namespace App\Listeners;

use App\Events\Files\FileSaving;
use App\Services\MediaMetadata;
use Throwable;

/**
 * Keeps files.taken_at in step with the content of every row written
 * through Eloquent (see App\Services\MediaMetadata for the invariant).
 *
 * The date is worked out when a row is inserted and whenever its content
 * (disk_path) or its type (mime_type) changes; renames, stars, moves and
 * trash leave it alone. A date the writer sets itself in the same save
 * wins over the one read from the content. Rows written before this
 * listener existed are filled by tidebox:media-scan.
 *
 * Never fails the write: a capture date is not worth losing an upload for,
 * so errors are reported and the row is saved without one. The handler
 * returns nothing, since false from a "saving" listener would cancel the
 * save.
 */
class SetTakenAt
{
    public function __construct(private readonly MediaMetadata $metadata) {}

    public function handle(FileSaving $event): void
    {
        $file = $event->file;

        try {
            if ($file->exists && ! $file->isDirty(['disk_path', 'mime_type', 'type'])) {
                return;
            }

            if (! MediaMetadata::isMedia($file->type, $file->mime_type)) {
                if ($file->taken_at !== null) {
                    $file->taken_at = null;
                }

                return;
            }

            if ($file->taken_at !== null && $file->isDirty('taken_at')) {
                return;
            }

            $file->taken_at = $this->metadata->captureDate($file);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
