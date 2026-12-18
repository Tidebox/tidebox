<?php

use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\PasswordLinkController;
use App\Models\AccountLink;
use Illuminate\Support\Facades\Route;

/*
| One-time links an admin makes under Settings > Users and sends by hand:
| an invite creates an account (/invite/{token}), a password reset link
| sets a new password (/reset/{token}). Guests only. They are not open
| registration or e-mail password reset, which EnforceClosedFeatures
| keeps closed: without a link made by an admin there is no form.
| Rate limits (FortifyServiceProvider): "account-link-page" for showing a
| link, "account-link-submit" for using it, separate budgets.
*/
Route::middleware('guest')->group(function () {
    Route::get('invite/{token}', [InvitationController::class, 'show'])
        ->where('token', AccountLink::ROUTE_PATTERN)
        ->middleware('throttle:account-link-page')
        ->name('invitation.show');

    Route::post('invite/{token}', [InvitationController::class, 'store'])
        ->where('token', AccountLink::ROUTE_PATTERN)
        ->middleware('throttle:account-link-submit')
        ->name('invitation.accept');

    Route::get('reset/{token}', [PasswordLinkController::class, 'show'])
        ->where('token', AccountLink::ROUTE_PATTERN)
        ->middleware('throttle:account-link-page')
        ->name('password-link.show');

    Route::post('reset/{token}', [PasswordLinkController::class, 'update'])
        ->where('token', AccountLink::ROUTE_PATTERN)
        ->middleware('throttle:account-link-submit')
        ->name('password-link.update');
});
