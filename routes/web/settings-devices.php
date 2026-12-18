<?php

use App\Http\Controllers\Settings\DevicesController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > Connections > Devices (JSON endpoints of the Connections page).
| Like the rest of that page, everything here asks for a recent password
| confirmation; an expired one answers 423.
*/
Route::middleware(['auth', 'verified', RequirePassword::class])->group(function () {
    Route::get('settings/devices', [DevicesController::class, 'index'])
        ->name('devices.index');

    Route::post('settings/devices/pairing', [DevicesController::class, 'storePairing'])
        ->middleware('throttle:10,1')
        ->name('devices.pairing.store');

    Route::delete('settings/devices/pairing', [DevicesController::class, 'destroyPairing'])
        ->name('devices.pairing.destroy');

    Route::delete('settings/devices/{device}', [DevicesController::class, 'destroy'])
        ->whereUuid('device')
        ->name('devices.destroy');
});
