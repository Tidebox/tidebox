<?php

use App\Http\Controllers\AlbumsController;
use Illuminate\Support\Facades\Route;

/*
| Photo albums. The list and one album are pages; every change answers
| JSON. Owner checks go through App\Policies\AlbumPolicy. No route deletes
| or moves a file: an album only references its photos and videos.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/photos/albums', [AlbumsController::class, 'index'])
        ->name('albums.index');

    // The list as JSON, for the "Add to album" dialog.
    Route::get('/photos/albums/list', [AlbumsController::class, 'list'])
        ->name('albums.list');

    Route::post('/photos/albums', [AlbumsController::class, 'store'])
        ->name('albums.store');

    Route::get('/photos/albums/{album}', [AlbumsController::class, 'show'])
        ->whereUuid('album')
        ->name('albums.show');

    Route::patch('/photos/albums/{album}', [AlbumsController::class, 'update'])
        ->whereUuid('album')
        ->name('albums.update');

    Route::delete('/photos/albums/{album}', [AlbumsController::class, 'destroy'])
        ->whereUuid('album')
        ->name('albums.destroy');

    Route::post('/photos/albums/{album}/items', [AlbumsController::class, 'addItems'])
        ->whereUuid('album')
        ->name('albums.items.add');

    Route::delete('/photos/albums/{album}/items', [AlbumsController::class, 'removeItems'])
        ->whereUuid('album')
        ->name('albums.items.remove');
});
