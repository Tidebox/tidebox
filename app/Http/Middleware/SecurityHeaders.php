<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline response headers for every web response.
 *
 * HSTS is deliberately not sent on the application's own host: it is
 * reached through tailscale serve on a non-standard port and, on the LAN,
 * over plain HTTP; a cached HSTS entry for the host would lock other
 * services on the same name out. The public share host (RestrictShareHost)
 * is only ever reached over HTTPS and gets it, for that one name.
 *
 * HTML pages also get a nonce-based Content-Security-Policy (tidebox.csp,
 * on by default): every script is same-origin or carries the per-request
 * nonce, and nothing is loaded from another origin (the fonts are bundled,
 * see resources/css/app.css) except the map tiles of the Photos > Map tab,
 * images from tile.openstreetmap.org (MAP_TILES; not on the public share
 * host, whose pages have no map). It is skipped while the
 * Vite dev server runs, whose HMR client needs eval and a websocket on
 * another port.
 */
class SecurityHeaders
{
    /** The OpenStreetMap tile server of the photo map (images only). */
    public const MAP_TILES = 'https://tile.openstreetmap.org';

    private const PERMISSIONS_POLICY = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        self::prepare();

        $response = $next($request);

        // A rendered exception was already finished by App\Support\ErrorPages,
        // which adds the policy to the pages it builds itself; the
        // framework's own error pages must not get one (see apply()).
        return self::apply($request, $response, csp: ! isset($response->exception));
    }

    /**
     * Must run before the response body is rendered: the nonce has to be
     * known when Blade prints the script tags.
     */
    public static function prepare(): void
    {
        if (self::cspEnabled() && Vite::cspNonce() === null) {
            Vite::useCspNonce();
        }
    }

    /**
     * Idempotent, so the exception handler can call it for responses that
     * never travelled through this middleware.
     *
     * @param  bool  $csp  false for responses whose markup is not ours
     */
    public static function apply(Request $request, Response $response, bool $csp = true): Response
    {
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('Referrer-Policy', $request->routeIs('share.*') ? 'no-referrer' : 'same-origin');
        $headers->set('Permissions-Policy', self::PERMISSIONS_POLICY);
        $headers->set('X-Robots-Tag', 'noindex, nofollow');

        // Browsers ignore (and complain about) COOP on origins that are not
        // potentially trustworthy, so it is only sent over HTTPS.
        if ($request->isSecure()) {
            $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        }

        $shareHost = RestrictShareHost::isShareHost($request);

        if ($shareHost && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        if ($csp && self::cspEnabled() && self::isHtml($response) && ($nonce = Vite::cspNonce()) !== null) {
            $headers->set('Content-Security-Policy', self::policy($nonce, mapTiles: ! $shareHost));
        }

        return $response;
    }

    /** The CSP is off while the Vite dev server runs (HMR needs eval and a websocket). */
    public static function cspEnabled(): bool
    {
        return (bool) config('tidebox.csp', true) && ! Vite::isRunningHot();
    }

    /**
     * @param  bool  $mapTiles  allow the photo map's tile images
     */
    public static function policy(string $nonce, bool $mapTiles = true): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:".($mapTiles ? ' '.self::MAP_TILES : ''),
            "media-src 'self' blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-src 'self' blob:",
            "worker-src 'self' blob:",
            "manifest-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }

    private static function isHtml(Response $response): bool
    {
        $type = $response->headers->get('Content-Type');

        // A response that was not prepared yet (one built by the exception
        // handler) has no Content-Type; a plain response then goes out as
        // text/html, while JSON, redirects, files and streams never do.
        if ($type === null) {
            return $response::class === \Illuminate\Http\Response::class
                || $response::class === Response::class;
        }

        return str_starts_with(strtolower($type), 'text/html');
    }
}
