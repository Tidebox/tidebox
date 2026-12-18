<?php

namespace App\Listeners;

use App\Events\Files\FileCreated;
use App\Events\Files\FileUpdated;
use App\Models\File;

/**
 * Keeps the cached storage usage honest for every write that goes through
 * Eloquent, whoever makes it: a new file row, or a row whose size or owner
 * changed. Bulk query-builder writes fire no event and call
 * File::flushUsage() themselves.
 */
class FlushStorageUsage
{
    public function handleCreated(FileCreated $event): void
    {
        if ($event->file->type === 'file') {
            File::flushUsage((int) $event->file->user_id);
        }
    }

    public function handleUpdated(FileUpdated $event): void
    {
        $file = $event->file;

        if (! $file->wasChanged(['size', 'user_id'])) {
            return;
        }

        File::flushUsage((int) $file->user_id);

        if ($file->wasChanged('user_id') && $file->getOriginal('user_id') !== null) {
            File::flushUsage((int) $file->getOriginal('user_id'));
        }
    }
}
