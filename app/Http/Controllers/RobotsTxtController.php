<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * /robots.txt when the web server hands it to the application (the
 * container image does; the bare-metal nginx site serves the static
 * public/robots.txt directly).
 *
 * With config app.noindex (every environment except production by default)
 * it disallows everything; otherwise it answers with public/robots.txt, so
 * production behaves exactly as with the static file.
 */
class RobotsTxtController
{
    public const DISALLOW_ALL = "User-agent: *\nDisallow: /\n";

    public function __invoke(): Response
    {
        if (config('app.noindex')) {
            $body = self::DISALLOW_ALL;
        } else {
            $file = public_path('robots.txt');
            abort_unless(is_file($file), 404);
            $body = (string) file_get_contents($file);
        }

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
