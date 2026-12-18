<?php

use Illuminate\Support\Facades\Schedule;

// New Android app releases from the public release feed, when one is set
// (tidebox.app_releases.feed: the Docker image sets it). Once a day, at an
// odd minute so servers do not all ask at the same time; outside the
// backup window. A feed that cannot be read is only logged.
Schedule::command('tidebox:app-fetch')
    ->dailyAt('03:47')
    ->when(static fn (): bool => trim((string) config('tidebox.app_releases.feed')) !== '')
    ->withoutOverlapping();
