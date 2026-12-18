<?php

namespace App\Http\Controllers;

use App\Dav\DavContext;
use App\Dav\LaravelSapi;
use App\Dav\ServerFactory;
use App\Http\Responses\BlobResponder;
use Illuminate\Http\Request;
use Sabre\HTTP\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The WebDAV endpoint (/dav). Runs sabre/dav inside the Laravel kernel: the
 * request goes in through LaravelSapi, the captured sabre response comes
 * back out as a Laravel response. Bodies are streams both ways, so files
 * of any size pass through without being held in memory.
 */
class DavController extends Controller
{
    /** Methods the endpoint answers; anything else routed here is a 405. */
    public const METHODS = [
        'OPTIONS', 'GET', 'HEAD', 'PUT', 'DELETE', 'PROPFIND', 'PROPPATCH',
        'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK',
    ];

    public function __invoke(Request $request, ServerFactory $factory): Response
    {
        if (! config('tidebox.dav.enabled', true)) {
            return $this->plain(404, 'Not Found');
        }

        if (! in_array(strtoupper($request->getRealMethod()), self::METHODS, true)) {
            return $this->plain(405, 'Method Not Allowed', ['Allow' => implode(', ', self::METHODS)]);
        }

        // Transfers of large files take longer than the default limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        LaravelSapi::begin($request);

        try {
            $server = $factory->make($request, new DavContext($request));
            $server->start();

            $captured = LaravelSapi::capturedResponse();
        } finally {
            LaravelSapi::end();
        }

        if ($captured === null) {
            return $this->plain(500, 'Internal Server Error');
        }

        return $this->toResponse($captured, $request);
    }

    /**
     * The Windows Mini-Redirector (the WebClient service behind "Map network
     * drive" and `net use`) asks the root of the host, not the address it
     * was given, whether WebDAV is spoken there: OPTIONS / and PROPFIND /.
     * A redirect or a sign-in page at / makes it give up before it ever
     * reaches /dav.
     *
     * The answer says only that a WebDAV server is here: class 1 and 2,
     * "/" an empty collection. No account is needed, nothing about any
     * account is in it, and nothing is read from the database. GET / is
     * not routed here (it stays the redirect to /files).
     */
    public function rootProbe(Request $request): Response
    {
        if (! config('tidebox.dav.enabled', true)) {
            return $this->plain(404, 'Not Found');
        }

        $headers = [
            'DAV' => '1, 2',
            'MS-Author-Via' => 'DAV',
            'Allow' => 'OPTIONS, PROPFIND',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ];

        if (strtoupper($request->getRealMethod()) !== 'PROPFIND') {
            return new Response('', 200, $headers + ['Content-Length' => '0']);
        }

        $href = htmlspecialchars(rtrim($request->getBaseUrl(), '/').'/', ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $body = '<?xml version="1.0" encoding="utf-8"?>'."\n"
            .'<d:multistatus xmlns:d="DAV:">'
            .'<d:response>'
            .'<d:href>'.$href.'</d:href>'
            .'<d:propstat>'
            .'<d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop>'
            .'<d:status>HTTP/1.1 200 OK</d:status>'
            .'</d:propstat>'
            .'</d:response>'
            .'</d:multistatus>'."\n";

        return new Response($body, 207, $headers + [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    /** The captured sabre response as a Laravel response, body streamed. */
    private function toResponse(ResponseInterface $sabre, Request $request): Response
    {
        $status = (int) ($sabre->getStatus() ?: 500);
        $headers = $sabre->getHeaders();
        $headers['X-Content-Type-Options'] = ['nosniff'];

        $body = $sabre->getBody();

        if (is_resource($body)) {
            if ($request->isMethod('HEAD')) {
                fclose($body);

                return new Response('', $status, $headers);
            }

            $length = $sabre->getHeader('Content-Length');
            $length = is_string($length) && ctype_digit($length) ? (int) $length : PHP_INT_MAX;

            return new StreamedResponse(static function () use ($body, $length): void {
                $out = fopen('php://output', 'wb');

                try {
                    // The copy notices a closed connection itself and stops.
                    ignore_user_abort(true);

                    if ($out !== false) {
                        BlobResponder::copyRange($body, $out, 0, $length, static fn (): bool => connection_aborted() !== 0);
                    }
                } finally {
                    if (is_resource($out)) {
                        fclose($out);
                    }

                    if (is_resource($body)) {
                        fclose($body);
                    }
                }
            }, $status, $headers);
        }

        if (is_callable($body)) {
            return new StreamedResponse(static function () use ($body): void {
                $body();
            }, $status, $headers);
        }

        return new Response(is_string($body) ? $body : '', $status, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function plain(int $status, string $text, array $headers = []): Response
    {
        return new Response($text."\n", $status, $headers + [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
