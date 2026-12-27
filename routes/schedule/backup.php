<?php

use App\Jobs\RunBackup;
use App\Models\BackupDestination;
use App\Services\Backup\BackupSchedule;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

/** Whether backups made by Tidebox itself are set up (docs/plan/backups.md). */
$backupHasDestinations = static function (): bool {
    try {
        return Schema::hasTable('backup_destinations')
            && BackupDestination::query()->where('enabled', true)->exists();
    } catch (Throwable) {
        return false;
    }
};

// The time chosen in Settings > Backups (tidebox.backup.time, 01:30), in
// the server's time zone (BackupSchedule).

// The nightly database dump, when this instance takes it itself
// (tidebox.backup.schedule: on in the Docker image) and no destination is
// set up (a backup dumps the database first anyway). On bare metal root's
// crontab runs deploy/backup-cloudspace.sh at 01:30 instead, which also
// copies the dump off the machine. Keeps tidebox.backup.keep dumps.
Schedule::command('tidebox:backup')
    ->dailyAt(BackupSchedule::time())
    ->timezone(BackupSchedule::timezone())
    ->when(static fn (): bool => (bool) config('tidebox.backup.schedule') && ! $backupHasDestinations())
    ->withoutOverlapping();

// The backup to every destination: database dump, then a snapshot of the
// files, the retention, and on Sundays freeing the space of the backups
// that went. Run by the backup service (or a worker that takes the backup
// queue), so the scheduler is never busy for hours.
Schedule::job(new RunBackup(RunBackup::BACKUP), 'backup', 'backup')
    ->name('tidebox:backup-run')
    ->dailyAt(BackupSchedule::time())
    ->timezone(BackupSchedule::timezone())
    ->when($backupHasDestinations)
    ->withoutOverlapping();

// Reading part of every backup back, so a damaged disk shows up before
// the day it is needed. Sundays, three hours after the backup.
Schedule::job(new RunBackup(RunBackup::CHECK), 'backup', 'backup')
    ->name('tidebox:backup-check')
    ->weeklyOn(0, BackupSchedule::checkTime())
    ->timezone(BackupSchedule::timezone())
    ->when($backupHasDestinations)
    ->withoutOverlapping();
