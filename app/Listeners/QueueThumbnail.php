<?php

namespace App\Listeners;

use App\Events\Files\FileCreated;
use App\Events\Files\FileUpdated;
use App\Jobs\GenerateThumbnail;
use App\Models\File;
use App\Services\ThumbnailGenerator;
use Throwable;

/**
 * Queues a thumbnail for every new content, however it arrived: a new file
 * row (upload, editor, WebDAV, import, and copies, whose inserter
 * dispatches FileCreated itself) or a row whose blob changed (overwrite,
 * restored version).
 *
 * The job is dispatched after the surrounding transaction commits, so it
 * never runs against a row that is rolled back. Nothing is queued while
 * ThumbnailGenerator::withoutJobs() is running (bulk import), when
 * thumbnails are switched off, or when there is nothing to make.
 */
class QueueThumbnail
{
    public function __construct(private ThumbnailGenerator $generator) {}

    public function handleCreated(FileCreated $event): void
    {
        $this->queue($event->file);
    }

    public function handleUpdated(FileUpdated $event): void
    {
        if ($event->file->wasChanged('disk_path')) {
            $this->queue($event->file);
        }
    }

    private function queue(File $file): void
    {
        if (! ThumbnailGenerator::enabled() || ThumbnailGenerator::jobsSuppressed()) {
            return;
        }

        if ($file->type !== 'file' || ! $file->disk_path || $this->generator->kind($file) === null) {
            return;
        }

        $needsThumb = $file->thumb_path === null && $file->thumb_failed_at === null;

        // A browser-made thumbnail does not make the preview rendition.
        if (! $needsThumb && ! $this->generator->needsRendition($file)) {
            return;
        }

        try {
            GenerateThumbnail::dispatch((string) $file->id, (string) $file->disk_path)->afterCommit();
        } catch (Throwable $e) {
            // The write that triggered this has succeeded; the nightly
            // backfill makes the thumbnail instead.
            report($e);
        }
    }
}
