<?php

use App\Http\Controllers\Photos\PeopleController;
use Illuminate\Support\Facades\Route;

/*
| People (ML task "faces", docs/ml.md): the faces found in the photos,
| grouped by person. The owner names, merges, splits and hides people;
| none of these routes changes a file.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/photos/people', [PeopleController::class, 'index'])->name('photos.people');

    Route::post('/photos/people/merge', [PeopleController::class, 'merge'])->name('photos.people.merge');
    Route::post('/photos/people/hide', [PeopleController::class, 'hideMany'])->name('photos.people.hide');

    Route::get('/photos/people/faces/{face}', [PeopleController::class, 'face'])
        ->whereNumber('face')
        ->name('photos.people.face');

    Route::get('/photos/people/{person}', [PeopleController::class, 'show'])
        ->whereNumber('person')
        ->name('photos.people.show');
    Route::patch('/photos/people/{person}', [PeopleController::class, 'update'])
        ->whereNumber('person')
        ->name('photos.people.update');
    Route::post('/photos/people/{person}/faces', [PeopleController::class, 'moveFaces'])
        ->whereNumber('person')
        ->name('photos.people.faces.move');
});
