<?php

use App\Http\Controllers\PublicShareContentController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\PublicShareThumbController;
use App\Http\Middleware\PublicShareHeaders;
use Illuminate\Support\Facades\Route;

// Public share links: no account required. Every route is rate limited
// (limiters in AppServiceProvider::configureRateLimiting) and answers with
// the public-share headers (no indexing, no referrer, pages never cached).
Route::middleware(PublicShareHeaders::class)->group(function (): void {
    Route::get('/s/{token}', [PublicShareController::class, 'show'])
        ->middleware('throttle:share-page')
        ->name('share.show');

    Route::post('/s/{token}/unlock', [PublicShareController::class, 'unlock'])
        ->middleware('throttle:share-unlock')
        ->name('share.unlock');

    Route::get('/s/{token}/raw', [PublicShareContentController::class, 'raw'])
        ->middleware('throttle:share-asset')
        ->name('share.raw');

    // Thumbnails of a shared folder's grid, and (?size=preview) the
    // mid-size rendition a large shared image is previewed from.
    Route::get('/s/{token}/thumb', PublicShareThumbController::class)
        ->middleware('throttle:share-asset')
        ->name('share.thumb');

    Route::get('/s/{token}/download', [PublicShareContentController::class, 'download'])
        ->middleware('throttle:share-download')
        ->name('share.download');
});
