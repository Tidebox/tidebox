<?php

use Illuminate\Support\Facades\Schedule;

// After the nightly database dump (01:30) and the off-machine backup
// (02:15), so what is purged tonight is still in last night's backup.
Schedule::command('tidebox:purge-trash')->dailyAt('04:10')->withoutOverlapping();

Schedule::command('queue:prune-failed')->weekly()->withoutOverlapping();
