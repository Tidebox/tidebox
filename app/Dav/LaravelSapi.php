<?php

namespace App\Dav;

use Illuminate\Http\Request as LaravelRequest;
use LogicException;
use Sabre\HTTP\Request;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

/**
 * The bridge between sabre/dav and the Laravel kernel.
 *
 * sabre/http's Sapi reads the request from PHP's globals and writes the
 * response straight to the output with header() and echo. Here the request
 * comes from the Laravel request that was routed (its body is the untouched
 * php://input stream, see bootstrap/dav-passthrough.php), and the response
 * is only captured: DavController turns it into a Laravel response, so the
 * kernel, its terminating middleware and its error handling stay in charge.
 *
 * Sapi's two methods are static and are called without arguments, so the
 * request in flight and the captured response live in static state.
 * begin() sets it for one request and end() clears it again. This is
 * correct under php-fpm and the CLI (one request per process at a time);
 * it is not safe under a server that runs requests concurrently in one
 * process (Octane with coroutines).
 */
class LaravelSapi extends Sapi
{
    private static ?LaravelRequest $current = null;

    private static ?ResponseInterface $response = null;

    /** Headers PHP turns credentials into; never handed on as headers. */
    private const SKIPPED_HEADERS = ['php-auth-user', 'php-auth-pw', 'php-auth-digest'];

    /** Start serving $request: the next sabre server reads it from here. */
    public static function begin(LaravelRequest $request): void
    {
        self::$current = $request;
        self::$response = null;
    }

    /** Forget the request and the response of the last server run. */
    public static function end(): void
    {
        self::$current = null;
        self::$response = null;
    }

    /** The response the server sent last, if any. */
    public static function capturedResponse(): ?ResponseInterface
    {
        return self::$response;
    }

    /**
     * The sabre request for the Laravel request given to begin(): its real
     * method (no _method override), the raw request URI, every header, and
     * the body as a stream that has not been read.
     */
    public static function getRequest(): Request
    {
        $laravel = self::$current ?? throw new LogicException('LaravelSapi::begin() was not called for this request.');

        $headers = [];

        foreach ($laravel->headers->all() as $name => $values) {
            $name = strtolower((string) $name);

            if (in_array($name, self::SKIPPED_HEADERS, true)) {
                continue;
            }

            $headers[$name] = array_values(array_map('strval', (array) $values));
        }

        $uri = $laravel->getRequestUri();

        $request = new Request($laravel->getRealMethod(), $uri, $headers);

        $protocol = (string) $laravel->server->get('SERVER_PROTOCOL', 'HTTP/1.1');
        $request->setHttpVersion(match ($protocol) {
            'HTTP/1.0' => '1.0',
            'HTTP/2', 'HTTP/2.0' => '2.0',
            default => '1.1',
        });

        $request->setRawServerData($laravel->server->all());
        $request->setAbsoluteUrl($laravel->getSchemeAndHttpHost().$uri);
        $request->setBody($laravel->getContent(true));
        $request->setPostData([]);

        return $request;
    }

    /**
     * Capture the response instead of sending it. sabre calls this once at
     * the end of a request (and once more only when it answers an error
     * after a failed send, in which case the error is what counts).
     */
    public static function sendResponse(ResponseInterface $response): void
    {
        self::$response = $response;
    }
}
