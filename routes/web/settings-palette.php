<?php

use App\Http\Controllers\Settings\PaletteController;
use Illuminate\Support\Facades\Route;

/* Settings > Appearance > Colours: the palette of the app, saved on the account. */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::put('settings/palette', [PaletteController::class, 'update'])
        ->name('settings.palette.update');
});
