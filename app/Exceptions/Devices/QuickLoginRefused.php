<?php

namespace App\Exceptions\Devices;

use RuntimeException;

/**
 * A quick sign-in or pairing step that cannot be done. Carries a stable
 * machine code (documented in docs/mobile-api.md) and the HTTP status the
 * API answers with; the message is English and meant for logs and curl.
 */
class QuickLoginRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  extra fields for the JSON answer
     *                                         (next to code and message)
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status = 409,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('login_request_not_found', 'There is no such sign-in request.', 404);
    }

    public static function expired(): self
    {
        return new self('login_request_expired', 'The sign-in request has expired.', 410);
    }

    public static function alreadyDecided(string $status): self
    {
        return new self('login_request_'.$status, "The sign-in request is already {$status}.", 409);
    }

    public static function matchRequired(): self
    {
        return new self('match_number_required', 'Type the two-digit number shown in the browser.', 422);
    }

    /**
     * A wrong match number. The answer says whether the request is still
     * open ("status": "pending", with the attempts left) or was denied by
     * this attempt ("status": "denied", "attempts_left": 0).
     */
    public static function matchMismatch(bool $denied, int $attemptsLeft = 0): self
    {
        $details = $denied
            ? ['status' => 'denied', 'attempts_left' => 0]
            : ['status' => 'pending', 'attempts_left' => max(0, $attemptsLeft)];

        return $denied
            ? new self('match_number_mismatch', 'Wrong number: the sign-in request was denied. Show a new code in the browser.', 422, $details)
            : new self('match_number_mismatch', 'The number does not match the one shown in the browser.', 422, $details);
    }

    /**
     * The browser that opened the request asked for another account (the
     * e-mail typed on its login page), so this account cannot approve it.
     */
    public static function otherAccount(): self
    {
        return new self('login_request_other_account', 'This sign-in request is for a different account.', 403);
    }

    public static function disabled(): self
    {
        return new self('quick_login_disabled', 'Quick sign-in is turned off on this server.', 404);
    }
}
