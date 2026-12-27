<?php

use App\Services\Backup\BackupSchedule;
use Illuminate\Support\Facades\Schedule;

// Expired resumable uploads, old finished upload sessions, stale scratch
// and part files, expired fsck quarantine batches. Cheap: every hour.
Schedule::command('tidebox:prune-uploads')->hourly()->withoutOverlapping();

// Existence and size of every blob, dangling thumbnails, renditions of
// deleted content. Sunday 05:00 in the server's time zone, like the
// backups and as the Backups page says: after the nightly dump (01:30) and
// the off-machine backup (02:15). It may meet the trash purge (04:10 UTC):
// what goes meanwhile is checked again, not reported. The result goes
// to <backup.path>/last-check.json for the Backups page.
// `--checksums` (reads the whole store) and `--delete-orphans` stay manual.
Schedule::command('tidebox:fsck --quick')
    ->weeklyOn(0, '05:00')
    ->timezone(BackupSchedule::timezone())
    ->withoutOverlapping();
