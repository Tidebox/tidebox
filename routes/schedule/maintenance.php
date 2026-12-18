<?php

use Illuminate\Support\Facades\Schedule;

// Expired resumable uploads, old finished upload sessions, stale scratch
// and part files, expired fsck quarantine batches. Cheap: every hour.
Schedule::command('tidebox:prune-uploads')->hourly()->withoutOverlapping();

// Existence and size of every blob, dangling thumbnails, renditions of
// deleted content. Sunday 05:00, after the nightly dump (01:30), the
// off-machine backup (02:15) and the trash purge (04:10). The result goes
// to <backup.path>/last-check.json for the Backups page.
// `--checksums` (reads the whole store) and `--delete-orphans` stay manual.
Schedule::command('tidebox:fsck --quick')->weeklyOn(0, '05:00')->withoutOverlapping();
