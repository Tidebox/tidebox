<?php

namespace App\Jobs;

use App\Models\File;
use App\Services\ThumbnailGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Make the thumbnail (and, for a large image, the preview rendition) of one
 * file, on the "thumbs" queue.
 *
 * The job carries the blob path it was queued for and does nothing when
 * the row is gone or holds other content by the time it runs: the content
 * that replaced it queued a job of its own. A converter that fails marks
 * the row (files.thumb_failed_at) and the job ends normally; a missing tool
 * leaves the row pending for the nightly backfill. Only problems of the
 * machine (a disk that cannot be written) fail the job.
 */
class GenerateThumbnail implements ShouldQueue
{
    use Queueable;

    /** One attempt: a failing converter fails again, the backfill retries later. */
    public int $tries = 1;

    /** Seconds; set from the converter timeout (a video may need two runs). */
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /**
     * @param  bool  $force  regenerate: replace an existing thumbnail and try again after a failure
     */
    public function __construct(
        public string $fileId,
        public string $diskPath,
        public bool $force = false,
    ) {
        $this->onQueue((string) config('tidebox.thumbnails.queue', 'thumbs'));
        $this->timeout = max(80, 2 * (int) config('tidebox.thumbnails.timeout', 60) + 20);
    }

    public function handle(ThumbnailGenerator $generator): void
    {
        if (! ThumbnailGenerator::enabled()) {
            return;
        }

        $file = File::query()->find($this->fileId);

        if ($file === null || $file->isFolder() || $file->disk_path !== $this->diskPath) {
            return;
        }

        $generator->process($file, retry: $this->force, replace: $this->force);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['thumbnail', 'file:'.$this->fileId];
    }
}
