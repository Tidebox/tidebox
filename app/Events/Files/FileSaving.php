<?php

namespace App\Events\Files;

use App\Models\File;

/**
 * Fired before a file or folder row is written (insert or update). Listeners may still change attributes on the model.
 */
class FileSaving
{
    public function __construct(public File $file) {}
}
