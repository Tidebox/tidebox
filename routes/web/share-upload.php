<?php

use App\Http\Controllers\PublicUploadController;
use App\Http\Middleware\PublicShareHeaders;
use Illuminate\Support\Facades\Route;

// Upload-only public links (file requests): visitors send files into the
// shared folder with the resumable upload protocol, without an account and
// without ever seeing the folder. POST opens an upload, PATCH appends raw
// bytes at the Upload-Offset header, GET (and HEAD) report what the server
// has, DELETE gives the upload up. The visitor page is pages/share/Upload.vue.
Route::middleware([PublicShareHeaders::class, 'throttle:share-upload'])->group(function (): void {
    Route::post('/s/{token}/uploads', [PublicUploadController::class, 'store'])
        ->name('share.uploads.store');

    Route::get('/s/{token}/uploads/{upload}', [PublicUploadController::class, 'show'])
        ->whereUuid('upload')
        ->name('share.uploads.show');

    Route::patch('/s/{token}/uploads/{upload}', [PublicUploadController::class, 'append'])
        ->whereUuid('upload')
        ->name('share.uploads.append');

    Route::delete('/s/{token}/uploads/{upload}', [PublicUploadController::class, 'destroy'])
        ->whereUuid('upload')
        ->name('share.uploads.destroy');
});
