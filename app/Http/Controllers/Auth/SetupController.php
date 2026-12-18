<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Onboarding\WelcomeController;
use App\Models\User;
use App\Services\ServerSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * First run (GET/POST /setup): creates the owner account in the browser
 * while no account exists. Only for whoever opened the link printed by the
 * installer, /setup?token=<TIDEBOX_SETUP_TOKEN>: the token is checked once
 * and remembered in the session, then dropped from the address. Without a
 * configured token there is no setup page (php artisan tidebox:user).
 */
class SetupController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    private const SESSION_KEY = 'setup.allowed';

    /** True while the instance has no account and a setup token is set. */
    public static function pending(): bool
    {
        return self::token() !== '' && User::query()->doesntExist();
    }

    public function show(Request $request): Response|RedirectResponse
    {
        if (! self::pending()) {
            return redirect()->route('login');
        }

        $given = (string) $request->query('token', '');

        if ($given !== '') {
            if (hash_equals(self::token(), $given)) {
                $request->session()->put(self::SESSION_KEY, true);
            }

            // The token never stays in the address bar or the history.
            return redirect()->route('setup');
        }

        return Inertia::render('onboarding/Setup', [
            'allowed' => (bool) $request->session()->get(self::SESSION_KEY, false),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'timezone' => (string) config('tidebox.media_timezone'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(self::pending() && $request->session()->get(self::SESSION_KEY), 404);

        $input = $request->only('name', 'email', 'password', 'password_confirmation', 'timezone');
        // Stored lowercase, like every address (sign-in lowercases too).
        $input['email'] = self::normalEmail($input['email'] ?? null);

        $data = Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            // The welcome step: the browser's own zone, changeable there.
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ])->validate();

        // Two submissions at once must not make two accounts.
        $user = Cache::lock('cloudspace:setup', 10)->block(5, function () use ($data): ?User {
            if (User::query()->exists()) {
                return null;
            }

            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
            // The first account runs the installation.
            $user->forceFill(['is_admin' => true])->save();

            return $user;
        });

        abort_if($user === null, 404);

        if (filled($data['timezone'] ?? null)) {
            // Dates of photos and automatic albums (tidebox.media_timezone).
            ServerSettings::save(['media_timezone' => $data['timezone']]);
        }

        $request->session()->forget(self::SESSION_KEY);
        Auth::login($user, true);
        $request->session()->regenerate();
        // The password was typed a moment ago: the wizard's security and
        // devices steps need no second confirmation.
        $request->session()->passwordConfirmed();
        // The wizard goes on from step 3 (steps 1 and 2 were this page).
        $request->session()->put(WelcomeController::AFTER_SETUP, true);

        return redirect()->route('welcome');
    }

    private static function token(): string
    {
        return (string) config('tidebox.setup_token');
    }
}
