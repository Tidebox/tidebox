<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Api\V1\AppUpdatesController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AppPasswordStoreRequest;
use App\Models\AppPassword;
use App\Models\User;
use App\Services\AppReleases;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Settings > Connections: the app passwords WebDAV clients sign in with,
 * the latest Android app for a manual install,
 * and how to connect a device.
 */
class AppPasswordsController extends Controller
{
    public function index(Request $request, AppReleases $releases): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/Connections', [
            'appPasswords' => $user->appPasswords()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (AppPassword $appPassword): array => [
                    'id' => $appPassword->id,
                    'name' => $appPassword->name,
                    'hint' => $appPassword->hint,
                    'created_at' => $appPassword->created_at?->toIso8601String(),
                    'last_used_at' => $appPassword->last_used_at?->toIso8601String(),
                    'last_used_ip' => $appPassword->last_used_ip,
                    'last_used_agent' => $appPassword->last_used_agent,
                ])
                ->values()
                ->all(),
            'limit' => AppPassword::MAX_PER_USER,
            'nameMax' => AppPassword::NAME_MAX,
            'dav' => self::davInfo($user),
            'androidApp' => self::androidApp($releases),
        ]);
    }

    /**
     * Create an app password. The secret travels to the page as Inertia
     * flash data, which is delivered with the next response only and is not
     * kept in the browser history: it is shown exactly once.
     */
    public function store(AppPasswordStoreRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $name = (string) $request->validated('name');

        try {
            [$appPassword, $secret] = DB::transaction(function () use ($user, $name): array {
                // Serialises concurrent requests of one account, so the
                // limit below cannot be passed by two of them at once.
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();

                if ($user->appPasswords()->count() >= AppPassword::MAX_PER_USER) {
                    throw ValidationException::withMessages([
                        'name' => __('connections.validation.limit', ['max' => AppPassword::MAX_PER_USER]),
                    ]);
                }

                return AppPassword::issue($user, $name);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Lost a race against a request that used the same name.
            if (! $user->appPasswords()->where('name', $name)->exists()) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'name' => __('connections.validation.name_taken'),
            ]);
        }

        Inertia::flash('appPassword', [
            'id' => $appPassword->id,
            'name' => $appPassword->name,
            'secret' => $secret,
        ]);

        return to_route('app-passwords.index');
    }

    /**
     * Revoke an app password. Clients that use it are refused from their
     * next request on.
     */
    public function destroy(Request $request, AppPassword $appPassword): RedirectResponse
    {
        abort_unless((int) $appPassword->user_id === (int) $request->user()->getKey(), 404);

        $name = $appPassword->name;
        $appPassword->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('connections.revoked', ['name' => $name]),
        ]);

        return to_route('app-passwords.index');
    }

    /**
     * The latest published build of the Android app, for a manual install
     * (the app updates itself from then on), or null when none is published.
     *
     * @return array{version_name: string, version_code: int, size: int, sha256: string, published_at: string|null, notes: array{it: string, en: string}, download_url: string}|null
     */
    public static function androidApp(AppReleases $releases): ?array
    {
        $manifest = $releases->latestToInstall();

        if ($manifest === null) {
            return null;
        }

        $release = AppUpdatesController::present($manifest);

        return [
            'version_name' => $release['version_name'],
            'version_code' => $release['version_code'],
            'size' => $release['size'],
            'sha256' => $release['sha256'],
            'published_at' => $release['published_at'],
            'notes' => $release['notes'],
            'download_url' => route('app-release.android.download', absolute: false),
        ];
    }

    /**
     * Download the latest Android APK (Settings > Connections).
     */
    public function downloadAndroid(Request $request, AppReleases $releases): SymfonyResponse
    {
        $manifest = $releases->latestToInstall();

        abort_if($manifest === null, 404);

        return AppUpdatesController::send($request, $releases, $manifest);
    }

    /**
     * What a client needs to connect: the address, the username, and
     * whether this server answers WebDAV at all.
     *
     * @return array{url: string, username: string, enabled: bool, available: bool, secure: bool}
     */
    public static function davInfo(User $user): array
    {
        $url = url('/dav');

        return [
            'url' => $url,
            'username' => (string) $user->email,
            'enabled' => (bool) config('tidebox.dav.enabled', true),
            'available' => self::davRouteExists(),
            'secure' => str_starts_with(strtolower($url), 'https://'),
        ];
    }

    /** Whether any route answers under /dav (the endpoint is a separate part of the application). */
    private static function davRouteExists(): bool
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = trim($route->uri(), '/');

            if ($uri === 'dav' || str_starts_with($uri, 'dav/')) {
                return true;
            }
        }

        return false;
    }
}
