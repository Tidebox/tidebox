<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Outside production (config app.noindex) every response, whatever route
 * group it comes from (web pages, the mobile API, WebDAV, /up), asks search
 * engines not to index it or follow its links. Registered as global
 * middleware; production is untouched (web pages still get the header from
 * SecurityHeaders, as before).
 */
class NoIndex
{
    public const HEADER_VALUE = 'noindex, nofollow';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (config('app.noindex')) {
            $response->headers->set('X-Robots-Tag', self::HEADER_VALUE);
        }

        return $response;
    }
}
