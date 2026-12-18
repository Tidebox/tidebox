<?php

use Illuminate\Support\Facades\Schedule;

// Thumbnails and preview renditions the queue did not make (tool missing
// at upload time, bulk import, rows from before the job existed), after the
// nightly dump (01:30) and the off-machine backup (02:15). The limit keeps
// one night's work bounded; renditions of deleted files are pruned too.
Schedule::command('tidebox:thumbs --limit=5000 --prune-previews')
    ->dailyAt('03:30')
    ->withoutOverlapping();
