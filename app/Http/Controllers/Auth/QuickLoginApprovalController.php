<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\Devices\QuickLoginRefused;
use App\Http\Controllers\Controller;
use App\Models\LoginRequest;
use App\Models\User;
use App\Services\QuickLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The phone's side of quick sign-in in the browser: the QR code leads to
 * /q/{secret}, which (once signed in) shows who is asking, the match
 * number, and Approve / Deny.
 */
class QuickLoginApprovalController extends Controller
{
    public function __construct(private readonly QuickLogin $quickLogin) {}

    public function show(Request $request, string $secret): Response
    {
        /** @var User $user */
        $user = $request->user();

        $row = QuickLogin::enabled() ? LoginRequest::findBySecret($secret) : null;

        if ($row !== null) {
            $this->quickLogin->markExpired($row);
        }

        $state = $row?->effectiveStatus() ?? 'invalid';

        // Opened on a login page where another account's e-mail was typed:
        // only that account can approve it, and this one learns nothing
        // about it (no address, no browser, no match number).
        if ($row !== null && $state === LoginRequest::PENDING && $row->isForAnotherAccount((int) $user->getKey())) {
            $state = 'other_account';
        }

        // Once decided, a request is only described to the account that
        // approved it; anyone else holding the link learns nothing more.
        if ($row !== null && in_array($state, [LoginRequest::APPROVED, LoginRequest::CONSUMED], true)
            && (int) $row->user_id !== (int) $user->getKey()) {
            $state = 'invalid';
        }

        $details = null;

        if ($row !== null && ! in_array($state, ['invalid', 'other_account'], true)
            && ! $row->isForAnotherAccount((int) $user->getKey())) {
            $details = $row->describe();

            if ($state === LoginRequest::PENDING) {
                $details['match_number'] = $row->match_number;
            }
        }

        return Inertia::render('auth/QuickLoginApprove', [
            'secret' => in_array($state, ['invalid', 'other_account'], true) ? null : $secret,
            'state' => $state,
            'request' => $details,
            'account' => ['name' => $user->name, 'email' => $user->email],
            // An approved request waits for its browser this long at most.
            'graceSeconds' => LoginRequest::CONSUME_GRACE,
        ]);
    }

    public function approve(Request $request, string $secret): RedirectResponse
    {
        return $this->decide($request, $secret, true);
    }

    public function deny(Request $request, string $secret): RedirectResponse
    {
        return $this->decide($request, $secret, false);
    }

    private function decide(Request $request, string $secret, bool $approve): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $row = QuickLogin::enabled() ? LoginRequest::findBySecret($secret) : null;

        if ($row !== null) {
            try {
                $approve
                    ? $this->quickLogin->approve($row, $user)
                    : $this->quickLogin->deny($row);
            } catch (QuickLoginRefused) {
                // The page shows the request's real state after the redirect.
            }
        }

        return redirect()->route('quick-login.approval.show', ['secret' => $secret], 303);
    }
}
