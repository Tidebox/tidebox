<?php

namespace App\Console\Commands;

use App\Exceptions\AppReleaseRejected;
use App\Services\AppReleaseFeed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Take the newest Android app release from the public release feed
 * (App\Services\AppReleaseFeed), so phones paired with this server get
 * over-the-air updates without anyone running tidebox:app-release here.
 *
 * Daily from the scheduler when tidebox.app_releases.feed is set. A feed
 * that cannot be reached or a release that is refused is logged and
 * reported, but the run still succeeds unless --strict is given: a day
 * without the network must not raise a scheduler alert, and the next run
 * tries again.
 */
class FetchAppRelease extends Command
{
    protected $signature = 'tidebox:app-fetch
        {--strict : Exit with an error when the feed cannot be read or its release is refused}';

    protected $description = 'Take the newest Android app release from the public release feed (over-the-air updates)';

    public function handle(AppReleaseFeed $feed): int
    {
        try {
            $result = $feed->fetch();
        } catch (AppReleaseRejected $e) {
            Log::warning('tidebox:app-fetch: '.$e->getMessage(), ['feed' => $feed->url()]);
            $this->warn('Nothing taken: '.OutputFormatter::escape($e->getMessage()));

            return $this->option('strict') ? self::FAILURE : self::SUCCESS;
        }

        $manifest = $result['manifest'];

        match ($result['state']) {
            'off' => $this->line('No release feed is set (TIDEBOX_APP_RELEASES_FEED).'),
            'none' => $this->line('The release feed publishes no Android release yet.'),
            'current' => $this->line(sprintf(
                'Up to date: the feed has versionCode %d, this server %d.',
                $result['feed']['version_code'] ?? 0,
                $manifest['version_code'] ?? 0,
            )),
            'published' => $this->info(sprintf(
                'Took %s %s (versionCode %d) from the release feed.',
                OutputFormatter::escape((string) $manifest['package_name']),
                OutputFormatter::escape((string) $manifest['version_name']),
                $manifest['version_code'],
            )),
        };

        return self::SUCCESS;
    }
}
