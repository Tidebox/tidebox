<?php

namespace App\Console\Commands;

use App\Models\AccountLink;
use App\Services\Users\AccountLinks;
use Illuminate\Console\Command;

/**
 * Housekeeping for Settings > Users: invite and password reset links that
 * expired or were used more than AccountLink::RETENTION_DAYS days ago are
 * deleted. Until then an expired invite stays in the list, where the admin
 * can make a new link for it or revoke it.
 */
class PruneAccountLinks extends Command
{
    protected $signature = 'tidebox:prune-account-links {--days= : Keep expired and used links this many days}';

    protected $description = 'Delete old invite and password reset links';

    public function handle(AccountLinks $links): int
    {
        $days = max(0, (int) ($this->option('days') ?? AccountLink::RETENTION_DAYS));
        $deleted = $links->prune($days);

        $this->info("Deleted {$deleted} invite or password reset link(s) expired or used more than {$days} day(s) ago.");

        return self::SUCCESS;
    }
}
