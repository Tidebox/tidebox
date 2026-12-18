<?php

/*
 * Tidebox public share gateway for PHP's built-in web server (OPTIONAL;
 * docs/public-share-gateway.md, "Without nginx").
 *
 * The same walls as deploy/nginx/cloudspace-share.conf, for an instance that
 * runs on `php artisan serve` instead of nginx + php-fpm (the tailnet
 * preview). It runs as a second server, next to the application's own and
 * only for the share host name, started from the checkout (see
 * deploy/preview/cloudspace-preview-share.service):
 *
 *   php -S 127.0.0.1:8010 -t public deploy/preview/share-router.php
 *
 *   visitor --https--> Cloudflare --tunnel--> cloudflared --http--> php -S 127.0.0.1:8010
 *                                                                   (this router)
 *
 * What it serves, and nothing else (everything else is a 404 before
 * Laravel runs; the application's RestrictShareHost middleware refuses every
 * non-share route on the share host as a second line):
 *   /s/...                     public share pages, previews, downloads, upload links
 *   /build/...                 the built front end
 *   /icons/..., /favicon.ico, /favicon.svg, /apple-touch-icon.png, /robots.txt
 *   /up                        health check
 *
 * Who may connect: only the addresses in TIDEBOX_SHARE_GATEWAY_PEERS
 * (comma-separated addresses or CIDR ranges, default "127.0.0.1,::1": the
 * tunnel on the same machine). Anything else gets a 403.
 *
 * Client address: Cloudflare puts the visitor's address in CF-Connecting-IP
 * and overwrites whatever a client sends there. The router believes it only
 * on connections from those peers and makes it REMOTE_ADDR, so the
 * per-visitor throttles of the share pages work. Because the visitor's
 * address is not in TRUSTED_PROXIES, Laravel ignores forwarded headers on
 * this server; they are removed anyway, and HTTPS is declared here because
 * Cloudflare terminated TLS.
 */

$root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
$path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
$peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

/** Whether $ip is $range, or inside it when $range is "address/bits". */
$inRange = static function (string $ip, string $range): bool {
    [$net, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton(trim($net));

    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }

    // A malformed suffix ("/", "/x") fails closed instead of meaning /0.
    if ($bits !== null && ! ctype_digit($bits)) {
        return false;
    }

    $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;

    if ($bits > strlen($ipBin) * 8) {
        return false;
    }

    $bytes = intdiv($bits, 8);
    $rest = $bits % 8;

    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }

    if ($rest === 0) {
        return true;
    }

    $mask = (0xFF << (8 - $rest)) & 0xFF;

    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
};

$deny = static function (int $status): bool {
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    echo $status === 403 ? "Forbidden\n" : "Not Found\n";

    return true;
};

// --- Who may connect: the tunnel only. ---------------------------------------
$peers = array_filter(array_map('trim', explode(',', (string) (getenv('TIDEBOX_SHARE_GATEWAY_PEERS') ?: '127.0.0.1,::1'))));
$trusted = false;

foreach ($peers as $range) {
    if ($inRange($peer, $range)) {
        $trusted = true;
        break;
    }
}

if (! $trusted) {
    return $deny(403);
}

// --- What exists on this host. -----------------------------------------------
// No hidden files, no way up out of the document root.
if ($root === '' || str_contains($path, "\0") || str_contains($path, '/.') || str_contains($path, '\\')) {
    return $deny(404);
}

$static = str_starts_with($path, '/build/')
    || str_starts_with($path, '/icons/')
    || in_array($path, ['/favicon.ico', '/favicon.svg', '/apple-touch-icon.png', '/robots.txt'], true);

if ($static) {
    // The built-in server sends the file itself (with its content type).
    return is_file($root.$path) ? false : $deny(404);
}

if (! str_starts_with($path, '/s/') && $path !== '/up') {
    return $deny(404);
}

// --- The visitor's address, believed from the tunnel only. ----------------
// Read under its exact name: the built-in server also files a client's
// "CF_Connecting_IP" under HTTP_CF_CONNECTING_IP, and Cloudflare only
// overwrites the dashed header.
$visitor = '';

foreach (getallheaders() as $name => $value) {
    if (strtolower((string) $name) === 'cf-connecting-ip') {
        $visitor = trim((string) $value);
    }
}

if (filter_var($visitor, FILTER_VALIDATE_IP) !== false) {
    $_SERVER['REMOTE_ADDR'] = $visitor;
}

// Never pass forwarded headers from the internet on.
foreach ([
    'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PROTO',
    'HTTP_X_FORWARDED_PORT', 'HTTP_X_FORWARDED_PREFIX', 'HTTP_X_FORWARDED_AWS_ELB',
    'HTTP_FORWARDED', 'HTTP_X_SENDFILE_TYPE', 'HTTP_X_ACCEL_MAPPING', 'HTTP_PROXY',
] as $header) {
    unset($_SERVER[$header]);
}

// Cloudflare terminated TLS: the visitor used HTTPS on 443.
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_SCHEME'] = 'https';
$_SERVER['SERVER_PORT'] = '443';

$_SERVER['SCRIPT_FILENAME'] = $root.'/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

// The token is a secret: only its first characters reach the journal.
file_put_contents('php://stderr', sprintf(
    "[%s] %s %s %s\n",
    date('Y-m-d H:i:s'),
    $_SERVER['REMOTE_ADDR'],
    (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
    (string) preg_replace('#^/s/([^/]{6})[^/]*#', '/s/$1…', $path),
));

chdir($root);

require $root.'/index.php';
