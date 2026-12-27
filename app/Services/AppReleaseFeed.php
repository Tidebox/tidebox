<?php

namespace App\Services;

use App\Exceptions\AppReleaseRejected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Takes new Android app releases from the public release feed
 * (tidebox.app_releases.feed, a JSON document on tidebox.dev), so a server
 * that never runs tidebox:app-release still offers updates to its phones.
 * Run by tidebox:app-fetch, daily from the scheduler when a feed is set
 * (the Docker image sets it; bare metal leaves it empty).
 *
 * The feed describes one release (the format is in docs/mobile-api.md,
 * "Release feed"). Before anything is downloaded it must name this
 * server's package (AppReleases::packageName()), a versionCode newer than
 * the latest release of that package here, and the signing certificate
 * pinned in tidebox.app_releases.signing_cert (when set). The APK is then
 * downloaded over HTTPS with a size cap and kept only when its size and
 * SHA-256 match the feed and it is a zip.
 * With the SDK build tools installed, the APK itself is inspected and must
 * agree with the feed; without them (the Docker image) the feed's details
 * are used, and Android checks the signature against the installed app
 * when the phone installs the update. AppReleases::store() then refuses a
 * certificate other than the one of the latest release, as for a manual
 * publish.
 */
class AppReleaseFeed
{
    /** An APK larger than this is refused (bytes). */
    public const MAX_APK_BYTES = 200 * 1024 * 1024;

    /** The feed document itself may not be larger than this (bytes). */
    private const MAX_FEED_BYTES = 64 * 1024;

    private const FEED_TIMEOUT = 20;

    private const DOWNLOAD_TIMEOUT = 600;

    public function __construct(private AppReleases $releases) {}

    public function url(): string
    {
        return trim((string) config('tidebox.app_releases.feed'));
    }

    /**
     * Check the feed once and take its release when it is new.
     *
     * @return array{state: 'off'|'none'|'current'|'published', manifest: array<string, mixed>|null, feed: array<string, mixed>|null}
     *
     * @throws AppReleaseRejected when the feed cannot be read or its release is refused
     */
    public function fetch(): array
    {
        $url = $this->url();

        if ($url === '') {
            return ['state' => 'off', 'manifest' => null, 'feed' => null];
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new AppReleaseRejected("The release feed must be an https:// address, not {$url}.");
        }

        $feed = $this->readFeed($url);

        if ($feed === null) {
            return ['state' => 'none', 'manifest' => null, 'feed' => null];
        }

        $latest = $this->releases->latest($feed['package_name']);

        if ($latest !== null && (int) $latest['version_code'] >= $feed['version_code']) {
            return ['state' => 'current', 'manifest' => $latest, 'feed' => $feed];
        }

        $directory = $this->releases->root();

        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new AppReleaseRejected("Cannot create {$directory}.");
        }

        $partial = $directory.'/.feed-'.bin2hex(random_bytes(8)).'.apk.part';

        try {
            $this->download($feed['url'], $partial, $feed['size']);

            if (filesize($partial) !== $feed['size']) {
                throw new AppReleaseRejected(sprintf('The APK has %d bytes; the feed says %d.', (int) filesize($partial), $feed['size']));
            }

            if (! hash_equals($feed['sha256'], (string) hash_file('sha256', $partial))) {
                throw new AppReleaseRejected('The SHA-256 of the downloaded APK does not match the feed.');
            }

            $magic = (string) @file_get_contents($partial, false, null, 0, 4);

            if ($magic !== "PK\x03\x04") {
                throw new AppReleaseRejected('The downloaded file is not an APK (not a zip archive).');
            }

            $info = [
                'package' => $feed['package_name'],
                'version_code' => $feed['version_code'],
                'version_name' => $feed['version_name'],
                'min_sdk' => $feed['min_sdk'],
                'target_sdk' => $feed['target_sdk'],
                'signing_cert_sha256' => $feed['signing_cert_sha256'],
            ];

            if ($this->releases->canInspect()) {
                $read = $this->releases->inspect($partial);

                foreach (['package', 'version_code', 'version_name', 'signing_cert_sha256'] as $key) {
                    if ($read[$key] !== $info[$key]) {
                        throw new AppReleaseRejected("The APK's {$key} is {$read[$key]}; the feed says {$info[$key]}.");
                    }
                }

                $info = $read;
            }

            $manifest = $this->releases->store($partial, $info, $feed['notes']);
        } finally {
            @unlink($partial);
        }

        return ['state' => 'published', 'manifest' => $manifest, 'feed' => $feed];
    }

    /**
     * The feed's release, validated; null when the feed does not exist yet
     * (404) or publishes nothing for this platform.
     *
     * @return array{package_name: string, version_code: int, version_name: string, url: string, size: int, sha256: string, min_sdk: int, target_sdk: int, signing_cert_sha256: string, notes: array{it: string, en: string}}|null
     *
     * @throws AppReleaseRejected
     */
    private function readFeed(string $url): ?array
    {
        try {
            $response = Http::timeout(self::FEED_TIMEOUT)
                ->accept('application/json')
                ->withUserAgent('Tidebox/'.config('app.version', 'dev'))
                ->get($url);
        } catch (ConnectionException $e) {
            throw new AppReleaseRejected('The release feed cannot be reached: '.$e->getMessage(), 0, $e);
        }

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new AppReleaseRejected("The release feed answered HTTP {$response->status()}.");
        }

        if (strlen($response->body()) > self::MAX_FEED_BYTES) {
            throw new AppReleaseRejected('The release feed is larger than '.self::MAX_FEED_BYTES.' bytes.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new AppReleaseRejected('The release feed is not a JSON object.');
        }

        $release = is_array($data['android'] ?? null) ? $data['android'] : null;

        if ($release === null) {
            return null;
        }

        return $this->validate($release);
    }

    /**
     * @param  array<mixed>  $release
     * @return array{package_name: string, version_code: int, version_name: string, url: string, size: int, sha256: string, min_sdk: int, target_sdk: int, signing_cert_sha256: string, notes: array{it: string, en: string}}
     *
     * @throws AppReleaseRejected
     */
    private function validate(array $release): array
    {
        $string = static fn (string $key): string => is_string($release[$key] ?? null) ? trim($release[$key]) : '';
        $int = static fn (string $key): int => is_int($release[$key] ?? null) ? $release[$key] : 0;

        $feed = [
            'package_name' => $string('package_name'),
            'version_code' => $int('version_code'),
            'version_name' => $string('version_name'),
            'url' => $string('url'),
            'size' => $int('size'),
            'sha256' => strtolower($string('sha256')),
            'min_sdk' => $int('min_sdk'),
            'target_sdk' => $int('target_sdk'),
            'signing_cert_sha256' => strtolower($string('signing_cert_sha256')),
        ];

        if ($feed['package_name'] !== $this->releases->packageName()) {
            throw new AppReleaseRejected("The feed's release is for package {$feed['package_name']}, not {$this->releases->packageName()}.");
        }

        if ($feed['version_code'] < 1 || $feed['version_code'] > 2_100_000_000) {
            throw new AppReleaseRejected('The feed has no valid version_code.');
        }

        if (! str_starts_with(strtolower($feed['url']), 'https://') || filter_var($feed['url'], FILTER_VALIDATE_URL) === false) {
            throw new AppReleaseRejected('The feed must give the APK as an https:// address.');
        }

        if ($feed['size'] < 1 || $feed['size'] > self::MAX_APK_BYTES) {
            throw new AppReleaseRejected('The feed gives no valid size (at most '.self::MAX_APK_BYTES.' bytes).');
        }

        foreach (['sha256', 'signing_cert_sha256'] as $key) {
            if (preg_match('/^[0-9a-f]{64}$/', $feed[$key]) !== 1) {
                throw new AppReleaseRejected("The feed's {$key} is not a SHA-256 in hex.");
            }
        }

        $pinned = strtolower(trim((string) config('tidebox.app_releases.signing_cert')));

        if ($pinned !== '' && ! hash_equals($pinned, $feed['signing_cert_sha256'])) {
            throw new AppReleaseRejected("The feed's release is signed with certificate {$feed['signing_cert_sha256']}, not the expected {$pinned}.");
        }

        if ($feed['min_sdk'] < 1) {
            throw new AppReleaseRejected('The feed has no valid min_sdk.');
        }

        $feed['target_sdk'] = max($feed['target_sdk'], $feed['min_sdk']);

        $notes = is_array($release['notes'] ?? null) ? $release['notes'] : [];
        $feed['notes'] = [];

        foreach (['it', 'en'] as $language) {
            $text = AppReleases::cleanNotes(is_string($notes[$language] ?? null) ? $notes[$language] : '');
            $feed['notes'][$language] = mb_substr($text, 0, AppReleases::NOTES_MAX);
        }

        return $feed;
    }

    /**
     * Stream the APK to $target, stopping once it is larger than the feed
     * said.
     *
     * @throws AppReleaseRejected
     */
    private function download(string $url, string $target, int $size): void
    {
        $out = @fopen($target, 'xb');

        if ($out === false) {
            throw new AppReleaseRejected("Cannot write {$target}.");
        }

        try {
            $response = Http::timeout(self::DOWNLOAD_TIMEOUT)
                ->withUserAgent('Tidebox/'.config('app.version', 'dev'))
                ->withOptions(['stream' => true])
                ->get($url);

            if (! $response->successful()) {
                throw new AppReleaseRejected("The APK download answered HTTP {$response->status()}.");
            }

            $body = $response->toPsrResponse()->getBody();
            $written = 0;

            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                $written += strlen($chunk);

                if ($written > $size) {
                    throw new AppReleaseRejected("The APK is larger than the {$size} bytes the feed says.");
                }

                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new AppReleaseRejected("Cannot write {$target} (disk full?).");
                }
            }
        } catch (AppReleaseRejected $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AppReleaseRejected('The APK download failed: '.$e->getMessage(), 0, $e);
        } finally {
            fclose($out);
        }
    }
}
