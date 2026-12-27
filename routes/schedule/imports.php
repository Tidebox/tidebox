<?php

use Illuminate\Support\Facades\Schedule;

// An import of archives whose worker was killed (an update, a restart, a
// power cut) goes on by itself within minutes. One indexed query when
// there is none.
Schedule::command('tidebox:imports')->everyMinute()->withoutOverlapping(10);

Schedule::command('tidebox:imports --prune')->dailyAt('04:40')->withoutOverlapping();
