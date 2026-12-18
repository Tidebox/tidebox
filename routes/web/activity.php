<?php

use App\Http\Controllers\ActivityController;
use Illuminate\Support\Facades\Route;

// Live activity of the other clients (uploads in progress, changed
// folders), polled by the web app: see App\Services\UploadActivity.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/activity', ActivityController::class)->name('activity');
});
