<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Exceptions\Users\AccountActionRefused;
use App\Http\Controllers\Controller;
use App\Services\Users\AccountLinks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET/POST /invite/{token}: a person invited by an admin creates their
 * account, is signed in and goes on to the welcome wizard. Guests only.
 * Not registration: without a usable invite there is no form, and a used,
 * expired or unknown token all get the same page.
 */
class InvitationController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private readonly AccountLinks $links) {}

    public function show(Request $request, string $token): Response
    {
        $invite = $this->links->usableInvite($token);

        return Inertia::render('auth/Invitation', [
            'token' => $token,
            'invitation' => $invite === null ? null : [
                'email' => $invite->email,
                'name' => $invite->name,
                'server' => $request->getHost(),
            ],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invite = $this->links->usableInvite($token);

        if ($invite === null) {
            return to_route('invitation.show', ['token' => $token]);
        }

        // An address fixed by the invite is not typed: it is the invite's.
        $input = $request->only('name', 'email', 'password', 'password_confirmation');
        $input['email'] = Str::lower(trim((string) ($invite->email ?? $input['email'] ?? '')));

        $data = validator($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        try {
            $user = $this->links->acceptInvite($token, $data);
        } catch (AccountActionRefused $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            // Another account took the address a moment ago.
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        if ($user === null) {
            return to_route('invitation.show', ['token' => $token]);
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        // The password was typed a moment ago: the wizard's security and
        // devices steps need no second confirmation.
        $request->session()->passwordConfirmed();

        return redirect()->route('welcome');
    }
}
