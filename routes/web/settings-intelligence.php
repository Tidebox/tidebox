<?php

use App\Http\Controllers\Settings\IntelligenceController;
use Illuminate\Support\Facades\Route;

/*
| Settings > Intelligence: the optional ML service (docs/ml.md), the tasks
| switched on, pause, progress and re-analysis.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/intelligence', [IntelligenceController::class, 'index'])
        ->name('settings.intelligence');

    Route::patch('settings/intelligence', [IntelligenceController::class, 'update'])
        ->name('settings.intelligence.update');

    Route::post('settings/intelligence/check', [IntelligenceController::class, 'check'])
        ->middleware('throttle:20,1')
        ->name('settings.intelligence.check');

    Route::delete('settings/intelligence/{task}', [IntelligenceController::class, 'reset'])
        ->whereIn('task', ['clip', 'ocr', 'faces'])
        ->name('settings.intelligence.reset');
});
