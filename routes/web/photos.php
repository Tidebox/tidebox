<?php

use App\Http\Controllers\PhotosController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/photos', [PhotosController::class, 'index'])->name('photos.index');
});
