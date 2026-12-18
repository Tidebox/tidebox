<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\Users\AccountActionRefused;
use App\Http\Controllers\Controller;
use App\Models\AccountLink;
use App\Models\User;
use App\Services\Users\AccountLinks;
use App\Services\Users\AccountManager;
use App\Services\Users\UserDirectory;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Users: every account of the installation, and what an admin
 * can do with one (role, personal quota, disable/enable, a password reset
 * link, deletion of a disabled account). Admins only (Gate "admin" on the
 * routes, again here); the rules live in App\Services\Users.
 */
class UsersController extends Controller
{
    public function __construct(
        private readonly AccountManager $accounts,
        private readonly AccountLinks $links,
    ) {}

    public function index(Request $request, UserDirectory $directory): Response
    {
        Gate::authorize('admin');

        return Inertia::render('settings/Users', [
            ...$directory->overview($request->user()),
            'quotaMaxGb' => AccountManager::MAX_QUOTA_GB,
            'inviteDays' => AccountLink::INVITE_DAYS,
            'resetHours' => AccountLink::RESET_HOURS,
        ]);
    }

    /**
     * GET settings/users/status: the accounts still being deleted, for the
     * page to poll while a deletion runs (JSON; no password confirmation,
     * nothing in it is worth one).
     */
    public function status(UserDirectory $directory): JsonResponse
    {
        Gate::authorize('admin');

        return response()->json(['deleting' => $directory->beingDeleted()]);
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        $data = $request->validate(['is_admin' => ['required', 'boolean']]);

        return $this->attempt(function () use ($request, $user, $data): string {
            $admin = (bool) $data['is_admin'];
            $this->accounts->setRole($user, $admin, $request->user());

            return __($admin ? 'users.toast.made_admin' : 'users.toast.made_member', ['name' => $user->name]);
        });
    }

    public function updateQuota(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        $request->validate(['quota_gb' => ['nullable', 'numeric']]);
        $bytes = AccountManager::quotaFromGb($request->input('quota_gb'));

        if ($bytes === false) {
            throw ValidationException::withMessages([
                'quota_gb' => __('users.validation.quota', ['max' => AccountManager::MAX_QUOTA_GB]),
            ]);
        }

        return $this->attempt(function () use ($request, $user, $bytes): string {
            $this->accounts->setQuota($user, $bytes, $request->user());

            return __('users.toast.quota_saved', ['name' => $user->name]);
        });
    }

    public function disable(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        return $this->attempt(function () use ($request, $user): string {
            $this->accounts->disable($user, $request->user());

            return __('users.toast.disabled', ['name' => $user->name]);
        });
    }

    public function enable(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        return $this->attempt(function () use ($request, $user): string {
            $this->accounts->enable($user, $request->user());

            return __('users.toast.enabled', ['name' => $user->name]);
        });
    }

    /**
     * A one-time password reset link. Like an invite, it travels to the
     * page once as flash data; only its hash is stored. With
     * sign_out_devices the account's phones and app passwords are removed
     * as well.
     */
    public function passwordLink(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        $signOut = $request->boolean('sign_out_devices');

        return $this->attempt(function () use ($request, $user, $signOut): ?string {
            [$link, $token] = $this->links->passwordReset($user, $request->user(), $signOut);

            Inertia::flash('accountLink', [
                'kind' => $link->kind,
                'url' => $this->links->url($link, $token),
                'expires_at' => $link->expires_at->toIso8601String(),
                'name' => $user->name,
                'email' => $user->email,
                'devices_signed_out' => $signOut,
            ]);

            return null;
        });
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');

        // The admin typed the address to confirm: a second guard against
        // deleting the wrong account.
        $request->validate(['email' => ['required', 'string']]);

        if (mb_strtolower(trim((string) $request->input('email'))) !== mb_strtolower((string) $user->email)) {
            throw ValidationException::withMessages(['email' => __('users.validation.confirm_email')]);
        }

        return $this->attempt(function () use ($request, $user): string {
            $this->accounts->delete($user, $request->user());

            return __('users.toast.deleting', ['name' => $user->name]);
        });
    }

    /**
     * Run an action; its message (if any) becomes a success toast, a
     * refusal an error toast.
     *
     * @param  Closure(): ?string  $action
     */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            $message = $action();

            if ($message !== null) {
                Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
            }
        } catch (AccountActionRefused $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }

        return to_route('settings.users');
    }
}
