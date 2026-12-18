<?php

use App\Http\Controllers\Sharing\FileGrantsController;
use App\Http\Controllers\Sharing\SharedWithMeController;
use Illuminate\Support\Facades\Route;

// People sharing: items shared between accounts of this server. The
// mobile API reaches them too (FileAccess); WebDAV keeps to the
// account's own files.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/shared', [SharedWithMeController::class, 'index'])->name('shared.index');
    Route::delete('/shared/{grant}', [SharedWithMeController::class, 'leave'])->whereUuid('grant')->name('shared.leave');

    // The owner's side, read and written by the share dialog.
    Route::get('/sharing/people', [FileGrantsController::class, 'candidates'])->name('grants.candidates');
    Route::get('/files/{file}/people', [FileGrantsController::class, 'index'])->whereUuid('file')->name('grants.index');
    Route::post('/files/{file}/people', [FileGrantsController::class, 'store'])->whereUuid('file')->name('grants.store');
    Route::patch('/files/{file}/people/{grant}', [FileGrantsController::class, 'update'])->whereUuid(['file', 'grant'])->name('grants.update');
    Route::delete('/files/{file}/people/{grant}', [FileGrantsController::class, 'destroy'])->whereUuid(['file', 'grant'])->name('grants.destroy');
});
