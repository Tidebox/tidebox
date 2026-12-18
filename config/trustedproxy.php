<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Only these addresses may tell the application who the real client is
    | (X-Forwarded-For), which scheme it used (X-Forwarded-Proto) and which
    | host it asked for (X-Forwarded-Host). Forwarded headers from any other
    | address are ignored.
    |
    | Tidebox runs behind a reverse proxy on the same machine (tailscale
    | serve -> nginx -> php-fpm), so the default is loopback only. Add the
    | source address of every further proxy, comma separated; never use "*".
    |
    */

    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1')),
    ), fn (string $proxy): bool => $proxy !== '' && $proxy !== '*' && $proxy !== '**')),

];
