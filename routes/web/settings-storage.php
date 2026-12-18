<?php

use App\Http\Controllers\Settings\StorageController;
use Illuminate\Support\Facades\Route;

/*
| Settings > Storage: where the space goes (files, versions, trash), the
| files with the largest version history, and the retention policy.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/storage', [StorageController::class, 'index'])
        ->name('settings.storage');

    Route::delete('settings/storage/versions', [StorageController::class, 'destroyVersions'])
        ->name('settings.storage.versions.destroy');
});
