<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Middleware\EnforceClosedFeatures;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureMails();
    }

    /**
     * The account e-mails in the reader's language: the framework writes
     * them with English JSON sentences, these use lang/<locale>/notifications.php.
     * They are sent during the request that asks for them, so the locale is
     * the one of that request (cookie or browser language).
     */
    private function configureMails(): void
    {
        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));
            $broker = config('auth.defaults.passwords');

            return (new MailMessage)
                ->subject(__('notifications.reset_password.subject'))
                ->line(__('notifications.reset_password.intro'))
                ->action(__('notifications.reset_password.action'), $url)
                ->line(__('notifications.reset_password.expires', [
                    'count' => config("auth.passwords.{$broker}.expire"),
                ]))
                ->line(__('notifications.reset_password.ignore'));
        });

        VerifyEmail::toMailUsing(fn (object $notifiable, string $url): MailMessage => (new MailMessage)
            ->subject(__('notifications.verify_email.subject'))
            ->line(__('notifications.verify_email.intro'))
            ->action(__('notifications.verify_email.action'), $url)
            ->line(__('notifications.verify_email.ignore')));
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // Fortify's own credential check, plus one rule: an account an
        // admin disabled cannot sign in. Said only after the right
        // password, so the message reveals nothing to a guesser. It also
        // runs before the two-factor challenge.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $provider = Auth::guard((string) config('fortify.guard', 'web'))->getProvider();
            $user = $provider->retrieveByCredentials($request->only(Fortify::username()));
            $credentials = ['password' => (string) $request->input('password')];

            if (! $user instanceof User || ! $provider->validateCredentials($user, $credentials)) {
                return null;
            }

            if (config('hashing.rehash_on_login', true)) {
                $provider->rehashPasswordIfRequired($user, $credentials);
            }

            if ($user->isDisabled()) {
                throw ValidationException::withMessages([Fortify::username() => __('users.disabled_sign_in')]);
            }

            return $user;
        });

        // The same rule for passkeys.
        Passkeys::authorizeLoginUsing(
            static fn (Request $request, mixed $user): bool => ! ($user instanceof User && $user->isDisabled()),
        );
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        // A new instance without an account starts from the first-run page.
        Fortify::loginView(fn (Request $request) => SetupController::pending()
            ? redirect()->route('setup')
            : Inertia::render('auth/Login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords())
                    && EnforceClosedFeatures::passwordResetOpen(),
                'status' => $request->session()->get('status'),
                // A warning, e.g. "this account is disabled" (RefuseDisabledAccount).
                'notice' => $request->session()->get('notice'),
            ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });

        // Invite and password reset links (routes/web/invitations.php).
        // Showing a link and using it have separate budgets: reloading the
        // page does not use up the tries of the form. A token is 256 random
        // bits, so the limits are about load and noise, not guessing.
        $linkToken = static fn (Request $request): string => hash('sha256', (string) $request->route('token'));

        RateLimiter::for('account-link-page', static fn (Request $request): array => [
            Limit::perMinute(30)->by('ip:'.$request->ip()),
            Limit::perMinute(20)->by('token:'.$linkToken($request)),
        ]);

        RateLimiter::for('account-link-submit', static fn (Request $request): array => [
            Limit::perMinute(6)->by('ip:'.$request->ip()),
            Limit::perHour(30)->by('token:'.$linkToken($request)),
        ]);
    }
}
