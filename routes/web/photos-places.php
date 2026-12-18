<?php

use App\Http\Controllers\Photos\AutoAlbumsController;
use App\Http\Controllers\Photos\PhotoMapController;
use App\Http\Controllers\Photos\PhotoPlacesController;
use Illuminate\Support\Facades\Route;

/*
| Photo metadata views (docs/photo-metadata.md): the map, the places and
| the automatic albums. None of these routes changes a file; "Save as
| album" creates a manual album that references the photos.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/photos/map', [PhotoMapController::class, 'index'])->name('photos.map');
    Route::get('/photos/map/points', [PhotoMapController::class, 'points'])->name('photos.map.points');
    Route::post('/photos/map/items', [PhotoMapController::class, 'items'])->name('photos.map.items');

    Route::get('/photos/places', [PhotoPlacesController::class, 'index'])->name('photos.places');

    Route::get('/photos/auto', [AutoAlbumsController::class, 'index'])->name('photos.auto');
    Route::patch('/photos/auto/home', [AutoAlbumsController::class, 'home'])->name('photos.auto.home');
    Route::get('/photos/auto/{key}', [AutoAlbumsController::class, 'show'])
        ->where('key', '[a-z]+_[A-Za-z0-9_\-]+')
        ->name('photos.auto.show');
    Route::post('/photos/auto/{key}/save', [AutoAlbumsController::class, 'save'])
        ->where('key', '[a-z]+_[A-Za-z0-9_\-]+')
        ->name('photos.auto.save');
});
