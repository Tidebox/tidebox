<?php

use Illuminate\Support\Facades\Schedule;

// The nightly database dump, when this instance takes it itself
// (tidebox.backup.schedule: on in the Docker image). On bare metal root's
// crontab runs deploy/backup-cloudspace.sh at 01:30 instead, which also
// copies the dump off the machine. Keeps tidebox.backup.keep dumps.
Schedule::command('tidebox:backup')
    ->dailyAt('01:30')
    ->when(static fn (): bool => (bool) config('tidebox.backup.schedule'))
    ->withoutOverlapping();
