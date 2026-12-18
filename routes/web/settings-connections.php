<?php

use App\Http\Controllers\Settings\AppPasswordsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > Connections: app passwords for WebDAV clients, and the
| download of the Android app. Like the
| security page, everything here asks for a recent password confirmation.
*/
Route::middleware(['auth', 'verified', RequirePassword::class])->group(function () {
    Route::get('settings/connections', [AppPasswordsController::class, 'index'])
        ->name('app-passwords.index');

    Route::post('settings/app-passwords', [AppPasswordsController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('app-passwords.store');

    // Ids are bigints: anything else is a 404 before it reaches the database.
    Route::delete('settings/app-passwords/{appPassword}', [AppPasswordsController::class, 'destroy'])
        ->where('appPassword', '[0-9]{1,18}')
        ->name('app-passwords.destroy');
});

// The latest Android APK, for installing the app by hand (shown on the
// Connections page). No password confirmation: the file is the same for
// everybody and holds nothing about the account.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/app/android/download', [AppPasswordsController::class, 'downloadAndroid'])
        ->middleware('throttle:30,1')
        ->name('app-release.android.download');
});
