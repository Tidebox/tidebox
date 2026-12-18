<?php

use App\Http\Controllers\RobotsTxtController;
use App\Http\Middleware\EnforceClosedFeatures;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\RefuseDisabledAccount;
use App\Http\Middleware\RestrictShareHost;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Support\ApiErrors;
use App\Support\ErrorPages;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Outside every middleware group (no session, no cookies): the
            // answer depends only on config app.noindex.
            Route::get('robots.txt', RobotsTxtController::class)->name('robots');

            // WebDAV (added by a later package) lives outside the web group:
            // no session, no cookies, no CSRF, no post-size check. The only
            // middleware is the share-host guard, so the public share
            // hostname can never reach it.
            if (is_file($dav = __DIR__.'/../routes/dav.php')) {
                Route::middleware(RestrictShareHost::class)->group($dav);
            }

            // Addresses no route answers still run through the web group, so
            // the "not found" page knows the session, the signed-in user and
            // the language like any other page.
            Route::middleware('web')->group(function (): void {
                Route::fallback(fn () => abort(404))->name('fallback');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Forwarded headers are honoured only from the proxies listed in
        // config/trustedproxy.php (TRUSTED_PROXIES, loopback by default).
        // Host names are pinned to APP_URL (and its subdomains), the host of
        // the public share origin when there is one, and
        // TIDEBOX_TRUSTED_HOSTS; Laravel enforces this in every
        // environment except "local" and the test suite.
        $middleware->trustHosts(at: function (): array {
            $hosts = config('tidebox.trusted_hosts', []);
            $hosts = is_string($hosts) ? explode(',', $hosts) : (array) $hosts;
            $hosts[] = RestrictShareHost::shareHost();

            return collect($hosts)
                ->map(fn ($host) => trim((string) $host))
                ->filter()
                // A plain host name is matched exactly; an entry starting
                // with "^" is taken as a regular expression.
                ->map(fn (string $host) => str_starts_with($host, '^') ? $host : '^'.preg_quote($host).'$')
                ->values()
                ->all();
        }, subdomains: true);

        // X-Robots-Tag on every response outside production (app.noindex).
        $middleware->append(NoIndex::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'locale', 'files_view', 'files_sort']);

        // The post_max_size check moves from the global stack to the web
        // group so large WebDAV PUT bodies are not rejected by it.
        $middleware->remove(ValidatePostSize::class);

        $middleware->web(
            prepend: [
                ValidatePostSize::class,
            ],
            append: [
                HandleAppearance::class,
                SetLocale::class,
                // Signs out a browser whose account an admin disabled.
                RefuseDisabledAccount::class,
                HandleInertiaRequests::class,
                AddLinkHeadersForPreloadedAssets::class,
                EnforceClosedFeatures::class,
                RestrictShareHost::class,
                SecurityHeaders::class,
            ],
        );

        // Laravel hoists "auth" in front of the middleware appended above.
        // The two gates must answer first, so that a closed feature or a
        // private page on the share host is a plain 404 for everybody and
        // never a redirect to the sign-in form. Resulting order: session,
        // CSRF, RestrictShareHost, EnforceClosedFeatures, auth, ...
        $middleware->prependToPriorityList(AuthenticatesRequests::class, RestrictShareHost::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnforceClosedFeatures::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The mobile API answers every error as {code, message}; see
        // App\Support\ApiErrors. Refused requests are not logged.
        $exceptions->render(ApiErrors::render(...));
        $exceptions->dontReportWhen(ApiErrors::isClientError(...));

        $exceptions->respond(ErrorPages::respond(...));
    })->create();
