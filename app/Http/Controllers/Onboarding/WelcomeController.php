<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\AppPasswordsController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Services\AppReleases;
use App\Services\Ml\MlAnalyzer;
use App\Services\Ml\MlClient;
use App\Services\ServerSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first-run wizard after the account exists (GET /welcome): security
 * (passkey, two-step verification), features (smart search; trash and
 * versions, server-wide, for admins only), devices (the phone app,
 * WebDAV). Every step can be skipped; finishing or skipping it all marks
 * the account as onboarded and opens the files page, where a "First
 * steps" notice takes over.
 */
class WelcomeController extends Controller
{
    /** Trash retention offered, in days. */
    public const TRASH_DAYS = [7, 30, 90];

    /** Previous versions kept per file offered (0: no versions). */
    public const VERSIONS = [0, 10, 30];

    /**
     * Session flag set by /setup: the wizard continues its steps 1 and 2
     * ("Step 3 of 5"). An account made otherwise (an invite, tidebox:user)
     * numbers these three steps on their own ("Step 1 of 3").
     */
    public const AFTER_SETUP = 'welcome.after_setup';

    public function show(TwoFactorAuthenticationRequest $request, AppReleases $releases, MlClient $ml, MlAnalyzer $analyzer): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->onboarded_at !== null) {
            return redirect('/files');
        }

        return Inertia::render('onboarding/Welcome', [
            'afterSetup' => (bool) $request->session()->get(self::AFTER_SETUP, false),
            'security' => SecurityController::props($request),
            'features' => [
                // Installed with the server (installer question, docs/ml.md).
                'ml' => $ml->configured(),
                'mlOn' => ! $analyzer->settings((int) $user->getKey())->paused,
                // Trash and versions are server-wide: only an admin picks them.
                'server' => $user->isAdmin(),
                'trashDays' => (int) config('tidebox.trash_retention_days'),
                'trashChoices' => self::TRASH_DAYS,
                'versionsKeep' => (int) config('tidebox.versions_keep'),
                'versionChoices' => self::VERSIONS,
            ],
            'devices' => [
                'androidApp' => AppPasswordsController::androidApp($releases),
                'dav' => AppPasswordsController::davInfo($user),
            ],
        ]);
    }

    /** POST /welcome/features: the features step. */
    public function features(Request $request, MlClient $ml, MlAnalyzer $analyzer): RedirectResponse
    {
        // Trash retention and versions kept apply to every account: an
        // admin's wizard sets them, a member's leaves them alone.
        $admin = Gate::allows('admin');

        $data = $request->validate([
            'ml' => ['sometimes', 'boolean'],
            ...($admin ? [
                'trash_days' => ['required', 'integer', 'in:'.implode(',', self::TRASH_DAYS)],
                'versions_keep' => ['required', 'integer', 'in:'.implode(',', self::VERSIONS)],
            ] : []),
        ]);

        if ($admin) {
            ServerSettings::save([
                'trash_retention_days' => (int) $data['trash_days'],
                'versions_keep' => (int) $data['versions_keep'],
            ]);
        }

        if ($ml->configured() && array_key_exists('ml', $data)) {
            $settings = $analyzer->settings((int) $request->user()->getKey());
            $settings->paused = ! $data['ml'];
            $settings->save();
        }

        return back();
    }

    /** POST /welcome/finish: done or skipped, the files page from now on. */
    public function finish(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['onboarded_at' => now()])->save();
        $request->session()->forget(self::AFTER_SETUP);

        return redirect('/files');
    }

    /** POST /first-steps/dismiss: closes the "First steps" notice for good. */
    public function dismissFirstSteps(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['first_steps_dismissed_at' => now()])->save();

        return back();
    }
}
