<?php

use App\Http\Controllers\Auth\QuickLoginApprovalController;
use App\Http\Controllers\Auth\QuickLoginController;
use Illuminate\Support\Facades\Route;

/*
| Quick sign-in ("Sign in with your phone").
|
| The signed-out browser opens a request (POST login/quick), shows its QR
| code and polls it (GET login/quick/{id}) every two seconds. The QR code
| leads the phone to q/{secret}, where a signed-in account approves or
| denies. Rate limiters are defined in App\Providers\ApiRouteServiceProvider.
*/

Route::middleware('guest')->group(function () {
    Route::post('login/quick', [QuickLoginController::class, 'store'])
        ->middleware('throttle:quick-login-create')
        ->name('quick-login.store');
});

// Not "guest": the poll that signs the browser in must also answer the
// moment after (a second tab may already be signed in).
Route::get('login/quick/{loginRequest}', [QuickLoginController::class, 'show'])
    ->whereUuid('loginRequest')
    ->middleware('throttle:quick-login-poll')
    ->name('quick-login.show');

Route::delete('login/quick/{loginRequest}', [QuickLoginController::class, 'destroy'])
    ->whereUuid('loginRequest')
    ->middleware('throttle:quick-login-poll')
    ->name('quick-login.destroy');

// A signed-out phone is sent to the login form and comes back here.
Route::middleware('auth')->group(function () {
    Route::get('q/{secret}', [QuickLoginApprovalController::class, 'show'])
        ->where('secret', '[A-Za-z0-9_-]{43}')
        ->middleware('throttle:quick-login-page')
        ->name('quick-login.approval.show');

    Route::post('q/{secret}/approve', [QuickLoginApprovalController::class, 'approve'])
        ->where('secret', '[A-Za-z0-9_-]{43}')
        ->middleware('throttle:quick-login-approve')
        ->name('quick-login.approval.approve');

    Route::post('q/{secret}/deny', [QuickLoginApprovalController::class, 'deny'])
        ->where('secret', '[A-Za-z0-9_-]{43}')
        ->middleware('throttle:quick-login-approve')
        ->name('quick-login.approval.deny');
});
