<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\LoginRequest;
use App\Services\QuickLogin;
use App\Support\QrCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Fortify;

/**
 * The signed-out browser's side of quick sign-in ("Sign in with your
 * phone" on the login page): open a request, show its QR code, poll until
 * a phone approved or denied it.
 *
 * Only the browser session that opened a request may poll it: the session
 * keeps the request id and a random key, the row keeps the key's hash.
 * Answers are JSON with a stable "status" or "code".
 */
class QuickLoginController extends Controller
{
    /** Session entry: {id, key} of the request this browser is waiting for. */
    public const SESSION_KEY = 'quick_login';

    /** Seconds between two polls, as the browser is told to do. */
    public const POLL_INTERVAL = 2;

    public function __construct(private readonly QuickLogin $quickLogin) {}

    public function store(Request $request): JsonResponse
    {
        if (! QuickLogin::enabled()) {
            return $this->error('quick_login_disabled', 'Quick sign-in is turned off on this server.', 404);
        }

        // A new code replaces the one this browser was showing.
        $previous = $request->session()->get(self::SESSION_KEY);

        if (is_array($previous) && is_string($previous['id'] ?? null)) {
            $this->quickLogin->abandon($previous['id']);
        }

        $request->session()->forget(self::SESSION_KEY);

        if ($this->quickLogin->busy()) {
            return $this->error('busy', 'Too many sign-in requests are waiting. Try again in a few minutes.', 429, ['Retry-After' => (string) LoginRequest::TTL]);
        }

        // The e-mail already typed into the login form, if any, binds the
        // request to that account. The answer is the same whether or not
        // the address has an account, so this probes nothing.
        $boundTo = $this->quickLogin->accountFor($request->input('email'));

        [$loginRequest, $secret, $sessionKey] = $this->quickLogin->start($request->ip(), $request->userAgent(), $boundTo);

        $request->session()->put(self::SESSION_KEY, ['id' => $loginRequest->id, 'key' => $sessionKey]);

        $url = route('quick-login.approval.show', ['secret' => $secret]);

        return response()->json([
            'id' => $loginRequest->id,
            'url' => $url,
            'qr' => QrCode::dataUri($url),
            'match_number' => $loginRequest->match_number,
            'expires_at' => $loginRequest->expires_at->toIso8601String(),
            'expires_in' => $loginRequest->secondsLeft(),
            'poll_interval' => self::POLL_INTERVAL,
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * Poll. Statuses: pending, denied, expired, consumed (someone else
     * already used it: never happens for the rightful browser), and
     * signed_in with the address to go to.
     */
    public function show(Request $request, string $loginRequest): JsonResponse
    {
        $binding = $request->session()->get(self::SESSION_KEY);

        if (! is_array($binding) || ($binding['id'] ?? null) !== $loginRequest || ! is_string($binding['key'] ?? null)) {
            return $this->error('login_request_not_found', 'This browser has no such sign-in request.', 404);
        }

        $row = LoginRequest::query()->find($loginRequest);

        if ($row === null || ! hash_equals($row->session_hash, hash('sha256', $binding['key']))) {
            $request->session()->forget(self::SESSION_KEY);

            return $this->error('login_request_not_found', 'This browser has no such sign-in request.', 404);
        }

        if ($row->status === LoginRequest::APPROVED) {
            $user = $this->quickLogin->consume($row, $binding['key']);
            $request->session()->forget(self::SESSION_KEY);

            if ($user === null) {
                return $this->status(LoginRequest::EXPIRED);
            }

            // A complete sign-in, like a passkey: the approving phone is
            // already an authenticated device, so no two-factor challenge.
            Auth::guard(config('fortify.guard', 'web'))->login($user, remember: true);
            $request->session()->regenerate();
            $request->session()->forget(['login.id', 'login.remember']);

            return response()->json([
                'status' => 'signed_in',
                'redirect' => redirect()->intended(Fortify::redirects('login'))->getTargetUrl(),
            ], 200, ['Cache-Control' => 'no-store']);
        }

        $this->quickLogin->markExpired($row);
        $status = $row->effectiveStatus();

        if ($status !== LoginRequest::PENDING) {
            $request->session()->forget(self::SESSION_KEY);

            return $this->status($status);
        }

        return response()->json([
            'status' => LoginRequest::PENDING,
            'expires_at' => $row->expires_at->toIso8601String(),
            'expires_in' => $row->secondsLeft(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** The browser gave up (closed the panel or went back to the password form). */
    public function destroy(Request $request, string $loginRequest): JsonResponse
    {
        $binding = $request->session()->get(self::SESSION_KEY);

        if (is_array($binding) && ($binding['id'] ?? null) === $loginRequest) {
            $this->quickLogin->abandon($loginRequest);
            $request->session()->forget(self::SESSION_KEY);
        }

        return response()->json(['status' => LoginRequest::EXPIRED], 200, ['Cache-Control' => 'no-store']);
    }

    private function status(string $status): JsonResponse
    {
        return response()->json(['status' => $status], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function error(string $code, string $message, int $status, array $headers = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
