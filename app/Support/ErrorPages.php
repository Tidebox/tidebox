<?php

namespace App\Support;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RestrictShareHost;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Turns rendered exceptions into something a person can use.
 *
 * Registered through Exceptions::respond() in bootstrap/app.php, so it sees
 * the final response of every rendered exception:
 *
 *  - /dav, JSON clients and bare fetch()/XHR calls are left alone: machine
 *    clients keep their status codes and bodies, and a failed request is
 *    never disguised as a successful redirect;
 *  - 419 (expired CSRF token) goes back to the page it came from with a
 *    "session expired" flash instead of the bare "Page Expired" screen, or
 *    to the sign-in form when that page needs a signed-in user;
 *  - a failed Inertia action of a signed-in user (POST/PATCH/DELETE answered
 *    with 403/404/405/413/429/500/503) goes back to the page with an error
 *    toast and an "action" entry in the errors prop, so the user stays
 *    where they were and the page treats the visit as failed;
 *  - everything else with one of those statuses renders the translated
 *    Inertia page "Error" (500 only when debug is off, so the debug page
 *    stays available during development).
 *
 * Exception responses rendered outside the web group never pass through the
 * SecurityHeaders middleware, so the baseline headers are added here too.
 */
final class ErrorPages
{
    public const COMPONENT = 'Error';

    /** @var list<int> */
    public const STATUSES = [403, 404, 405, 413, 429, 500, 503];

    public static function respond(Response $response, Throwable $e, Request $request): Response
    {
        // WebDAV clients get the framework's answer untouched.
        if ($request->is('dav', 'dav/*')) {
            return $response;
        }

        try {
            return self::handle($response, $e, $request);
        } catch (Throwable $failure) {
            // Never let the error page be the reason a request dies: fall
            // back to the framework's own rendering.
            report($failure);

            return self::passThrough($request, $response);
        }
    }

    private static function handle(Response $response, Throwable $e, Request $request): Response
    {
        if ($request->expectsJson() || ! self::isPageVisit($request)) {
            return self::passThrough($request, $response);
        }

        // Responses a controller or exception built on purpose.
        if ($e instanceof HttpResponseException || $e instanceof Responsable || method_exists($e, 'render')) {
            return self::passThrough($request, $response);
        }

        $status = $response->getStatusCode();

        if ($status === 419) {
            return self::sessionExpired($request);
        }

        if (! in_array($status, self::STATUSES, true)) {
            return self::passThrough($request, $response);
        }

        if ($status === 500 && config('app.debug')) {
            return self::passThrough($request, $response);
        }

        $user = self::user($request);

        if ($user !== null && $request->hasSession() && ! $request->isMethodSafe() && $request->headers->has('X-Inertia')) {
            return self::backWithToast($request, 'error', self::actionMessage($status), "http_{$status}");
        }

        return self::page($request, $response, $status);
    }

    /**
     * The CSRF token no longer matches: the session expired or the page was
     * open for too long.
     *
     *  - Still signed in (the token went stale, e.g. after signing in again
     *    in another tab): back to the page, which reloads it with a fresh
     *    token, and a toast asks to repeat the action.
     *  - Signed out and the page they were on is private: straight to the
     *    sign-in form with the explanation, and back to that page after
     *    signing in. Going "back" first would lose the message on the way
     *    (the page would only redirect to the sign-in form again).
     *  - Signed out on a public page (sign-in form, public share): back to
     *    it with the message in the "status" flash those pages display.
     */
    private static function sessionExpired(Request $request): Response
    {
        Locale::apply($request);

        if ($request->hasSession() && self::user($request) === null) {
            $previous = self::previousUrl($request);

            if (! RestrictShareHost::isShareHost($request) && Route::has('login') && self::requiresSignIn($previous)) {
                $request->session()->put('url.intended', $previous);
                $request->session()->flash('status', __('errors.session_expired_sign_in'));

                return SecurityHeaders::apply($request, redirect()->route('login', [], 303));
            }

            $request->session()->flash('status', __('errors.session_expired'));
        }

        return self::backWithToast($request, 'warning', __('errors.session_expired'), 'session_expired');
    }

    private static function backWithToast(Request $request, string $type, string $message, string $code): Response
    {
        // 303 so that the browser follows with GET whatever the method was.
        $redirect = redirect()->to(self::previousUrl($request), 303);

        if ($request->hasSession()) {
            Inertia::flash('toast', ['type' => $type, 'message' => $message, 'code' => $code]);

            // Also reported as an error of the visit: the page then runs its
            // onError handlers, not its onSuccess ones, so a dialog stays
            // open and typed text is kept for another try.
            $redirect->withErrors(['action' => $message]);
        }

        return SecurityHeaders::apply($request, $redirect);
    }

    /**
     * Where the request came from (Referer, then the session), but only when
     * that is this application: a foreign page that posts here is answered
     * with the start page, never bounced back to itself.
     */
    private static function previousUrl(Request $request): string
    {
        $origin = static function (string $url): ?string {
            $parts = parse_url($url);

            if (! is_array($parts) || ! isset($parts['host'])) {
                return null;
            }

            return strtolower(($parts['scheme'] ?? '').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
        };

        $previous = url()->previous('/');
        $own = array_filter([$origin(url('/')), $origin($request->getSchemeAndHttpHost())]);

        return in_array($origin($previous), $own, true) ? $previous : url('/');
    }

    /** Whether the page behind a URL of this application is for signed-in users only. */
    private static function requiresSignIn(string $url): bool
    {
        try {
            $router = app('router');
            $route = $router->getRoutes()->match(Request::create($url, 'GET'));

            foreach ($router->gatherRouteMiddleware($route) as $middleware) {
                if (is_string($middleware) && is_a(explode(':', $middleware)[0], AuthenticatesRequests::class, true)) {
                    return true;
                }
            }
        } catch (Throwable) {
            // No such page, or it cannot be resolved: treat it as public.
        }

        return false;
    }

    private static function page(Request $request, Response $response, int $status): Response
    {
        $middleware = app(HandleInertiaRequests::class);

        Locale::apply($request);
        SecurityHeaders::prepare();
        View::share('appearance', $request->cookies->get('appearance') ?? 'system');

        // Start from a clean slate: the regular shared props include lazy
        // database work (storage usage) an error page must not depend on.
        Inertia::flushShared();
        Inertia::share($middleware->shareForErrorPage($request));
        Inertia::version(fn () => $middleware->version($request));
        Inertia::setRootView($middleware->rootView($request));

        $page = Inertia::render(self::COMPONENT, [
            'status' => $status,
            // On the dedicated share host there is no file manager to go to.
            'homeUrl' => RestrictShareHost::isShareHost($request) ? null : '/files',
        ])->toResponse($request)->setStatusCode($status);

        // The same address answers with HTML or JSON depending on this
        // header; normally the Inertia middleware says so, but this response
        // may never pass through it.
        $page->headers->set('Vary', 'X-Inertia');

        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return SecurityHeaders::apply($request, $page);
    }

    /**
     * A person looking at the result: an Inertia visit or a browser
     * navigation (which always asks for text/html explicitly). fetch() and
     * XMLHttpRequest accept any content type unless told otherwise.
     */
    private static function isPageVisit(Request $request): bool
    {
        return $request->headers->has('X-Inertia')
            || str_contains(strtolower((string) $request->headers->get('Accept', '')), 'text/html');
    }

    /**
     * A response this class did not build: it keeps its body and status and
     * only gains the baseline headers. No Content-Security-Policy, because
     * the framework's own pages (the debug screen above all) carry inline
     * scripts without our nonce.
     */
    private static function passThrough(Request $request, Response $response): Response
    {
        try {
            return SecurityHeaders::apply($request, $response, csp: false);
        } catch (Throwable) {
            return $response;
        }
    }

    private static function actionMessage(int $status): string
    {
        return match ($status) {
            403 => __('errors.action.forbidden'),
            404 => __('errors.action.not_found'),
            405 => __('errors.action.not_allowed'),
            413 => __('errors.action.too_large'),
            429 => __('errors.action.too_many_requests'),
            503 => __('errors.action.unavailable'),
            default => __('errors.action.server_error'),
        };
    }

    private static function user(Request $request): mixed
    {
        try {
            return $request->hasSession() ? $request->user() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
