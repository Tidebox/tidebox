<?php

use App\Http\Controllers\Settings\ImportsController;
use Illuminate\Support\Facades\Route;

/*
| Settings > Import: the archives of another service (docs/import.md), for
| every account into its own space. The page is Inertia, everything else
| JSON: the page follows an import that the queue worker does. The limits
| have a counter of their own ("imports"): without a name it is the one of
| every other limited request of the account.
*/
Route::middleware(['auth', 'verified'])->prefix('settings/import')->name('imports.')->group(function () {
    Route::get('/', [ImportsController::class, 'index'])->name('index');
    Route::get('archives', [ImportsController::class, 'archives'])->name('archives');
    Route::post('folder', [ImportsController::class, 'folder'])->name('folder');
    Route::post('/', [ImportsController::class, 'store'])->middleware('throttle:20,1,imports')->name('store');

    Route::whereUuid('import')->group(function () {
        Route::get('{import}', [ImportsController::class, 'show'])->name('show');
        Route::get('{import}/room', [ImportsController::class, 'room'])->name('room');
        Route::get('{import}/entries', [ImportsController::class, 'entries'])->name('entries');
        Route::post('{import}/start', [ImportsController::class, 'start'])->middleware('throttle:20,1,imports')->name('start');
        Route::post('{import}/stop', [ImportsController::class, 'stop'])->middleware('throttle:20,1,imports')->name('stop');
        Route::post('{import}/resume', [ImportsController::class, 'resume'])->middleware('throttle:20,1,imports')->name('resume');
        Route::delete('{import}', [ImportsController::class, 'destroy'])->middleware('throttle:20,1,imports')->name('destroy');
    });
});
