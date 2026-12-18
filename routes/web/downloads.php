<?php

use App\Http\Controllers\Files\StreamController;
use App\Http\Controllers\Files\ThumbController;
use App\Http\Controllers\Files\ZipController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/files/bulk-download', [ZipController::class, 'bulk'])->name('files.bulk-download');
    Route::get('/files/{file}/stream', [StreamController::class, 'stream'])->whereUuid('file')->name('files.stream');
    Route::get('/files/{file}/download', [StreamController::class, 'download'])->whereUuid('file')->name('files.download');
    Route::get('/files/{file}/thumb', [ThumbController::class, 'thumb'])->whereUuid('file')->name('files.thumb');
});
