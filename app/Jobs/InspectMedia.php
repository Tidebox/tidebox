<?php

namespace App\Jobs;

use App\Models\File;
use App\Services\MediaInspection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Read the metadata of one new photo or video (media_metadata, see
 * docs/photo-metadata.md), on the thumbnails queue, after the write that
 * brought the content has committed. Like GenerateThumbnail it carries
 * the blob it was queued for and does nothing when the row is gone or
 * holds other content by then. A failure is left to the nightly
 * tidebox:media-scan.
 */
class InspectMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $fileId,
        public string $diskPath,
    ) {
        $this->onQueue((string) config('tidebox.thumbnails.queue', 'thumbs'));
    }

    public function handle(MediaInspection $inspection): void
    {
        $file = File::query()->find($this->fileId);

        if ($file === null || $file->disk_path !== $this->diskPath) {
            return;
        }

        $inspection->inspect($file);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['media-metadata', 'file:'.$this->fileId];
    }
}
