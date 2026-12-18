<?php

namespace App\Events\Files;

use App\Models\File;

/**
 * Fired after a file or folder row was updated through Eloquent. Bulk query-builder updates do not fire it.
 */
class FileUpdated
{
    public function __construct(public File $file) {}
}
