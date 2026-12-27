<?php

use App\Http\Controllers\FileDetailsController;
use Illuminate\Support\Facades\Route;

/*
| The details side panel of the files page (JSON, read only). The literal
| path /files/details/summary cannot clash with /files/{file}/...: that
| parameter only matches a uuid.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/files/{file}/details', [FileDetailsController::class, 'show'])
        ->whereUuid('file')
        ->name('files.details');

    Route::get('/files/{file}/description', [FileDetailsController::class, 'description'])
        ->whereUuid('file')
        ->name('files.description');

    // A read with a body: a selection can hold thousands of ids.
    Route::post('/files/details/summary', [FileDetailsController::class, 'summary'])
        ->name('files.details.summary');
});
