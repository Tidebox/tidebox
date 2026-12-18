<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A browser still signed in to an account an admin has disabled (a
 * session the store could not list, a "remember me" cookie) is signed out
 * on its next request and sent to the sign-in page, which says why.
 * Sign-in itself refuses disabled accounts (FortifyServiceProvider), and
 * the mobile API and WebDAV check on every request too.
 */
class RefuseDisabledAccount
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard((string) config('fortify.guard', 'web'));
        $user = $request->hasSession() ? $guard->user() : null;

        if (! $user instanceof User || ! $user->isDisabled()) {
            return $next($request);
        }

        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = __('users.disabled_sign_in');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 401);
        }

        return redirect()
            ->route('login')
            // "notice", not "status": the login page shows it as a warning.
            ->with('notice', $message)
            // 303: a PUT or DELETE from Inertia must come back as a GET.
            ->setStatusCode($request->isMethod('GET') ? 302 : 303);
    }
}
