<?php

use Illuminate\Support\Facades\Schedule;

// The change log of the mobile API: stamp new entries every minute (reads
// of GET /api/v1/changes then rarely have to), prune old ones daily,
// outside the backup window.
Schedule::command('tidebox:file-changes')->everyMinute()->withoutOverlapping();
Schedule::command('tidebox:file-changes --prune')->dailyAt('04:50')->withoutOverlapping();
