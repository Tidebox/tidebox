<?php

use App\Http\Controllers\FileTreeController;
use Illuminate\Support\Facades\Route;

// JSON endpoints on the folder tree. The literal paths below cannot clash
// with /files/{file}: that parameter only matches a uuid.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/files/move', [FileTreeController::class, 'move'])->name('files.move');
    Route::post('/files/copy', [FileTreeController::class, 'copy'])->name('files.copy');
    Route::get('/files/copy/jobs', [FileTreeController::class, 'copyJobs'])->name('files.copy.jobs');
    Route::delete('/files/copy/jobs/{job}', [FileTreeController::class, 'dismissCopyJob'])
        ->whereUuid('job')
        ->name('files.copy.jobs.dismiss');
    Route::get('/files/folders', [FileTreeController::class, 'folders'])->name('files.folders');
    Route::post('/files/folders/ensure', [FileTreeController::class, 'ensure'])->name('files.folders.ensure');
});
