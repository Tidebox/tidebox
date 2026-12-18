<?php

use App\Http\Controllers\Files\ZipController;
use Illuminate\Support\Facades\Route;

// ZIP downloads of a selection sent as a form body: up to 500 ids do not fit
// in a URL. GET /files/bulk-download (routes/web/downloads.php) stays for
// plain links. The token route hands the hidden form its CSRF token.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/files/bulk-download', [ZipController::class, 'bulkPost'])->name('files.bulk-download.post');
    Route::get('/files/bulk-download/token', [ZipController::class, 'token'])->name('files.bulk-download.token');
});
