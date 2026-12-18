<?php

use Illuminate\Support\Facades\Schedule;

// Quick sign-in requests and revoked devices: expire what ran out of time,
// delete what finished more than 30 days ago. Outside the backup window.
Schedule::command('tidebox:purge-login-requests')->dailyAt('04:40')->withoutOverlapping();
