<?php

use App\Http\Controllers\SharesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/sharing', [SharesController::class, 'index'])->name('shares.index');
    Route::post('/shares', [SharesController::class, 'store'])->name('shares.store');
    Route::post('/shares/bulk', [SharesController::class, 'bulk'])->name('shares.bulk');
    Route::patch('/shares/{share}', [SharesController::class, 'update'])->whereUuid('share')->name('shares.update');
    Route::delete('/shares/{share}', [SharesController::class, 'destroy'])->whereUuid('share')->name('shares.destroy');

    // The links of one file or folder (JSON, read by the share dialog).
    Route::get('/files/{file}/shares', [SharesController::class, 'forFile'])->whereUuid('file')->name('files.shares');
});
