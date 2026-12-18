<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Services\Users\AccountLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET/POST /reset/{token}: a password reset link an admin made under
 * Settings > Users (reset by e-mail is closed on this server). The person
 * sets a new password, every browser of the account is signed out, and
 * they sign in again. Guests only; a used, expired or unknown token all
 * get the same page.
 */
class PasswordLinkController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly AccountLinks $links) {}

    public function show(string $token): Response
    {
        $user = $this->links->usableReset($token);

        return Inertia::render('auth/PasswordLink', [
            'token' => $token,
            'account' => $user === null ? null : [
                'name' => $user->name,
                'email' => $user->email,
            ],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function update(Request $request, string $token): RedirectResponse
    {
        if ($this->links->usableReset($token) === null) {
            return to_route('password-link.show', ['token' => $token]);
        }

        $data = $request->validate(['password' => $this->passwordRules()]);

        if ($this->links->resetPassword($token, $data['password']) === null) {
            return to_route('password-link.show', ['token' => $token]);
        }

        return to_route('login')->with('status', __('users.password_link.done'));
    }
}
