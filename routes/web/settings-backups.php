<?php

use App\Http\Controllers\Settings\BackupsController;
use App\Services\BackupService;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > Backups: database dumps, the state of the dump, the
| off-machine copy and the integrity check. Only admins of the
| installation get here (Gate "admin", checked again in the controller):
| a dump holds every account. Downloading a dump (the whole database)
| asks for a recent password confirmation.
*/
Route::middleware(['auth', 'verified', 'can:admin'])->group(function () {
    Route::get('settings/backups', [BackupsController::class, 'index'])
        ->name('backups.index');

    // Synchronous: a dump of this database takes seconds.
    Route::post('settings/backups', [BackupsController::class, 'store'])
        ->middleware('throttle:3,1')
        ->name('backups.store');

    Route::get('settings/backups/{name}', [BackupsController::class, 'download'])
        ->where('name', BackupService::ROUTE_PATTERN)
        ->middleware(RequirePassword::class)
        ->name('backups.download');

    Route::delete('settings/backups/{name}', [BackupsController::class, 'destroy'])
        ->where('name', BackupService::ROUTE_PATTERN)
        ->name('backups.destroy');
});
