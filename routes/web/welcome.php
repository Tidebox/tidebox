<?php

use App\Http\Controllers\Onboarding\WelcomeController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| First-run wizard
|--------------------------------------------------------------------------
| After /setup creates the account: security, features, devices. The page
| manages passkeys, two-step verification and paired phones, so it asks for
| a recent password confirmation like the settings it borrows from (setup
| counts as one: the password was just typed).
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('welcome', [WelcomeController::class, 'show'])
        ->middleware(RequirePassword::class)
        ->name('welcome');

    // Trash, versions, smart search: nothing to protect with a password,
    // and a confirmation asked here would come back to a POST address.
    Route::post('welcome/features', [WelcomeController::class, 'features'])
        ->name('welcome.features');

    Route::post('welcome/finish', [WelcomeController::class, 'finish'])
        ->name('welcome.finish');

    Route::post('first-steps/dismiss', [WelcomeController::class, 'dismissFirstSteps'])
        ->name('first-steps.dismiss');
});
