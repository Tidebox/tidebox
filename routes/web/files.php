<?php

use App\Http\Controllers\Files\BrowseController;
use App\Http\Controllers\Files\ManageController;
use App\Http\Controllers\Files\TrashController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::redirect('/dashboard', '/files')->name('dashboard');

    // Browse
    Route::get('/files', [BrowseController::class, 'index'])->name('files.index');
    Route::get('/files/{folder}', [BrowseController::class, 'show'])->whereUuid('folder')->name('files.show');
    Route::get('/starred', [BrowseController::class, 'starred'])->name('files.starred');

    // Manage
    Route::post('/files/folder', [ManageController::class, 'mkdir'])->name('files.mkdir');
    Route::post('/files/bulk', [ManageController::class, 'bulk'])->name('files.bulk');
    Route::patch('/files/{file}', [ManageController::class, 'update'])->whereUuid('file')->name('files.update');
    Route::delete('/files/{file}', [ManageController::class, 'destroy'])->whereUuid('file')->name('files.destroy');

    // Trash
    Route::get('/trash', [TrashController::class, 'trash'])->name('trash.index');
    Route::delete('/trash', [TrashController::class, 'emptyTrash'])->name('trash.empty');
    Route::delete('/trash/{file}', [TrashController::class, 'forceDestroy'])->whereUuid('file')->name('trash.destroy');
    Route::post('/files/{file}/restore', [TrashController::class, 'restore'])->whereUuid('file')->name('files.restore');
});
