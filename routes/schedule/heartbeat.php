<?php

use App\Support\ScheduleAlerts;
use Illuminate\Support\Facades\Schedule;

// Proof of life of the scheduler: storage/app/scheduler-heartbeat is
// rewritten every 5 minutes. tidebox:doctor fails and deploy/health.sh
// alerts when it is older than 15 minutes. schedule:work starts a new
// schedule:run every minute without waiting for the previous one, so a
// long command (fsck, thumbnail backfill) delays at most the beat that
// shares its minute. The short mutex (5 minutes) means a run killed in the
// middle of a beat cannot freeze the heartbeat for a day.
Schedule::call(fn () => ScheduleAlerts::beat())
    ->name('tidebox:heartbeat')
    ->everyFiveMinutes()
    ->withoutOverlapping(5);
