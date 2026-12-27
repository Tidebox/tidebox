<?php

use App\Http\Controllers\Settings\EmailController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > E-mail and alerts (docs/email.md): the mail server, the alerts
| to the admin, "Forgot password?" on the sign-in page. Admins only (Gate
| "admin", checked again in the controller) and behind a recent password
| confirmation, like Settings > Users: one-time links go through the mail
| server chosen here.
*/
Route::middleware(['auth', 'verified', 'can:admin', RequirePassword::class])->group(function () {
    Route::get('settings/email', [EmailController::class, 'index'])
        ->name('settings.email');

    Route::put('settings/email', [EmailController::class, 'update'])
        ->name('settings.email.update');

    Route::put('settings/email/server', [EmailController::class, 'updateServer'])
        ->middleware('throttle:20,1')
        ->name('settings.email.server.update');

    Route::delete('settings/email/server', [EmailController::class, 'destroyServer'])
        ->name('settings.email.server.destroy');

    Route::post('settings/email/test', [EmailController::class, 'test'])
        ->middleware('throttle:10,1')
        ->name('settings.email.test');
});
