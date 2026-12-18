<?php

namespace App\Listeners;

use App\Events\Files\FileCreated;
use App\Events\Files\FileUpdated;
use App\Jobs\InspectMedia;
use App\Models\File;
use App\Services\MediaMetadata;
use App\Services\ThumbnailGenerator;
use Throwable;

/**
 * Queues the metadata of every new photo or video content (upload, editor,
 * WebDAV, copies, overwrite, restored version), as QueueThumbnail does for
 * thumbnails: after the transaction commits, never during a bulk import
 * (tidebox:media-scan fills those), and never failing the write.
 */
class QueueMediaInspection
{
    public function handleCreated(FileCreated $event): void
    {
        $this->queue($event->file);
    }

    public function handleUpdated(FileUpdated $event): void
    {
        if ($event->file->wasChanged(['disk_path', 'mime_type'])) {
            $this->queue($event->file);
        }
    }

    private function queue(File $file): void
    {
        if (ThumbnailGenerator::jobsSuppressed() || ! $file->disk_path
            || ! MediaMetadata::isMedia($file->type, $file->mime_type)) {
            return;
        }

        try {
            InspectMedia::dispatch((string) $file->id, (string) $file->disk_path)->afterCommit();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
