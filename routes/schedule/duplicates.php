<?php

use Illuminate\Support\Facades\Schedule;

// Fingerprints of new photos, videos and documents for the duplicate
// finder (copies that are not byte-identical). A few minutes at a time,
// so new uploads show up in Duplicates within the hour.
Schedule::command('tidebox:fingerprints --seconds=240')
    ->everyTenMinutes()
    ->withoutOverlapping();
