<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Devices\QuickLoginRefused;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\LoginRequest;
use App\Models\User;
use App\Services\QuickLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Quick sign-in from the app.
 *
 * A request is addressed either by its secret (scanned from the QR code)
 * or by its id (from the pending list). The secret proves the phone saw
 * the browser's screen; with the id alone the app must also send the
 * two-digit match number the browser shows, and it gets exactly one try:
 * a wrong number denies the request.
 *
 * Without the secret the app only ever learns how old a request is and
 * the browser family; the IP address, the system and the full
 * User-Agent come with the secret or after the correct match number.
 *
 * A request opened on a login page where an account's e-mail was typed is
 * bound to that account: other accounts do not see it in the pending
 * list, and by id it does not exist for them. Unbound requests are seen
 * by every paired device only while the installation has exactly one
 * account; with more, they are reached by their secret alone.
 */
class LoginRequestsController extends Controller
{
    /** Most entries the pending list returns. */
    public const PENDING_LIMIT = 10;

    public function __construct(private readonly QuickLogin $quickLogin) {}

    public function pending(Request $request): JsonResponse
    {
        if (! QuickLogin::enabled()) {
            return self::refused(QuickLoginRefused::disabled());
        }

        $userId = self::userId($request);

        $requests = LoginRequest::query()
            ->waiting()
            ->visibleTo($userId)
            ->orderByDesc('created_at')
            ->limit(self::PENDING_LIMIT)
            ->get()
            ->map(fn (LoginRequest $row): array => $row->summary($userId))
            ->values()
            ->all();

        return response()->json(['login_requests' => $requests]);
    }

    /**
     * Who is asking, for the confirmation screen after scanning. Only by
     * secret: the match number is part of the answer, and the id alone
     * (from the pending list) must not reveal it.
     */
    public function show(Request $request, string $loginRequest): JsonResponse
    {
        if (! QuickLogin::enabled()) {
            return self::refused(QuickLoginRefused::disabled());
        }

        $row = LoginRequest::findBySecret($loginRequest);

        if ($row === null) {
            return self::refused(QuickLoginRefused::notFound());
        }

        // Opened for another account's e-mail (or approved by another
        // account): nothing to show, and nothing this device could approve.
        if ($row->isForAnotherAccount(self::userId($request))) {
            return self::refused(QuickLoginRefused::otherAccount());
        }

        $this->quickLogin->markExpired($row);
        $status = $row->effectiveStatus();
        $details = $row->describe();

        if ($status === LoginRequest::PENDING) {
            $details['match_number'] = $row->match_number;
        }

        return response()->json([
            'status' => $status,
            'login_request' => $details,
        ]);
    }

    public function approve(Request $request, string $loginRequest): JsonResponse
    {
        if (! QuickLogin::enabled()) {
            return self::refused(QuickLoginRefused::disabled());
        }

        $match = $request->input('match_number');

        if ($match !== null && (! is_scalar($match) || preg_match('/\A\s*\d{1,3}\s*\z/', (string) $match) !== 1)) {
            return response()->json([
                'code' => 'validation_failed',
                'message' => 'The match number must be the two digits shown in the browser.',
                'errors' => ['match_number' => ['The match number must be the two digits shown in the browser.']],
            ], 422);
        }

        /** @var User $user */
        $user = $request->user();

        [$row, $bySecret] = $this->find($loginRequest, (int) $user->getKey());

        if ($row === null) {
            return self::refused(QuickLoginRefused::notFound());
        }

        $device = AuthenticateDevice::device($request);

        try {
            $row = $this->quickLogin->approve(
                $row,
                $user,
                $device,
                $match === null ? null : (int) trim((string) $match),
                requireMatch: ! $bySecret,
            );
        } catch (QuickLoginRefused $refused) {
            // By id, a request of another account does not exist for this
            // device (find() already filters it; this covers a race).
            if (! $bySecret && $refused->reason === 'login_request_other_account') {
                return self::refused(QuickLoginRefused::notFound());
            }

            return self::refused($refused);
        }

        return response()->json([
            'status' => $row->status,
            'login_request' => $row->describe(),
        ]);
    }

    public function deny(Request $request, string $loginRequest): JsonResponse
    {
        if (! QuickLogin::enabled()) {
            return self::refused(QuickLoginRefused::disabled());
        }

        // By secret anyone paired with this server may deny (the secret
        // proves the phone saw the browser); by id only the account the
        // request is bound to, or, on a one-account installation, any
        // device while it is bound to nobody.
        [$row] = $this->find($loginRequest, self::userId($request));

        if ($row === null) {
            return self::refused(QuickLoginRefused::notFound());
        }

        try {
            $row = $this->quickLogin->deny($row);
        } catch (QuickLoginRefused $refused) {
            return self::refused($refused);
        }

        return response()->json([
            'status' => $row->status,
            'login_request' => $row->describe(),
        ]);
    }

    /**
     * By id, a request bound to (or approved by) another account is not
     * found: the id alone proves nothing, and the pending list never
     * showed it to this device. Neither is an unbound one while the
     * installation has more than one account (LoginRequest::isVisibleTo).
     *
     * @return array{0: LoginRequest|null, 1: bool} the request and whether
     *                                              it was found by secret
     */
    private function find(string $key, int $userId): array
    {
        if (Str::isUuid($key)) {
            $row = LoginRequest::query()->find(strtolower($key));

            if ($row !== null && ! $row->isVisibleTo($userId)) {
                $row = null;
            }

            return [$row, false];
        }

        return [LoginRequest::findBySecret($key), true];
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->user();

        return (int) $user->getKey();
    }

    private static function refused(QuickLoginRefused $refused): JsonResponse
    {
        return response()->json([
            'code' => $refused->reason,
            'message' => $refused->getMessage(),
            ...$refused->details,
        ], $refused->status);
    }
}
