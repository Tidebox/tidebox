<?php

use App\Http\Controllers\Files\ContentController;
use Illuminate\Support\Facades\Route;

/*
| The in-browser text editor: save new content of a text file (raw body,
| If-Match against File::etag()), create an empty text file, and a small
| JSON read of a file's current content version, which also refreshes the
| XSRF cookie when a save was refused with 419.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::put('/files/{file}/content', [ContentController::class, 'update'])
        ->whereUuid('file')
        ->name('files.content.update');

    Route::get('/files/{file}/content/state', [ContentController::class, 'state'])
        ->whereUuid('file')
        ->name('files.content.state');

    Route::post('/files/text', [ContentController::class, 'createText'])
        ->name('files.create-text');
});
