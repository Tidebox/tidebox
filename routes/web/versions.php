<?php

use App\Http\Controllers\FileVersionsController;
use Illuminate\Support\Facades\Route;

/*
| Version history of a file (JSON, except the download). Reading needs the
| 'view' ability on the file, changing it 'update'.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/files/{file}/versions', [FileVersionsController::class, 'index'])
        ->whereUuid('file')
        ->name('files.versions.index');

    Route::get('/files/{file}/versions/{version}/download', [FileVersionsController::class, 'download'])
        ->whereUuid(['file', 'version'])
        ->name('files.versions.download');

    Route::post('/files/{file}/versions/{version}/restore', [FileVersionsController::class, 'restore'])
        ->whereUuid(['file', 'version'])
        ->name('files.versions.restore');

    Route::delete('/files/{file}/versions/{version}', [FileVersionsController::class, 'destroy'])
        ->whereUuid(['file', 'version'])
        ->name('files.versions.destroy');

    Route::delete('/files/{file}/versions', [FileVersionsController::class, 'destroyAll'])
        ->whereUuid('file')
        ->name('files.versions.destroy-all');
});
