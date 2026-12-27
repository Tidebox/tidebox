<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use Illuminate\Support\Facades\Route;

/*
| "Forgot password?" on the sign-in page: asks for a one-time link by
| e-mail. 404 unless Settings > E-mail and alerts switched it on
| (EnforceClosedFeatures). The link itself is /reset/{token}
| (routes/web/invitations.php).
*/
Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [ForgotPasswordController::class, 'show'])
        ->name('password.request');

    Route::post('forgot-password', [ForgotPasswordController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.email');
});
