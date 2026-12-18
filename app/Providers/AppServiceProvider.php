<?php

namespace App\Providers;

use App\Http\Middleware\PublicShareHeaders;
use App\Http\Middleware\RestrictShareHost;
use App\Models\User;
use App\Services\ServerSettings;
use App\Services\Sharing\FileAccess;
use App\Support\Locale;
use App\Support\QuotaGuard;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Grants and ancestors read once per request or job.
        $this->app->scoped(FileAccess::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Settings chosen in the browser over the env ones; a worker reads
        // them again before each job, so a change reaches it without a restart.
        ServerSettings::apply();
        Queue::before(static function (): void {
            ServerSettings::apply();
            // Personal quotas and the account count are read again per job.
            QuotaGuard::forget();
        });

        $this->configureDefaults();
        $this->configureGates();
        $this->configureUrls();
        $this->configureFileTransfers();
        $this->configureRateLimiting();
    }

    /**
     * Named rate limiters of the public share links (/s/{token}/...).
     *
     * Each limit that is keyed by "token|ip" stops one visitor from hammering
     * a link; the limits keyed by the token alone survive a client that keeps
     * changing its address (password guessing from many addresses, a link
     * passed around too widely), at the price of slowing down every visitor
     * of that one link. The limits keyed by the address alone cap what one
     * client may do across every link at once (a scanner trying tokens, one
     * address opening many links). Counters live in the default cache store.
     */
    protected function configureRateLimiting(): void
    {
        $token = static fn (Request $request): string => (string) $request->route('token');
        $visitor = static fn (Request $request): string => $token($request).'|'.$request->ip();

        // Password attempts. The visitor sees the reason inline on the
        // password form instead of an error page. The throttle middleware
        // runs before the web group's SetLocale and before PublicShareHeaders
        // (middleware priority), so both are applied here.
        $unlockRefused = static function (Request $request, array $headers) use ($token): RedirectResponse {
            Locale::apply($request);

            $seconds = max(1, (int) ($headers['Retry-After'] ?? 60));
            $minutes = max(1, (int) ceil($seconds / 60));

            $redirect = redirect()
                ->route('share.show', ['token' => $token($request)])
                ->withErrors(['password' => trans_choice('share.throttled', $minutes, ['minutes' => $minutes])])
                ->withHeaders(array_intersect_key($headers, array_flip(['Retry-After', 'X-RateLimit-Reset'])));

            PublicShareHeaders::apply($redirect);

            return $redirect;
        };

        RateLimiter::for('share-unlock', static fn (Request $request): array => [
            Limit::perMinute(5)->by('visitor:'.$visitor($request))->response($unlockRefused),
            Limit::perMinutes(10, 30)->by('token:'.$token($request))->response($unlockRefused),
            Limit::perMinute(20)->by('ip:'.$request->ip())->response($unlockRefused),
        ]);

        // The share page itself, folder navigation included.
        RateLimiter::for('share-page', static fn (Request $request): array => [
            Limit::perMinute(60)->by('visitor:'.$visitor($request)),
            Limit::perMinute(240)->by('ip:'.$request->ip()),
        ]);

        // Inline content (previews, images and thumbnails of a shared folder):
        // many small requests per page, so the limit is per address only.
        RateLimiter::for('share-asset', static fn (Request $request): Limit => Limit::perMinute(900)->by('ip:'.$request->ip()));

        RateLimiter::for('share-download', static fn (Request $request): array => [
            Limit::perMinute(30)->by('visitor:'.$visitor($request)),
            Limit::perHour(600)->by('token:'.$token($request)),
            Limit::perMinute(120)->by('ip:'.$request->ip()),
        ]);

        // Uploads through an upload link (one request per chunk).
        RateLimiter::for('share-upload', static fn (Request $request): array => [
            Limit::perMinute(300)->by('visitor:'.$visitor($request)),
            Limit::perHour(5000)->by('token:'.$token($request)),
            Limit::perMinute(600)->by('ip:'.$request->ip()),
        ]);
    }

    /**
     * With tidebox.x_sendfile the body of a stored file is sent by the
     * web server instead of PHP (X-Accel-Redirect on nginx), which frees
     * the PHP worker for the length of a download.
     *
     * Off by default, and only safe behind a web server that sets the
     * X-Sendfile-Type and X-Accel-Mapping request headers itself and so
     * overrides whatever a client sends: with the switch on, those headers
     * are believed.
     */
    protected function configureFileTransfers(): void
    {
        if (config('tidebox.x_sendfile', false)) {
            BinaryFileResponse::trustXSendfileTypeHeader();
        }
    }

    /**
     * "admin": the accounts that run the installation (storage allocation,
     * backups, server-wide settings, the ML service's details). Members
     * only ever reach their own files and settings.
     */
    protected function configureGates(): void
    {
        Gate::define('admin', static fn (User $user): bool => $user->isAdmin());
    }

    /**
     * When the reverse proxy does not forward the public host and scheme,
     * every generated URL is pinned to APP_URL instead of being derived
     * from the request (tidebox.force_root_url, off by default).
     *
     * Requests that arrive on the dedicated share host are left alone, so
     * the links on a public share page keep pointing at the share host.
     */
    protected function configureUrls(): void
    {
        if (! config('tidebox.force_root_url', false)) {
            return;
        }

        $root = rtrim((string) config('app.url'), '/');
        $scheme = parse_url($root, PHP_URL_SCHEME);

        if ($root === '' || ! is_string($scheme)) {
            return;
        }

        if ($this->app->bound('request') && RestrictShareHost::isShareHost($this->app['request'])) {
            return;
        }

        URL::forceRootUrl($root);
        URL::forceScheme($scheme);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
