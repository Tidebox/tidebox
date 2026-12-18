<?php

namespace App\Exceptions\Users;

use RuntimeException;

/**
 * An admin action on an account that the rules of the installation do
 * not allow (App\Services\Users\AccountManager). $reason is stable for
 * callers that word it their own way (tidebox:user); the message is the
 * translated sentence for the web.
 */
final class AccountActionRefused extends RuntimeException
{
    public const LAST_ADMIN = 'last_admin';

    public const SELF = 'self';

    public const NOT_DISABLED = 'not_disabled';

    public const BEING_DELETED = 'being_deleted';

    public const DISABLED = 'disabled';

    public const EMAIL_TAKEN = 'email_taken';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** The installation would be left without an active admin. */
    public static function lastAdmin(): self
    {
        return new self(self::LAST_ADMIN, __('users.errors.last_admin'));
    }

    /** An admin cannot disable or delete their own account. */
    public static function self(): self
    {
        return new self(self::SELF, __('users.errors.self'));
    }

    /** Only a disabled account can be deleted. */
    public static function notDisabled(): self
    {
        return new self(self::NOT_DISABLED, __('users.errors.not_disabled'));
    }

    /** The account is being deleted: nothing else can change. */
    public static function beingDeleted(): self
    {
        return new self(self::BEING_DELETED, __('users.errors.being_deleted'));
    }

    /** A disabled account gets no password reset link. */
    public static function disabled(): self
    {
        return new self(self::DISABLED, __('users.errors.disabled'));
    }

    /** Another account already has the address (compared ignoring case). */
    public static function emailTaken(): self
    {
        return new self(self::EMAIL_TAKEN, __('users.validation.email_taken'));
    }
}
