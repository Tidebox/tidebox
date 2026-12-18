<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Response headers of the public share links (/s/{token}/...).
 *
 *  - X-Robots-Tag: a link that leaks into a public page is never indexed,
 *    and search engines never follow what it points to;
 *  - Referrer-Policy no-referrer: the token in the address is never sent
 *    to another site a visitor goes on to;
 *  - Cache-Control private, no-store on pages (HTML and Inertia JSON): an
 *    unlocked password page or a folder listing is never kept by a shared
 *    proxy or in the browser's history cache. File bodies keep their own
 *    validators (ETag, Last-Modified) so byte ranges and revalidation still
 *    work.
 *
 * SecurityHeaders (web group) sends the same robots and referrer values for
 * the share.* routes; this middleware makes the links independent of it.
 *
 * Laravel's middleware priority runs the throttle middleware before the web
 * group's own middleware and before this one: a 429 is rendered by
 * App\Support\ErrorPages (which adds the baseline headers itself), and the
 * password limiter's redirect calls apply() directly.
 */
class PublicShareHeaders
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return self::apply($next($request));
    }

    /**
     * Idempotent, so responses built before this middleware runs (the
     * rate limiters answer earlier in the stack) can be given the same
     * headers.
     */
    public static function apply(Response $response): Response
    {
        $headers = $response->headers;
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
        $headers->set('Referrer-Policy', 'no-referrer');

        if (self::isPage($response)) {
            $headers->set('Cache-Control', 'private, no-store');
            $headers->remove('Expires');
            $headers->remove('Last-Modified');
            $headers->remove('ETag');
        }

        return $response;
    }

    /** An HTML page or an Inertia page object, as opposed to file content or a redirect. */
    private static function isPage(Response $response): bool
    {
        if ($response instanceof BinaryFileResponse
            || $response instanceof StreamedResponse
            || $response instanceof RedirectResponse
            || $response->getStatusCode() === 304) {
            return false;
        }

        if ($response->headers->get('X-Inertia') === 'true') {
            return true;
        }

        $type = $response->headers->get('Content-Type');

        // A plain response that was not prepared yet has no Content-Type and
        // goes out as text/html.
        if ($type === null) {
            return $response::class === \Illuminate\Http\Response::class
                || $response::class === Response::class;
        }

        return str_starts_with(strtolower($type), 'text/html');
    }
}
