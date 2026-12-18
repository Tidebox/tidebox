<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The mobile API always answers JSON, also when a client (curl without
 * -H 'Accept: application/json', for instance) does not ask for it:
 * validation errors, 404s and 405s are then rendered as JSON by the
 * framework instead of as HTML pages or redirects.
 *
 * JSON answers are never cached (Cache-Control: no-store, private). The
 * byte endpoints (content, thumbnails, previews, version content) set
 * their own caching headers, which are left alone: an immutable thumbnail
 * must stay cacheable.
 */
class ForceJsonResponse
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return $response;
        }

        if ($response instanceof JsonResponse || ! $response->headers->has('Cache-Control') || $response->getStatusCode() === 204) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
