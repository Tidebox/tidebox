<?php

namespace App\Http\Middleware;

use App\Services\Mail\MailServer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accounts are made by an admin. Fortify keeps registering the registration
 * and e-mail-verification routes (the generated route modules are imported
 * by the auth pages), so they are closed here at runtime instead, like
 * "Forgot password?" while it is switched off:
 *
 *  - register*                 404 unless tidebox.registration is true
 *  - the two "forgot password" 404 unless tidebox.password_reset is true and
 *    routes                    a mail server is set up (docs/email.md)
 *  - verification.*            always 404 (an invited address is trusted)
 *
 * Password *confirmation* (password.confirm*) is a different feature and
 * stays open.
 */
class EnforceClosedFeatures
{
    private const REGISTRATION = ['register', 'register.*'];

    private const PASSWORD_RESET = [
        'password.request',
        'password.email',
    ];

    private const VERIFICATION = ['verification.*'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($route !== null) {
            abort_if($route->named(...self::VERIFICATION), 404);

            abort_if(
                $route->named(...self::REGISTRATION) && ! self::registrationOpen(),
                404,
            );

            abort_if(
                $route->named(...self::PASSWORD_RESET) && ! self::passwordResetOpen(),
                404,
            );
        }

        return $next($request);
    }

    public static function registrationOpen(): bool
    {
        return (bool) config('tidebox.registration', false);
    }

    public static function passwordResetOpen(): bool
    {
        return (bool) config('tidebox.password_reset', false) && MailServer::configured();
    }
}
