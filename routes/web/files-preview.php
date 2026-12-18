<?php

use App\Http\Controllers\Files\PreviewController;
use App\Http\Controllers\Files\RegenerateThumbsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    // The image the preview shows: mid-size rendition or the original.
    Route::get('/files/{file}/preview', [PreviewController::class, 'show'])->whereUuid('file')->name('files.preview');

    // Queue new thumbnails for chosen files (context menu, bulk bar).
    Route::post('/files/thumbs/regenerate', RegenerateThumbsController::class)->name('files.thumbs.regenerate');
});
