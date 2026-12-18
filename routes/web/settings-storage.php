<?php

use App\Http\Controllers\Settings\StorageController;
use App\Http\Controllers\Settings\StorageQuotaController;
use Illuminate\Support\Facades\Route;

/*
| Settings > Storage: where the space goes (files, versions, trash), the
| files with the largest version history, the retention policy, and the
| space given to Tidebox on the server's disk.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/storage', [StorageController::class, 'index'])
        ->name('settings.storage');

    Route::delete('settings/storage/versions', [StorageController::class, 'destroyVersions'])
        ->name('settings.storage.versions.destroy');

    Route::put('settings/storage/quota', [StorageQuotaController::class, 'update'])
        ->name('settings.storage.quota.update');
});
