<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Read the backups back: restic check of every enabled destination (or the
 * one given), with a share of the stored data read and verified. Weekly on
 * its own (routes/schedule/backup.php). Exit code 1 when a check failed.
 */
class BackupCheckCommand extends Command
{
    protected $signature = 'tidebox:backup-check
        {--destination= : Only this destination (id from tidebox:backup-destination list)}
        {--subset= : Share of the data to read back, e.g. 5% or 100% (default tidebox.backup.check_subset)}';

    protected $description = 'Check that the backups can be read back';

    public function handle(BackupRunner $runner): int
    {
        $destination = $this->option('destination');
        $subset = $this->option('subset');

        if (is_string($subset) && $subset !== '' && ! preg_match('/^(100|[1-9]\d?)(\.\d+)?%$/', $subset)) {
            $this->error('Write the share as a percentage, for example 5% or 100%.');

            return self::INVALID;
        }

        try {
            $runs = $runner->check(
                is_string($destination) && $destination !== '' ? (int) $destination : null,
                is_string($subset) && $subset !== '' ? $subset : null,
                fn (string $line) => $this->line(OutputFormatter::escape($line)),
            );
        } catch (ResticException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        if ($runs === []) {
            $this->info('No backup destination to check.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($runs as $run) {
            $name = OutputFormatter::escape((string) $run->destination?->name);

            if ($run->status === BackupRun::OK) {
                $this->info("{$name}: the backups read back correctly.");
            } else {
                $failed++;
                $this->error("{$name}: ({$run->error_code}) ".OutputFormatter::escape((string) $run->error));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
