<?php

namespace App\Http\Middleware;

use App\Models\File;
use App\Models\User;
use App\Services\Avatars;
use App\Services\BackupService;
use App\Services\FirstSteps;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlFaces;
use App\Services\Ml\MlTasks;
use App\Services\StorageUsage;
use App\Support\Appearance;
use App\Support\Locale;
use App\Support\Palette;
use App\Support\QuotaGuard;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Throwable;

/**
 * Shared-props contract (every page receives these):
 *
 *  name         application name
 *  locale       'en' | 'it'                       (App\Support\Locale)
 *  appearance   'light' | 'dark' | 'system'
 *  auth         {user, avatar}                   user.is_admin: runs the installation
 *  features     {registration, passwordReset}     runtime switches
 *  storage      LAZY {used, formatted, quota, quota_formatted, percent,
 *               free, free_formatted}             not computed on partial
 *                                                 reloads that leave it out;
 *                                                 quota = the account's effective
 *                                                 limit (QuotaGuard::limit)
 *  filePrefs    {view, sort, dir}                 cookies files_view, files_sort
 *  canManageBackups  LAZY boolean                 an admin (Gate "admin")
 *  backupAlert  LAZY null | 'failed' | 'stale'    admins only, cached 5 min
 *                                                 (BackupService::cachedAlert)
 *  peopleTab    LAZY boolean                     Photos shows the People tab: the
 *                                                 owner switched the ML task "faces"
 *                                                 on, or the ML service is set up
 *  limits       {editorMaxBytes}
 *  flash        legacy session flash array
 *  sidebarOpen  boolean
 */
class HandleInertiaRequests extends Middleware
{
    /** Plain cookie holding 'grid' or 'list'. */
    public const VIEW_COOKIE = 'files_view';

    /** Plain cookie holding '<sort>:<dir>', e.g. 'date:desc'. */
    public const SORT_COOKIE = 'files_sort';

    public const VIEWS = ['grid', 'list'];

    public const SORTS = ['name', 'size', 'date'];

    public const DIRECTIONS = ['asc', 'desc'];

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...$this->shareBase($request),
            'auth' => ['user' => $user, 'avatar' => app(Avatars::class)->payload($user)],
            // A closure: Inertia only calls it when the prop is part of the
            // response, so a partial reload (only: ['items']) runs no SUM.
            'storage' => fn (): array => $this->storage($user),
            // Backups are the admins' business: a dump holds every account.
            'canManageBackups' => fn (): bool => BackupService::canManage($user),
            'backupAlert' => fn (): ?string => BackupService::canManage($user)
                ? app(BackupService::class)->cachedAlert()
                : null,
            // The sidebar's quick access: starred folders, a closure like
            // storage so partial reloads skip the query.
            'quickAccess' => fn (): array => $this->quickAccess($user?->id),
            'palette' => fn (): ?array => Palette::choice($user),
            // After the first-run wizard, until closed (files/banners/FirstSteps).
            'firstSteps' => fn (): ?array => FirstSteps::for($user),
            // The People tab of Photos (ML task "faces"): shown once the
            // owner switched faces on, or while the ML service is set up
            // and the task allowed (the tab then says how to switch it on).
            'peopleTab' => fn (): bool => $user !== null && (
                app(MlFaces::class)->shown((int) $user->id)
                || (app(MlClient::class)->configured() && in_array(MlTasks::FACES, MlTasks::allowed(), true))
            ),
        ];
    }

    /** Starred folders shown in the sidebar, by name, at most this many. */
    private const QUICK_ACCESS_LIMIT = 8;

    /**
     * @return list<array{id: string, name: string, color: ?string, icon: ?string, parent: ?string}>
     */
    private function quickAccess(?int $userId): array
    {
        if ($userId === null) {
            return [];
        }

        return File::query()
            ->where('user_id', $userId)
            ->where('type', 'folder')
            ->notTrashed()
            ->starred()
            ->orderBy('name')
            ->limit(self::QUICK_ACCESS_LIMIT)
            ->with('parent:id,name')
            ->get(['id', 'parent_id', 'name', 'color', 'icon'])
            ->map(fn (File $folder): array => [
                'id' => $folder->id,
                'name' => $folder->name,
                'color' => $folder->color,
                'icon' => $folder->icon,
                // Tells two folders of the same name apart.
                'parent' => $folder->parent?->name,
            ])
            ->values()
            ->all();
    }

    /**
     * The shared props an error page needs. Nothing in here touches the
     * database beyond the (already resolved) user, so the page can still be
     * rendered when the failure is the database itself.
     *
     * @return array<string, mixed>
     */
    public function shareForErrorPage(Request $request): array
    {
        try {
            $user = $request->hasSession() ? $request->user() : null;
        } catch (Throwable) {
            $user = null;
        }

        return [
            ...$this->shareBase($request),
            'auth' => ['user' => $user, 'avatar' => app(Avatars::class)->payload($user)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shareBase(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => Locale::resolve($request),
            'appearance' => $this->resolveAppearance($request),
            'features' => [
                'registration' => EnforceClosedFeatures::registrationOpen(),
                'passwordReset' => EnforceClosedFeatures::passwordResetOpen(),
            ],
            'filePrefs' => self::filePrefs($request),
            'limits' => [
                'editorMaxBytes' => (int) config('tidebox.editor_max_bytes', 5 * 1024 * 1024),
            ],
            'flash' => $request->hasSession() ? $request->session()->get('flash', []) : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * View and sort preferences of the file manager, read from two plain
     * cookies written by the client. Anything unexpected falls back to
     * grid / name / asc.
     *
     * @return array{view: string, sort: string, dir: string}
     */
    public static function filePrefs(Request $request): array
    {
        $view = $request->cookies->get(self::VIEW_COOKIE);
        $sort = $request->cookies->get(self::SORT_COOKIE);

        $prefs = ['view' => 'grid', 'sort' => 'name', 'dir' => 'asc'];

        if (is_string($view) && in_array($view = strtolower(trim($view)), self::VIEWS, true)) {
            $prefs['view'] = $view;
        }

        if (is_string($sort)) {
            [$key, $dir] = array_pad(explode(':', strtolower(trim($sort)), 2), 2, null);

            if (in_array($key, self::SORTS, true) && in_array($dir, self::DIRECTIONS, true)) {
                $prefs['sort'] = $key;
                $prefs['dir'] = $dir;
            }
        }

        return $prefs;
    }

    /**
     * @return array{used: int, formatted: string, quota: int, quota_formatted: ?string, percent: float|int, free: ?int, free_formatted: ?string}
     */
    private function storage(?User $user): array
    {
        // Visitors (public share pages, sign-in) learn nothing about the
        // server's disks.
        if ($user === null) {
            return [
                'used' => 0,
                'formatted' => $this->formatBytes(0),
                'quota' => 0,
                'quota_formatted' => null,
                'percent' => 0,
                'free' => null,
                'free_formatted' => null,
            ];
        }

        $userId = (int) $user->id;
        $used = File::storageUsed($userId);
        // The effective limit: the personal quota or what the server
        // allocation leaves this account, whichever is smaller (0 = none).
        $quota = QuotaGuard::limit($userId);
        $free = $this->freeBytes($used, $quota, $user->isAdmin());

        return [
            'used' => $used,
            'formatted' => $this->formatBytes($used),
            'quota' => $quota,
            'quota_formatted' => $quota > 0 ? $this->formatBytes($quota) : null,
            'percent' => $quota > 0 ? min(round($used / $quota * 100, 1), 100) : 0,
            'free' => $free,
            'free_formatted' => $free === null ? null : $this->formatBytes($free),
        ];
    }

    /**
     * Bytes the user can still store: what is left of the quota, capped by
     * what is really free on the disk that holds the blobs (minus the
     * reserve the server keeps, tidebox.min_free_disk_bytes). Null when
     * neither is known (no quota and a remote disk) and, without a limit,
     * for a member: the server's raw free space is an admin's business.
     */
    private function freeBytes(int $used, int $quota, bool $admin): ?int
    {
        $disk = $this->diskFreeBytes();

        if ($disk !== null) {
            $reserve = max(0, (int) config('tidebox.min_free_disk_bytes', 2 * 1024 ** 3));
            $disk = max(0, $disk - $reserve);
        }
        $left = $quota > 0 ? max(0, $quota - $used) : null;

        if ($left === null && ! $admin) {
            return null;
        }

        return match (true) {
            $left !== null && $disk !== null => min($left, $disk),
            default => $left ?? $disk,
        };
    }

    private function diskFreeBytes(): ?int
    {
        return app(StorageUsage::class)->diskFreeBytes();
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }

    /**
     * The active appearance: the account's choice, else the cookie set by
     * the frontend, else 'system'.
     */
    private function resolveAppearance(Request $request): string
    {
        return Appearance::resolve($request);
    }
}
