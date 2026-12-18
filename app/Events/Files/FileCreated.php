<?php

namespace App\Events\Files;

use App\Models\File;

/**
 * Fired after a file or folder row was inserted. Code that inserts rows without Eloquent dispatches it itself.
 */
class FileCreated
{
    public function __construct(public File $file) {}
}
