<?php

use App\Console\LegacyCommandAlias;
use App\Support\ScheduleAlerts;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;

/*
|--------------------------------------------------------------------------
| Console routes and schedule
|--------------------------------------------------------------------------
|
| Scheduled work lives in routes/schedule/, one file per area, loaded here
| in alphabetical order. To schedule something, add a file. Every scheduled
| command uses withoutOverlapping().
|
| ScheduleAlerts::apply() then gives every event an onFailure hook that
| alerts the owner through the host notifier (see App\Support\ScheduleAlerts).
|
*/

foreach (glob(__DIR__.'/schedule/*.php') ?: [] as $scheduleFile) {
    require $scheduleFile;
}

ScheduleAlerts::apply(app(Schedule::class));

// The commands were called cloudspace:* before the rename to Tidebox; the
// old names keep working (hidden) for cron jobs, units and scripts.
Artisan::starting(function (Artisan $artisan): void {
    foreach (LegacyCommandAlias::NAMES as $name) {
        $artisan->add(new LegacyCommandAlias('cloudspace:'.$name, 'tidebox:'.$name));
    }
});
