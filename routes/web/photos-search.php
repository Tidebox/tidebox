<?php

use App\Http\Controllers\Photos\PhotoSearchController;
use Illuminate\Support\Facades\Route;

// Search photos by content with the optional ML service (docs/ml.md).
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/photos/search', [PhotoSearchController::class, 'index'])->name('photos.search');
    Route::get('/photos/search/quick', [PhotoSearchController::class, 'quick'])
        ->middleware('throttle:60,1')
        ->name('photos.search.quick');
});
