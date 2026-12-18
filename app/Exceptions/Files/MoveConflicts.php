<?php

namespace App\Exceptions\Files;

use Throwable;

/**
 * A move was asked to stop on name clashes and found some. Nothing was
 * moved. Each entry describes the item that was to be moved and the live
 * item that already has its name in the destination:
 *
 *   id, name, type, size, modified_at            the item being moved
 *   existing: {id, type, size, modified_at}      the one in the way
 */
class MoveConflicts extends NameConflict
{
    /**
     * @param  list<array<string, mixed>>  $conflicts
     */
    public function __construct(public readonly array $conflicts, ?Throwable $previous = null)
    {
        parent::__construct('name_conflict', $previous);

        $this->message = __('tree.move_conflict');
    }
}
