<?php

namespace App\Console\Commands;

use App\Services\FileChangeLog;
use Illuminate\Console\Command;

/**
 * Maintenance of the change log of the mobile API (App\Services\FileChangeLog):
 *
 *  - always: stamps committed rows with their feed position (keeps
 *    last_seq fresh, so reads of the feed rarely have to);
 *  - --prune: deletes rows older than tidebox.changes_retention_days;
 *  - --reset: gives the log a new id, which voids every cursor the apps
 *    hold (they resynchronise). Part of the restore runbook: a database
 *    restored from a backup must not answer cursors made after it.
 */
class FileChanges extends Command
{
    protected $signature = 'tidebox:file-changes
        {--prune : Also delete entries older than the retention period}
        {--reset : Void every cursor handed out so far (after a database restore)}';

    protected $description = 'Stamp, prune or reset the change log of the mobile API';

    public function handle(FileChangeLog $log): int
    {
        if ($this->option('reset')) {
            $log->reset();
            $this->info('Change log reset: every app will resynchronise.');
        }

        $stamped = 0;

        do {
            $batch = $log->stamp();
            $stamped += $batch;
        } while ($batch >= FileChangeLog::STAMP_MAX);

        if ($stamped > 0 || $this->getOutput()->isVerbose()) {
            $this->line("Stamped {$stamped} change(s).");
        }

        if ($this->option('prune')) {
            $days = FileChangeLog::retentionDays();
            $deleted = $log->prune($days);
            $this->line("Pruned {$deleted} change(s) older than {$days} days.");
        }

        return self::SUCCESS;
    }
}
