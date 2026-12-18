<?php

/*
|--------------------------------------------------------------------------
| WebDAV request bodies stay streams
|--------------------------------------------------------------------------
|
| Required by public/index.php before Request::capture().
|
| Symfony's Request::createFromGlobals() reads the whole body of a PUT,
| PATCH or DELETE request into memory (to parse it as a form) when the
| Content-Type is missing or application/x-www-form-urlencoded, and
| Laravel json-decodes the body of every request that says it is JSON
| right at capture time. A WebDAV client uploading a 3 GB file must never
| hit either: the body has to reach the DAV server as the untouched
| php://input stream.
|
| So for requests under /dav only:
|  - PUT always carries Content-Type application/octet-stream (the stored
|    type is detected from the bytes and the name, never from the header);
|  - PATCH and DELETE get that type when they have none, a form type or a
|    JSON type (the DAV server does not read their bodies as forms).
|
| Every other request is left exactly as it came.
|
*/

namespace App\Bootstrap;

if (! function_exists(__NAMESPACE__.'\\dav_passthrough')) {
    /**
     * The server variables of a request, with the Content-Type of WebDAV
     * bodies made safe for request capture.
     *
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    function dav_passthrough(array $server): array
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? ''));

        if (! in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            return $server;
        }

        if (! dav_passthrough_is_dav_path($server)) {
            return $server;
        }

        $current = $server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? null;
        $current = is_string($current) ? strtolower(trim(explode(';', $current, 2)[0])) : '';

        $rewrite = $method === 'PUT'
            || $current === ''
            || $current === 'application/x-www-form-urlencoded'
            || $current === 'multipart/form-data'
            || str_contains($current, 'json');

        if ($rewrite) {
            $server['CONTENT_TYPE'] = 'application/octet-stream';

            if (array_key_exists('HTTP_CONTENT_TYPE', $server)) {
                $server['HTTP_CONTENT_TYPE'] = 'application/octet-stream';
            }
        }

        return $server;
    }

    /**
     * Whether the request path is /dav or below it, relative to the
     * directory the front controller is served from.
     *
     * @param  array<string, mixed>  $server
     */
    function dav_passthrough_is_dav_path(array $server): bool
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        $path = explode('?', $uri, 2)[0];

        // An absolute-form request target ("PUT http://host/dav/x").
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/]*~i', $path, $match) === 1) {
            $path = substr($path, strlen($match[0]));
        }

        $path = '/'.ltrim(rawurldecode($path), '/');

        // The base directory of the application, e.g. "/cloud" when it is
        // served from https://host/cloud/index.php; empty at the root.
        $script = (string) ($server['SCRIPT_NAME'] ?? '');
        $base = str_ends_with($script, '.php') ? rtrim(str_replace('\\', '/', dirname($script)), '/.') : '';

        if ($base !== '' && str_starts_with(strtolower($path), strtolower($base).'/')) {
            $path = substr($path, strlen($base));
        }

        // Collapse repeated slashes the way the router does not care about.
        $path = preg_replace('~/{2,}~', '/', $path) ?? $path;
        $path = strtolower($path);

        return $path === '/dav' || str_starts_with($path, '/dav/');
    }
}

$_SERVER = dav_passthrough($_SERVER);
