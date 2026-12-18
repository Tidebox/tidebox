<?php

use Illuminate\Support\Facades\Schedule;

// Capture dates and details (size, camera, position, place, kind) of the
// photos and videos the queue did not inspect (bulk import, a job that
// failed, rows from before media_metadata existed). After the thumbnails
// (03:30); the limit keeps one night bounded, the next night goes on.
Schedule::command('tidebox:media-scan --limit=20000')
    ->dailyAt('03:50')
    ->withoutOverlapping();

// Automatic albums (trips, events, places, ...): rebuilt when the gallery
// changed since the last build, a cheap check otherwise.
Schedule::command('tidebox:auto-albums')
    ->hourly()
    ->withoutOverlapping();
