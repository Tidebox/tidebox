<?php

namespace App\Console\Commands;

use App\Models\File;
use Illuminate\Console\Command;
use Throwable;

class PurgeTrash extends Command
{
    protected $signature = 'tidebox:purge-trash {--days= : Override the configured retention period}';

    /*
     * Stale upload parts and scratch files are removed by
     * tidebox:prune-uploads (hourly), not here.
     */
    protected $description = 'Permanently delete trashed files older than the retention period';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('tidebox.trash_retention_days'));
        $cutoff = now()->subDays($days);

        $expired = File::query()
            ->trashed()
            ->where('trashed_at', '<', $cutoff)
            ->whereDoesntHave('parent', fn ($q) => $q->where('is_trashed', true))
            ->get();

        $purged = 0;
        $failed = 0;

        foreach ($expired as $file) {
            try {
                $file->forceDeleteTree();
                $purged++;
            } catch (Throwable $e) {
                // One item that cannot be deleted must not keep the rest.
                report($e);
                $failed++;
                $this->error("Could not purge \"{$file->name}\" ({$file->id}): {$e->getMessage()}");
            }
        }

        $this->info("Purged {$purged} trashed item(s) older than {$days} day(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
