<?php

use App\Http\Controllers\Settings\BackupDestinationsController;
use App\Http\Controllers\Settings\BackupFilesController;
use App\Http\Controllers\Settings\BackupRecoveryKeyController;
use App\Http\Controllers\Settings\BackupsController;
use App\Services\BackupService;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > Backups: the backups Tidebox makes (destinations, schedule,
| recovery key, "Back up now"), the database dumps, the integrity check.
| Only admins of the installation get here (Gate "admin", checked again in
| the controllers): a backup holds every account. Downloading a dump (the
| whole database) and showing the recovery key ask for a recent password
| confirmation.
*/
Route::middleware(['auth', 'verified', 'can:admin'])->group(function () {
    Route::get('settings/backups', [BackupsController::class, 'index'])
        ->name('backups.index');

    // Without a destination: a dump, in the request (seconds). With one:
    // the backup is queued for the backup service.
    Route::post('settings/backups', [BackupsController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('backups.store');

    Route::get('settings/backups/activity', [BackupsController::class, 'activity'])
        ->name('backups.activity');

    Route::put('settings/backups/schedule', [BackupsController::class, 'schedule'])
        ->name('backups.schedule');

    // The recovery key: before the {name} route of the dumps.
    Route::get('settings/backups/recovery-key', [BackupRecoveryKeyController::class, 'download'])
        ->middleware(RequirePassword::class)
        ->name('backups.recovery-key.download');

    Route::get('settings/backups/recovery-key/show', [BackupRecoveryKeyController::class, 'show'])
        ->middleware(RequirePassword::class)
        ->name('backups.recovery-key.show');

    Route::post('settings/backups/recovery-key/seen', [BackupRecoveryKeyController::class, 'seen'])
        ->name('backups.recovery-key.seen');

    // Destinations. Adding and testing reach the other server: throttled.
    Route::post('settings/backups/destinations/sftp/scan', [BackupDestinationsController::class, 'scan'])
        ->middleware('throttle:20,1')
        ->name('backups.destinations.scan');

    Route::post('settings/backups/destinations', [BackupDestinationsController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('backups.destinations.store');

    Route::post('settings/backups/destinations/{destination}/test', [BackupDestinationsController::class, 'test'])
        ->whereNumber('destination')
        ->middleware('throttle:20,1')
        ->name('backups.destinations.test');

    Route::post('settings/backups/destinations/{destination}/check', [BackupDestinationsController::class, 'check'])
        ->whereNumber('destination')
        ->middleware('throttle:6,1')
        ->name('backups.destinations.check');

    Route::patch('settings/backups/destinations/{destination}', [BackupDestinationsController::class, 'update'])
        ->whereNumber('destination')
        ->name('backups.destinations.update');

    Route::delete('settings/backups/destinations/{destination}', [BackupDestinationsController::class, 'destroy'])
        ->whereNumber('destination')
        ->name('backups.destinations.destroy');

    // Recovering single files: the signed-in person's own. The backup
    // service reads the backups; these queue the work and show the result.
    Route::get('settings/backups/recover', [BackupFilesController::class, 'index'])
        ->name('backups.files.index');

    Route::get('settings/backups/recover/status', [BackupFilesController::class, 'status'])
        ->name('backups.files.status');

    Route::get('settings/backups/recover/entries', [BackupFilesController::class, 'entries'])
        ->name('backups.files.entries');

    Route::post('settings/backups/recover/list', [BackupFilesController::class, 'list'])
        ->middleware('throttle:20,1')
        ->name('backups.files.list');

    Route::post('settings/backups/recover/open', [BackupFilesController::class, 'open'])
        ->middleware('throttle:60,1')
        ->name('backups.files.open');

    Route::post('settings/backups/recover', [BackupFilesController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('backups.files.store');

    Route::delete('settings/backups/recover', [BackupFilesController::class, 'destroy'])
        ->name('backups.files.destroy');

    Route::get('settings/backups/{name}', [BackupsController::class, 'download'])
        ->where('name', BackupService::ROUTE_PATTERN)
        ->middleware(RequirePassword::class)
        ->name('backups.download');

    Route::delete('settings/backups/{name}', [BackupsController::class, 'destroy'])
        ->where('name', BackupService::ROUTE_PATTERN)
        ->name('backups.destroy');
});
