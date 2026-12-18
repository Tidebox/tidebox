<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * A request of the resumable upload protocol that cannot be served as it
 * is. $reason is the stable machine code the client acts on (for example
 * "offset_mismatch", whose $extra carries the offset the server has),
 * $status the HTTP status that goes with it. The message is the
 * translation of uploads.<reason>.
 */
class UploadRejected extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  more fields for the JSON answer
     */
    public function __construct(
        public readonly int $status,
        public readonly string $reason,
        public readonly array $extra = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct(__('uploads.'.$reason, self::scalars($extra)), 0, $previous);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, scalar>
     */
    private static function scalars(array $extra): array
    {
        return array_filter($extra, fn ($value) => is_scalar($value));
    }
}
