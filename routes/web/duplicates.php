<?php

use App\Http\Controllers\DuplicatesController;
use Illuminate\Support\Facades\Route;

/*
| The duplicate finder: groups of identical files (same checksum and size),
| and of similar files (same photo, video or document in another file),
| resolving a group (the copies let go move to the trash), keeping a group
| of different shots as it is (dismiss, and its undo), and computing
| the checksums and fingerprints still missing a few seconds at a time.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/duplicates', [DuplicatesController::class, 'index'])
        ->name('duplicates.index');

    Route::post('/duplicates/resolve', [DuplicatesController::class, 'resolve'])
        ->name('duplicates.resolve');

    Route::post('/duplicates/dismiss', [DuplicatesController::class, 'dismiss'])
        ->name('duplicates.dismiss');

    Route::delete('/duplicates/dismiss', [DuplicatesController::class, 'undismiss'])
        ->name('duplicates.undismiss');

    Route::post('/duplicates/checksums', [DuplicatesController::class, 'checksums'])
        ->name('duplicates.checksums');

    Route::post('/duplicates/fingerprints', [DuplicatesController::class, 'fingerprints'])
        ->name('duplicates.fingerprints');
});
