<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When public links are served from their own hostname
 * (tidebox.share_base_url, e.g. https://share.example.org behind a
 * tunnel), that hostname must expose the public share pages and nothing
 * else: no login form, no file manager, no WebDAV.
 *
 * No-op unless tidebox.share_base_url is set and its host differs from
 * the host of APP_URL. The health route /up is registered outside every
 * middleware group and is therefore never restricted.
 */
class RestrictShareHost
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isShareHost($request) && ! $request->routeIs('share.*')) {
            abort(404);
        }

        return $next($request);
    }

    /**
     * Host name of the dedicated share origin, or null when shares are
     * served from the application's own origin.
     */
    public static function shareHost(): ?string
    {
        $share = self::hostOf(config('tidebox.share_base_url'));

        if ($share === null || $share === self::hostOf(config('app.url'))) {
            return null;
        }

        return $share;
    }

    /** Whether the request arrived on the dedicated share host. */
    public static function isShareHost(Request $request): bool
    {
        $share = self::shareHost();

        return $share !== null && strtolower($request->getHost()) === $share;
    }

    private static function hostOf(mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
