<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A thumbnail or preview rendition could not be made from this content:
 * the converter failed, timed out or produced nothing usable, or the
 * content is out of the bounds the generator accepts. It is a property of
 * the content, so the row is marked (files.thumb_failed_at) and not tried
 * again until the content changes or a retry is asked for.
 *
 * Problems of the machine (the thumbnail disk cannot be written, the blob
 * store is unavailable) are other exceptions and leave the row pending.
 */
class ThumbnailFailed extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
