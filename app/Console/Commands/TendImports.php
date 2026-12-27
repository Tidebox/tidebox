<?php

namespace App\Console\Commands;

use App\Services\Import\Imports;
use Illuminate\Console\Command;

/** Keeps the imports of archives going (App\Services\Import\Imports); run by the schedule. */
class TendImports extends Command
{
    protected $signature = 'tidebox:imports
        {--prune : Delete the lists of what old archives held, and imports nobody came back to}';

    protected $description = 'Put imports of archives back to work after a restart (every minute); --prune cleans up old ones';

    public function handle(Imports $imports): int
    {
        if ($this->option('prune')) {
            $this->line('Imports cleaned up: '.$imports->prune().'.');

            return self::SUCCESS;
        }

        $count = $imports->nudge();

        if ($count > 0) {
            $this->line("Imports put back to work: {$count}.");
        }

        return self::SUCCESS;
    }
}
