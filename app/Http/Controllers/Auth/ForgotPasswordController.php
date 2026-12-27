<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordResetMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET/POST /forgot-password: a one-time link by e-mail for somebody who
 * cannot sign in, the same kind of link an admin makes under Settings >
 * Users (/reset/{token}, PasswordLinkController). Closed (404) unless an
 * admin switched it on and a mail server is set up (EnforceClosedFeatures).
 *
 * The answer is always the same and comes before anything is looked up or
 * sent, so neither the words nor the time taken tell whether an address
 * has an account.
 */
class ForgotPasswordController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        SendPasswordResetMail::dispatchAfterResponse($data['email'], app()->getLocale());

        return back()->with('status', __('mail.reset.asked'));
    }
}
