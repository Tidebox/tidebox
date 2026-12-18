<?php

namespace App\Exceptions\Api;

use RuntimeException;
use Throwable;

/**
 * An answer of the mobile API that is not a success: rendered by
 * App\Support\ApiErrors as {code, message, ...extra} with the given
 * status. Controllers throw it for conditions that have no domain
 * exception of their own (a stale precondition, an item not in the trash,
 * a malformed cursor).
 */
class ApiProblem extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  more fields of the JSON answer
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** 400 invalid_cursor: the cursor is malformed or was made for other parameters. */
    public static function invalidCursor(): self
    {
        return new self(400, 'invalid_cursor', 'The cursor is not valid for this request. Start again without it.');
    }

    /** 412 precondition_failed with the current state of the item(s). */
    public static function preconditionFailed(array $extra): self
    {
        return new self(412, 'precondition_failed', 'The item was changed meanwhile; nothing was done.', $extra);
    }

    public static function notFound(string $message = 'No such item.'): self
    {
        return new self(404, 'not_found', $message);
    }

    /**
     * 403 permission_denied: an item another account shared with the user
     * (people sharing), reachable, but not for this action.
     */
    public static function permissionDenied(string $message = 'This item is shared with you, but not for this action.'): self
    {
        return new self(403, 'permission_denied', $message);
    }

    public static function trashed(string $message = 'The item is in the trash. Restore it first.'): self
    {
        return new self(409, 'trashed', $message);
    }
}
