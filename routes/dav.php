<?php

use App\Dav\ServerFactory;
use App\Http\Controllers\DavController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| WebDAV
|--------------------------------------------------------------------------
|
| Loaded by bootstrap/app.php outside the web group: no session, no
| cookies, no CSRF, no post-size check and no throttle (failed sign-ins are
| counted by App\Dav\AppPasswordBackend). Clients authenticate with HTTP
| Basic and an app password on every request.
|
| The "where" is what lets nested paths through: without it {path} stops
| at the first slash and /dav/a/b would be a 404.
|
| Two routes, one handler:
|
|  - "dav" takes the plain HTTP methods. POST and PATCH are listed only so
|    that they are answered here (405 with the methods the endpoint allows)
|    instead of falling through to the web group's fallback route, which
|    would run the session and CSRF middleware on a WebDAV URL.
|
|  - the WebDAV methods (PROPFIND, MKCOL, ...) go to the same controller
|    through a closure and without a name. The front-end route generator
|    (Wayfinder) writes a typed helper for every named or controller route
|    and only knows the plain HTTP methods; the browser never calls these.
|
*/

Route::match(
    ['OPTIONS', 'GET', 'HEAD', 'PUT', 'DELETE', 'POST', 'PATCH'],
    'dav/{path?}',
    DavController::class,
)
    ->where('path', '.*')
    ->name('dav');

Route::match(
    ['PROPFIND', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK'],
    'dav/{path?}',
    static fn (Request $request, ServerFactory $factory) => app(DavController::class)($request, $factory),
)
    ->where('path', '.*');

/*
|--------------------------------------------------------------------------
| Windows root probe
|--------------------------------------------------------------------------
|
| Before it maps https://host/dav/ as a drive, Windows asks the root of the
| host: OPTIONS / and PROPFIND /. Both get a fixed, anonymous answer
| (DavController::rootProbe); GET / stays the web group's redirect to
| /files, which is a GET-only route for exactly this reason (see
| routes/web/home.php), so this also works with cached routes.
|
| Same split as above: the named route takes OPTIONS, the WebDAV method
| goes through a closure without a name.
|
*/

Route::options('/', [DavController::class, 'rootProbe'])->name('dav.root-probe');

Route::match(
    ['PROPFIND'],
    '/',
    static fn (Request $request) => app(DavController::class)->rootProbe($request),
);
