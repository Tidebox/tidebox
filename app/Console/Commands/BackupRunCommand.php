<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Back up now, in the foreground: dump the database, then a snapshot to
 * every enabled destination (or the one given), the retention, and with
 * --prune the space of removed backups freed. The nightly run is the same
 * thing through the queue (App\Jobs\RunBackup).
 *
 * Exit code 0 when every destination got its backup (warnings included),
 * 1 otherwise.
 */
class BackupRunCommand extends Command
{
    protected $signature = 'tidebox:backup-run
        {--destination= : Only this destination (id from tidebox:backup-destination list)}
        {--prune : Also free the space of the backups the retention removes (done on Sundays anyway)}';

    protected $description = 'Back up the files and the database to the backup destinations now';

    public function handle(BackupRunner $runner): int
    {
        $destination = $this->option('destination');
        $destinationId = is_string($destination) && $destination !== '' ? (int) $destination : null;

        try {
            $runs = $runner->backup(
                'manual',
                $destinationId,
                $this->option('prune') ? true : null,
                fn (string $line) => $this->line(OutputFormatter::escape($line)),
            );
        } catch (ResticException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        if ($runs === []) {
            if ($destinationId !== null) {
                $this->error("There is no destination {$destinationId}.");

                return self::FAILURE;
            }

            $this->info('The database was dumped. No backup destination is set up yet, so the files were not backed up.');
            $this->line('Add one: ./tidebox backup disk  (a disk of this computer)  or  ./tidebox backup add sftp user@host:/folder');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($runs as $run) {
            $name = OutputFormatter::escape((string) $run->destination?->name);

            match ($run->status) {
                BackupRun::OK => $this->info("{$name}: done."),
                BackupRun::WARNING => $this->warn("{$name}: done, with a warning: ".OutputFormatter::escape((string) $run->error)),
                default => $this->error("{$name}: failed ({$run->error_code}): ".OutputFormatter::escape((string) $run->error)),
            };

            if ($run->status === BackupRun::FAILED) {
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
