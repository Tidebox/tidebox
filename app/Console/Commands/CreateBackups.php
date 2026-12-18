<?php

namespace App\Console\Commands;

use App\Exceptions\BackupFailed;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Dump the database into <backup.path>/db (see BackupService::run()).
 *
 * Not scheduled by Laravel: the host's backup cron script runs it at 01:30,
 * before restic copies the dump directory and the blob store off the
 * machine, and deploy.sh runs it with --label=predeploy before every
 * migration. Exit code 1 when no dump was written.
 */
class CreateBackups extends Command
{
    protected $signature = 'tidebox:backup
        {--label= : Word added to the file name, e.g. predeploy (letters, digits and dashes)}';

    protected $description = 'Dump the database (with a manifest) into the backup directory and prune old dumps';

    public function handle(BackupService $backups): int
    {
        $label = $this->option('label');

        try {
            $result = $backups->run(is_string($label) ? $label : null);
        } catch (BackupFailed $e) {
            $this->error('Backup failed ('.$e->reason.'): '.OutputFormatter::escape($e->getMessage()));

            if ($e->reason !== BackupFailed::BUSY) {
                report($e);
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->error('Backup failed: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Database dumped to %s/%s (%s).',
            OutputFormatter::escape($backups->dbDirectory()),
            $result['name'],
            self::bytes($result['bytes']),
        ));

        $counts = $result['manifest']['counts'] ?? null;

        if (is_array($counts) && $counts !== []) {
            $this->line('Rows: '.collect($counts)->map(fn ($n, $table) => "{$table} {$n}")->implode(', '));
        }

        if (isset($result['manifest']['error'])) {
            $this->warn('The manifest could not be written: '.OutputFormatter::escape((string) $result['manifest']['error']));
        }

        if ($result['pruned'] !== []) {
            $this->line('Removed '.count($result['pruned']).' old dump(s): '.implode(', ', $result['pruned']));
        }

        return self::SUCCESS;
    }

    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }
}
