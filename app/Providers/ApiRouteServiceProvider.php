<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\RestrictShareHost;
use App\Models\Device;
use App\Services\QuickLogin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

/**
 * Devices, quick sign-in and the mobile API.
 *
 *  - Registers routes/api/v1.php under /api/v1 (names "api.v1.*") outside
 *    the web group: stateless, JSON only, never reachable on the public
 *    share host.
 *  - Defines the rate limiters those routes and routes/web/quick-login.php
 *    use. Every limiter answers 429 with a JSON body carrying the stable
 *    code "too_many_requests".
 *  - Shares the "quickLogin" flag with every Inertia page, so the login
 *    form only offers "Sign in with your phone" when the feature is on.
 */
class ApiRouteServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->configureRateLimiting();

        Inertia::share('quickLogin', fn (): bool => QuickLogin::enabled());

        if (! $this->app->routesAreCached()) {
            Route::middleware([ForceJsonResponse::class, RestrictShareHost::class])
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api/v1.php'));
        }
    }

    private function configureRateLimiting(): void
    {
        // Opening quick sign-in requests (the QR code on the login page).
        RateLimiter::for('quick-login-create', fn (Request $request) => [
            self::json(Limit::perMinute(10)->by('create|'.$request->ip())),
            self::json(Limit::perHour(60)->by('create-hour|'.$request->ip())),
        ]);

        // The waiting browser polls every two seconds.
        RateLimiter::for('quick-login-poll', fn (Request $request) => self::json(
            Limit::perMinute(90)->by('poll|'.$request->ip().'|'.($request->hasSession() ? $request->session()->getId() : '')),
        ));

        // The approval page on the phone.
        RateLimiter::for('quick-login-page', fn (Request $request) => Limit::perMinute(60)->by('page|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('quick-login-approve', fn (Request $request) => Limit::perMinute(20)->by('approve|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Pairing: a code is 160 bits, so this only keeps the noise down.
        RateLimiter::for('device-pair', fn (Request $request) => [
            self::json(Limit::perMinute(10)->by('pair|'.$request->ip())),
            self::json(Limit::perHour(60)->by('pair-hour|'.$request->ip())),
        ]);

        // Everything a paired device does.
        RateLimiter::for('device-api', function (Request $request) {
            $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);

            return self::json(Limit::perMinute(120)->by(
                $device instanceof Device ? 'device|'.$device->getKey() : 'device-ip|'.$request->ip(),
            ));
        });

        // Bytes: content, thumbnails, previews, version content, uploads
        // (opening, chunks, HEADs, finalizing). A thumbnail grid or a camera
        // backup makes many small requests; they are counted apart from the
        // JSON calls.
        RateLimiter::for('device-transfer', function (Request $request) {
            $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);

            return self::json(Limit::perMinute(1200)->by(
                $device instanceof Device ? 'device-transfer|'.$device->getKey() : 'device-transfer-ip|'.$request->ip(),
            ));
        });

        // Signed links (no token): per device the link was made for, as
        // named in the signed URL (the signature is checked first).
        RateLimiter::for('device-signed', fn (Request $request) => self::json(Limit::perMinute(600)->by(
            'device-signed|'.(is_string($request->query('device')) ? $request->query('device') : $request->ip()),
        )));

        // The capabilities document is read without a token.
        RateLimiter::for('capabilities', fn (Request $request) => self::json(
            Limit::perMinute(30)->by('capabilities|'.$request->ip()),
        ));

        // Approving and denying from the app; with the id alone a wrong
        // match number is a guess, so keep these few.
        RateLimiter::for('device-approve', function (Request $request) {
            $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);

            return self::json(Limit::perMinute(10)->by(
                $device instanceof Device ? 'device-approve|'.$device->getKey() : 'device-approve-ip|'.$request->ip(),
            ));
        });
    }

    private static function json(Limit $limit): Limit
    {
        return $limit->response(fn (Request $request, array $headers) => response()->json([
            'code' => 'too_many_requests',
            'message' => 'Too many requests. Try again later.',
        ], 429, $headers));
    }
}
