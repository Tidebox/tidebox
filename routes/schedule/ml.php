<?php

use App\Services\Ml\MlClient;
use Illuminate\Support\Facades\Schedule;

// Photos for the optional ML service (docs/ml.md), a few minutes at a
// time, in the background so the other scheduled tasks do not wait for
// it. Skipped entirely when TIDEBOX_ML_URL is empty.
Schedule::command('tidebox:ml-scan --seconds=240')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->when(fn (): bool => app(MlClient::class)->configured());
