<?php

use App\Http\Controllers\Settings\AvatarController;
use Illuminate\Support\Facades\Route;

/*
| The owner's avatar: icon and colour, an uploaded picture or one of their
| photos (account menu and Settings > Profile).
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/avatar/image', [AvatarController::class, 'image'])
        ->name('settings.avatar.image');

    Route::get('settings/avatar/photos', [AvatarController::class, 'photos'])
        ->name('settings.avatar.photos');

    Route::put('settings/avatar', [AvatarController::class, 'update'])
        ->name('settings.avatar.update');

    Route::post('settings/avatar/image', [AvatarController::class, 'upload'])
        ->middleware('throttle:20,1')
        ->name('settings.avatar.upload');

    Route::post('settings/avatar/from-file', [AvatarController::class, 'fromFile'])
        ->middleware('throttle:20,1')
        ->name('settings.avatar.from-file');
});
