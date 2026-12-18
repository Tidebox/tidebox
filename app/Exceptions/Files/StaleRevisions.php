<?php

namespace App\Exceptions\Files;

use RuntimeException;
use Throwable;

/**
 * Items of a request had another rev than the client expected
 * (expected_revs of the mobile API): nothing was changed.
 */
class StaleRevisions extends RuntimeException
{
    /**
     * @param  list<string>  $ids  the items whose rev did not match
     */
    public function __construct(public readonly array $ids, ?Throwable $previous = null)
    {
        parent::__construct('Items were changed meanwhile; nothing was done.', 0, $previous);
    }
}
