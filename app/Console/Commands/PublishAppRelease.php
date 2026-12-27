<?php

namespace App\Console\Commands;

use App\Exceptions\AppReleaseRejected;
use App\Services\AppReleases;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Publish a build of the Android app for over-the-air updates (see
 * App\Services\AppReleases and "App updates" in docs/mobile-api.md).
 *
 * Run by scripts/release.sh of the app repository after a release build.
 * Refuses an APK of another package than tidebox.app_releases.android_package,
 * one whose versionCode is not greater than the latest release of that
 * package, and one signed with another certificate.
 */
class PublishAppRelease extends Command
{
    protected $signature = 'tidebox:app-release
        {apk : Path of the signed release APK}
        {--notes-it= : Release notes in Italian (use \n for a line break)}
        {--notes-en= : Release notes in English (use \n for a line break)}';

    protected $description = 'Publish a signed Android APK as the latest app release (over-the-air updates)';

    public function handle(AppReleases $releases): int
    {
        $apk = (string) $this->argument('apk');

        try {
            $manifest = $releases->publish(
                $apk,
                (string) ($this->option('notes-it') ?? ''),
                (string) ($this->option('notes-en') ?? ''),
            );
        } catch (AppReleaseRejected $e) {
            $this->error('Not published: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Published %s %s (versionCode %d) to %s/%d.',
            OutputFormatter::escape((string) $manifest['package_name']),
            OutputFormatter::escape((string) $manifest['version_name']),
            $manifest['version_code'],
            OutputFormatter::escape($releases->androidDirectory()),
            $manifest['version_code'],
        ));
        $this->line('  size     '.$manifest['size'].' bytes');
        $this->line('  sha256   '.$manifest['sha256']);
        $this->line('  cert     '.$manifest['signing_cert_sha256']);
        $this->line('  min SDK  '.$manifest['min_sdk'].', target SDK '.$manifest['target_sdk']);

        if ($manifest['notes']['it'] === '' && $manifest['notes']['en'] === '') {
            $this->warn('No release notes were given.');
        }

        return self::SUCCESS;
    }
}
