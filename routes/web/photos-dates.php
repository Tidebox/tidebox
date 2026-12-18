<?php

use App\Http\Controllers\PhotosController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    // Give a capture date to photos and videos that have none yet (the
    // gallery lists only dated media), a bounded amount per request.
    Route::post('/photos/dates', [PhotosController::class, 'dateMedia'])->name('photos.dates');
});
