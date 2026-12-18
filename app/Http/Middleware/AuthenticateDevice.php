<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for the mobile API (/api/v1). Stateless: no
 * session, no cookies, no CSRF. The device is put on the request as the
 * "device" attribute and its user becomes the authenticated user for this
 * request only.
 *
 * Failed attempts are counted per IP: after FAILURES_ALLOWED of them in
 * FAILURE_WINDOW seconds the address gets 429 until the window passes.
 *
 * Implements AuthenticatesRequests so the framework's middleware priority
 * runs it before the throttle (whose limiter is keyed by the device).
 */
class AuthenticateDevice implements AuthenticatesRequests
{
    public const ATTRIBUTE = 'device';

    public const FAILURES_ALLOWED = 20;

    public const FAILURE_WINDOW = 300;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limiterKey = 'device-auth-failures:'.$request->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, self::FAILURES_ALLOWED)) {
            $retryAfter = RateLimiter::availableIn($limiterKey);

            return response()->json([
                'code' => 'too_many_requests',
                'message' => 'Too many failed attempts. Try again later.',
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        $device = Device::findByToken($request->bearerToken());

        if ($device === null) {
            RateLimiter::hit($limiterKey, self::FAILURE_WINDOW);

            return self::unauthenticated('unauthenticated', 'A valid device token is required.');
        }

        if ($device->isRevoked()) {
            return self::unauthenticated('device_revoked', 'This device was removed from the account. Pair it again.');
        }

        $user = $device->user;

        if ($user === null) {
            return self::unauthenticated('unauthenticated', 'A valid device token is required.');
        }

        // An admin disabled the account: refused while it stays disabled.
        // 403, not 401: the token is good and the pairing is kept, so the
        // app must not treat it as removed (it works again once the account
        // is enabled). Not a failed attempt either.
        if ($user->isDisabled()) {
            return response()->json([
                'code' => 'account_disabled',
                'message' => __('users.device_disabled'),
            ], 403);
        }

        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(self::ATTRIBUTE, $device);

        $device->markUsed($request->ip());

        return $next($request);
    }

    /** The device of an authenticated API request. */
    public static function device(Request $request): Device
    {
        $device = $request->attributes->get(self::ATTRIBUTE);

        abort_unless($device instanceof Device, 401);

        return $device;
    }

    private static function unauthenticated(string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], 401, [
            'WWW-Authenticate' => 'Bearer realm="Tidebox"',
        ]);
    }
}
