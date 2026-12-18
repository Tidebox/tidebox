<?php

namespace App\Services;

use App\Exceptions\Devices\QuickLoginRefused;
use App\Models\Device;
use App\Models\LoginRequest;
use App\Models\User;
use App\Support\UserAgentSummary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Quick sign-in: every state change of a LoginRequest goes through here,
 * each one inside a transaction that locks the row, so an approval, a
 * denial, an expiry and the browser's poll can never overtake each other.
 */
final class QuickLogin
{
    /** Feature switch; no config file declares it, so the default applies. */
    public static function enabled(): bool
    {
        return (bool) config('tidebox.quick_login', true);
    }

    /**
     * The account an e-mail typed on the login page belongs to, or null.
     * Case-insensitive; anything that is not a plausible address is
     * ignored. The caller must not tell the browser whether an account was
     * found (that would let anyone probe which addresses have accounts).
     */
    public function accountFor(mixed $email): ?User
    {
        if (! is_string($email)) {
            return null;
        }

        $email = trim($email);

        if ($email === '' || mb_strlen($email) > 255 || ! str_contains($email, '@')) {
            return null;
        }

        return User::query()->where('email', $email)->first()
            ?? User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
    }

    /**
     * Open a request for a signed-out browser. With $boundTo (the login
     * page already had that account's e-mail typed in) only that account
     * can see the request in the app's pending list and approve it.
     *
     * @return array{0: LoginRequest, 1: string, 2: string} the request, the
     *                                                      secret for the QR
     *                                                      code and the key
     *                                                      the browser
     *                                                      session keeps
     */
    public function start(?string $ip, ?string $userAgent, ?User $boundTo = null): array
    {
        $secret = LoginRequest::generateSecret();
        $sessionKey = Str::random(64);

        $loginRequest = new LoginRequest;
        $loginRequest->secret_hash = LoginRequest::hashSecret($secret);
        $loginRequest->session_hash = hash('sha256', $sessionKey);
        $loginRequest->match_number = random_int(10, 99);
        $loginRequest->ip = $ip === null || trim($ip) === '' ? null : substr(trim($ip), 0, 45);
        $loginRequest->user_agent = UserAgentSummary::clean($userAgent);
        $loginRequest->status = LoginRequest::PENDING;
        $loginRequest->user_id = $boundTo === null ? null : (int) $boundTo->getKey();
        $loginRequest->expires_at = now()->addSeconds(LoginRequest::TTL);
        $loginRequest->save();

        return [$loginRequest, $secret, $sessionKey];
    }

    /** Whether too many requests are waiting at once (a flood from many addresses). */
    public function busy(): bool
    {
        return LoginRequest::query()->waiting()->count() >= LoginRequest::MAX_PENDING;
    }

    /** Give up a pending request (the browser asked for a new code). */
    public function abandon(string $id): void
    {
        LoginRequest::query()
            ->whereKey($id)
            ->where('status', LoginRequest::PENDING)
            ->update(['status' => LoginRequest::EXPIRED, 'updated_at' => now()]);
    }

    /**
     * Approve a request: the browser that created it is signed in to the
     * approving account on its next poll.
     *
     * With $requireMatch (an app approving a request it picked from the
     * pending list, without the secret) the two-digit number shown in the
     * browser must be given, and there is exactly one attempt: a wrong
     * number denies the request at once
     * (LoginRequest::MAX_FAILED_MATCHES_BY_ID). Without it (the secret was
     * presented) a number that is sent is still checked, and the request
     * is denied after LoginRequest::MAX_FAILED_MATCHES wrong ones. Every
     * wrong number is counted on the row and written to the log.
     *
     * A request bound to another account is refused (otherAccount).
     *
     * @throws QuickLoginRefused
     */
    public function approve(LoginRequest $loginRequest, User $user, ?Device $device = null, ?int $matchNumber = null, bool $requireMatch = false): LoginRequest
    {
        if ($requireMatch && $matchNumber === null) {
            throw QuickLoginRefused::matchRequired();
        }

        // A disabled account cannot be signed in to (its sessions and
        // devices are refused before they get here anyway).
        if ($user->isDisabled()) {
            throw QuickLoginRefused::otherAccount();
        }

        $userId = (int) $user->getKey();
        $allowed = $requireMatch ? LoginRequest::MAX_FAILED_MATCHES_BY_ID : LoginRequest::MAX_FAILED_MATCHES;

        /** @var array{0: LoginRequest|null, 1: QuickLoginRefused|null} $outcome */
        $outcome = DB::transaction(function () use ($loginRequest, $userId, $device, $matchNumber, $allowed, $requireMatch): array {
            $row = $this->lock($loginRequest);

            if ($row->isForAnotherAccount($userId)) {
                return [null, QuickLoginRefused::otherAccount()];
            }

            if ($refusal = $this->undecidable($row)) {
                return [null, $refusal];
            }

            if ($matchNumber !== null && $matchNumber !== $row->match_number) {
                $row->failed_matches = min(255, $row->failed_matches + 1);
                // By id, the first wrong number ends the request whatever
                // happened before; with the secret, after a few of them.
                $denied = $requireMatch || $row->failed_matches >= $allowed;

                if ($denied) {
                    $row->status = LoginRequest::DENIED;
                    $row->decided_at = now();
                }

                $row->save();

                Log::warning('Quick sign-in: wrong match number.', [
                    'login_request' => $row->id,
                    'user' => $userId,
                    'device' => $device?->getKey(),
                    'by' => $requireMatch ? 'id' : 'secret',
                    'attempt' => $row->failed_matches,
                    'denied' => $denied,
                ]);

                // Saved first, refused after the commit.
                return [null, QuickLoginRefused::matchMismatch($denied, $allowed - $row->failed_matches)];
            }

            $row->status = LoginRequest::APPROVED;
            $row->user_id = $userId;
            $row->approved_by_device_id = $device?->getKey();
            $row->decided_at = now();
            $row->save();

            return [$row, null];
        });

        [$row, $refusal] = $outcome;

        if ($refusal !== null) {
            throw $refusal;
        }

        return $row;
    }

    /**
     * Deny a request: the browser shows the refusal on its next poll.
     *
     * @throws QuickLoginRefused
     */
    public function deny(LoginRequest $loginRequest): LoginRequest
    {
        /** @var array{0: LoginRequest|null, 1: QuickLoginRefused|null} $outcome */
        $outcome = DB::transaction(function () use ($loginRequest): array {
            $row = $this->lock($loginRequest);

            if ($row->status === LoginRequest::DENIED) {
                return [$row, null];
            }

            if ($refusal = $this->undecidable($row)) {
                return [null, $refusal];
            }

            $row->status = LoginRequest::DENIED;
            $row->decided_at = now();
            $row->save();

            return [$row, null];
        });

        [$row, $refusal] = $outcome;

        if ($refusal !== null) {
            throw $refusal;
        }

        return $row;
    }

    /**
     * The browser picks up an approved request. Returns the account to sign
     * in, exactly once; null when the request is not (or no longer)
     * approved, was not made by this browser session, or the account is
     * gone.
     */
    public function consume(LoginRequest $loginRequest, string $sessionKey): ?User
    {
        return DB::transaction(function () use ($loginRequest, $sessionKey): ?User {
            $row = LoginRequest::query()->whereKey($loginRequest->getKey())->lockForUpdate()->first();

            if ($row === null || ! hash_equals($row->session_hash, hash('sha256', $sessionKey))) {
                return null;
            }

            if (! $row->canBeConsumed()) {
                if ($row->status === LoginRequest::APPROVED) {
                    $row->status = LoginRequest::EXPIRED;
                    $row->save();
                }

                return null;
            }

            $user = $row->user_id === null ? null : User::query()->find($row->user_id);

            // Disabled since the approval: no sign-in.
            if ($user?->isDisabled()) {
                $user = null;
            }

            $row->status = $user === null ? LoginRequest::EXPIRED : LoginRequest::CONSUMED;
            $row->consumed_at = $user === null ? null : now();
            $row->save();

            return $user;
        });
    }

    /** Write down that a pending request ran out of time (only when it did). */
    public function markExpired(LoginRequest $loginRequest): void
    {
        if ($loginRequest->status === LoginRequest::PENDING && $loginRequest->isExpired()) {
            LoginRequest::query()
                ->whereKey($loginRequest->getKey())
                ->where('status', LoginRequest::PENDING)
                ->update(['status' => LoginRequest::EXPIRED, 'updated_at' => now()]);

            $loginRequest->status = LoginRequest::EXPIRED;
        }
    }

    private function lock(LoginRequest $loginRequest): LoginRequest
    {
        $row = LoginRequest::query()->whereKey($loginRequest->getKey())->lockForUpdate()->first();

        if ($row === null) {
            throw QuickLoginRefused::notFound();
        }

        return $row;
    }

    /** Why a locked row cannot be approved or denied any more, or null. */
    private function undecidable(LoginRequest $row): ?QuickLoginRefused
    {
        if ($row->status === LoginRequest::PENDING && $row->isExpired()) {
            $row->status = LoginRequest::EXPIRED;
            $row->save();

            return QuickLoginRefused::expired();
        }

        if ($row->status === LoginRequest::EXPIRED) {
            return QuickLoginRefused::expired();
        }

        if ($row->status !== LoginRequest::PENDING) {
            return QuickLoginRefused::alreadyDecided($row->status);
        }

        return null;
    }
}
