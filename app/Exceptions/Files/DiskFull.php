<?php

namespace App\Exceptions\Files;

use Throwable;

/**
 * The disk that holds the blobs (or the scratch directory in front of it)
 * would drop below the reserve the server keeps free
 * (tidebox.min_free_disk_bytes). Nothing was stored: the bytes written
 * so far were deleted again.
 *
 * It is an UploadRejected with status 507 and the code "disk_full", so the
 * upload API answers it like the up-front free-space check; WebDAV answers
 * 507 Insufficient Storage and a copy fails with CopyFailed::NO_SPACE.
 */
class DiskFull extends UploadRejected
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(507, 'disk_full', [], $previous);
    }
}
