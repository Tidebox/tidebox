<?php

use App\Http\Controllers\UploadsController;
use Illuminate\Support\Facades\Route;

// Resumable uploads (see App\Services\UploadSessionService). The server
// owns the offset: POST opens an upload, PATCH appends raw bytes at the
// Upload-Offset header, GET (and HEAD) report what the server has, DELETE
// gives the upload up. The browser client is resources/js/lib/uploadClient.ts.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/uploads/check', [UploadsController::class, 'check'])->name('uploads.check');
    Route::post('/uploads', [UploadsController::class, 'store'])->name('uploads.store');
    Route::get('/uploads/{upload}', [UploadsController::class, 'show'])->whereUuid('upload')->name('uploads.show');
    Route::patch('/uploads/{upload}', [UploadsController::class, 'append'])->whereUuid('upload')->name('uploads.append');
    Route::delete('/uploads/{upload}', [UploadsController::class, 'destroy'])->whereUuid('upload')->name('uploads.destroy');
});
