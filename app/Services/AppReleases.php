<?php

namespace App\Services;

use App\Exceptions\AppReleaseRejected;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Releases of the Android app for over-the-air updates, kept outside the
 * user files:
 *
 *   <tidebox.app_releases.path>/android/<versionCode>/tidebox-<versionName>.apk (cloudspace-... before the rename)
 *   <tidebox.app_releases.path>/android/<versionCode>/manifest.json
 *
 * store() is the only writer: publish() (tidebox:app-release) and the
 * release feed (tidebox:app-fetch, App\Services\AppReleaseFeed). publish() reads the APK
 * with the SDK build tools (aapt2 for package, versions and SDK levels,
 * apksigner for the signature and its certificate) and refuses an APK of
 * another package, one that is not newer than the latest release, and one
 * signed with another certificate than the latest release: Android would
 * refuse to install it over the app anyway, and a server that hands out a
 * differently signed build is the first sign of a stolen publish step.
 *
 * The app changed its id after 1.6.0 (LEGACY_PACKAGE, now packageName()),
 * and for Android two ids are two apps: neither updates the other. Releases
 * of both live side by side here, and "the latest release" is always the
 * latest of one package. A version code belongs to one release, whatever
 * its package: it names the folder and the download address.
 *
 * The manifest is written last (atomically), so a release without one is
 * an interrupted publish and is ignored by every reader.
 */
class AppReleases
{
    public const PLATFORM_ANDROID = 'android';

    public const MANIFEST = 'manifest.json';

    /**
     * Package of the app up to 1.6.0. Those versions ask for updates without
     * naming a package, and releases stored without one are theirs.
     */
    public const LEGACY_PACKAGE = 'app.cloudspace';

    /** Longest release note per language, in characters. */
    public const NOTES_MAX = 4000;

    private const TOOL_TIMEOUT = 120;

    /** Root of every platform's releases. */
    public function root(): string
    {
        return rtrim((string) config('tidebox.app_releases.path', storage_path('app/app-releases')), '/');
    }

    /** Folder of the Android releases. */
    public function androidDirectory(): string
    {
        return $this->root().'/'.self::PLATFORM_ANDROID;
    }

    /** How many releases of a package store() keeps. */
    public function keep(): int
    {
        return max(1, (int) config('tidebox.app_releases.keep', 5));
    }

    /** The package that can be published now. */
    public function packageName(): string
    {
        return (string) config('tidebox.app_releases.android_package', 'dev.tidebox.app');
    }

    /**
     * Manifest of the newest complete release of a package, or null when
     * there is none.
     *
     * @return array<string, mixed>|null
     */
    public function latest(string $package): ?array
    {
        foreach ($this->versionCodes() as $code) {
            $manifest = $this->find($code);

            if ($manifest !== null && $manifest['package_name'] === $package) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * Manifest of the release to install on a new phone (the web pages): the
     * newest one of the current package or, where none has been published
     * yet, the newest one there is.
     *
     * @return array<string, mixed>|null
     */
    public function latestToInstall(): ?array
    {
        $newest = null;

        foreach ($this->versionCodes() as $code) {
            $manifest = $this->find($code);

            if ($manifest === null) {
                continue;
            }

            if ($manifest['package_name'] === $this->packageName()) {
                return $manifest;
            }

            $newest ??= $manifest;
        }

        return $newest;
    }

    /**
     * Manifest of one release of any package, or null when it is missing,
     * incomplete or its APK is gone. It always names its package.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $versionCode): ?array
    {
        if ($versionCode < 1) {
            return null;
        }

        $dir = $this->androidDirectory().'/'.$versionCode;
        $raw = @file_get_contents($dir.'/'.self::MANIFEST);

        if (! is_string($raw)) {
            return null;
        }

        $manifest = json_decode($raw, true);

        if (
            ! is_array($manifest)
            || (int) ($manifest['version_code'] ?? 0) !== $versionCode
            || ! is_string($manifest['file_name'] ?? null)
            || ! self::isSafeFileName($manifest['file_name'])
        ) {
            return null;
        }

        $apk = $dir.'/'.$manifest['file_name'];

        if (! is_file($apk) || filesize($apk) !== (int) ($manifest['size'] ?? -1)) {
            return null;
        }

        if (! is_string($manifest['package_name'] ?? null) || $manifest['package_name'] === '') {
            $manifest['package_name'] = self::LEGACY_PACKAGE;
        }

        return $manifest;
    }

    /**
     * Path of a release's APK relative to the Android folder (for a disk
     * rooted there).
     *
     * @param  array<string, mixed>  $manifest
     */
    public function relativeApkPath(array $manifest): string
    {
        return ((int) $manifest['version_code']).'/'.$manifest['file_name'];
    }

    /**
     * Version codes that have a folder, newest first.
     *
     * @return list<int>
     */
    public function versionCodes(): array
    {
        $codes = [];

        foreach (@scandir($this->androidDirectory()) ?: [] as $entry) {
            if (preg_match('/^[1-9][0-9]{0,9}$/', $entry) === 1 && is_dir($this->androidDirectory().'/'.$entry)) {
                $codes[] = (int) $entry;
            }
        }

        rsort($codes);

        return $codes;
    }

    /**
     * Validate and publish an APK.
     *
     * @return array<string, mixed> the manifest written
     *
     * @throws AppReleaseRejected
     */
    public function publish(string $apk, string $notesIt, string $notesEn): array
    {
        if (! is_file($apk) || ! is_readable($apk)) {
            throw new AppReleaseRejected("There is no readable file at {$apk}.");
        }

        $notes = ['it' => self::cleanNotes($notesIt), 'en' => self::cleanNotes($notesEn)];

        foreach ($notes as $language => $text) {
            if (mb_strlen($text) > self::NOTES_MAX) {
                throw new AppReleaseRejected("The {$language} release notes are longer than ".self::NOTES_MAX.' characters.');
            }
        }

        return $this->store($apk, $this->inspect($apk), $notes);
    }

    /**
     * Whether the SDK build tools that inspect() needs are installed (on the
     * owner's build host; not in the Docker image).
     */
    public function canInspect(): bool
    {
        $tools = rtrim((string) config('tidebox.app_releases.build_tools'), '/');

        foreach (['aapt2', 'apksigner'] as $tool) {
            if (! is_file($tools.'/'.$tool) || ! is_executable($tools.'/'.$tool)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Put an APK in place as the newest release, from its details: read by
     * inspect() (publish()), or taken from the release feed and checked by
     * App\Services\AppReleaseFeed. Refuses a package other than
     * packageName(), a versionCode that is not newer than the latest release
     * of that package or that a release of another package has here, and
     * another signing certificate than the latest release's.
     *
     * @param  array{package: string, version_code: int, version_name: string, min_sdk: int, target_sdk: int, signing_cert_sha256: string}  $info
     * @param  array{it: string, en: string}  $notes
     * @return array<string, mixed> the manifest written
     *
     * @throws AppReleaseRejected
     */
    public function store(string $apk, array $info, array $notes): array
    {
        if ($info['package'] !== $this->packageName()) {
            throw new AppReleaseRejected("The APK is for package {$info['package']}, not {$this->packageName()}.");
        }

        if (preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,63}$/', $info['version_name']) !== 1 || str_contains($info['version_name'], '..')) {
            throw new AppReleaseRejected("The version name \"{$info['version_name']}\" cannot be used in a file name (letters, digits, dots, dashes).");
        }

        $directory = $this->androidDirectory();

        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new AppReleaseRejected("Cannot create {$directory}.");
        }

        $lock = fopen($directory.'/.publish.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new AppReleaseRejected('Another release is being published right now.');
        }

        try {
            $previous = $this->latest($info['package']);

            if ($previous !== null) {
                if ($info['version_code'] <= (int) $previous['version_code']) {
                    throw new AppReleaseRejected(sprintf(
                        'The APK has versionCode %d; the latest release is %d (%s). Bump the versionCode.',
                        $info['version_code'],
                        $previous['version_code'],
                        $previous['version_name'] ?? '?',
                    ));
                }

            }

            // The first release of a package is held against the newest one of
            // the other package: both ids are signed with the same key.
            $signed = $previous ?? $this->latestToInstall();

            if ($signed !== null && ! hash_equals((string) ($signed['signing_cert_sha256'] ?? ''), $info['signing_cert_sha256'])) {
                throw new AppReleaseRejected(sprintf(
                    'The APK is signed with certificate %s, the latest release with %s. Phones would refuse it as an update.',
                    $info['signing_cert_sha256'],
                    $signed['signing_cert_sha256'] ?? '?',
                ));
            }

            $taken = $this->find($info['version_code']);

            if ($taken !== null) {
                // Not of this package, or it would be $previous or older.
                throw new AppReleaseRejected(sprintf(
                    'The versionCode %d belongs to a release of %s here (%s). Bump the versionCode.',
                    $info['version_code'],
                    $taken['package_name'],
                    $taken['version_name'] ?? '?',
                ));
            }

            $target = $directory.'/'.$info['version_code'];

            if (file_exists($target)) {
                // A leftover of an interrupted publish of the same version (no
                // complete release has this code, see above).
                self::removeTree($target);
            }

            if (! @mkdir($target, 0750) && ! is_dir($target)) {
                throw new AppReleaseRejected("Cannot create {$target}.");
            }

            $fileName = 'tidebox-'.$info['version_name'].'.apk';
            $sha256 = hash_file('sha256', $apk);
            $size = filesize($apk);

            if ($sha256 === false || $size === false) {
                throw new AppReleaseRejected("Cannot read {$apk}.");
            }

            $partial = $target.'/.'.$fileName.'.part';

            if (! @copy($apk, $partial) || hash_file('sha256', $partial) !== $sha256) {
                @unlink($partial);
                throw new AppReleaseRejected("Cannot copy the APK into {$target}.");
            }

            @chmod($partial, 0640);

            if (! @rename($partial, $target.'/'.$fileName)) {
                @unlink($partial);
                throw new AppReleaseRejected("Cannot move the APK into place in {$target}.");
            }

            $manifest = [
                'platform' => self::PLATFORM_ANDROID,
                'package_name' => $info['package'],
                'version_code' => $info['version_code'],
                'version_name' => $info['version_name'],
                'file_name' => $fileName,
                'size' => $size,
                'sha256' => $sha256,
                'min_sdk' => $info['min_sdk'],
                'target_sdk' => $info['target_sdk'],
                'signing_cert_sha256' => $info['signing_cert_sha256'],
                'notes' => $notes,
                'published_at' => now()->utc()->format('Y-m-d\TH:i:sP'),
            ];

            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tmp = $target.'/.'.self::MANIFEST.'.tmp';

            if (@file_put_contents($tmp, $json."\n") === false || ! @rename($tmp, $target.'/'.self::MANIFEST)) {
                @unlink($tmp);
                throw new AppReleaseRejected("Cannot write the manifest in {$target}.");
            }

            @chmod($target.'/'.self::MANIFEST, 0640);

            $this->prune($info['version_code'], $info['package']);

            return $manifest;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * What the build tools read from an APK.
     *
     * @return array{package: string, version_code: int, version_name: string, min_sdk: int, target_sdk: int, signing_cert_sha256: string}
     *
     * @throws AppReleaseRejected
     */
    public function inspect(string $apk): array
    {
        $tools = rtrim((string) config('tidebox.app_releases.build_tools'), '/');
        $aapt2 = $tools.'/aapt2';
        $apksigner = $tools.'/apksigner';

        foreach ([$aapt2, $apksigner] as $tool) {
            if (! is_file($tool) || ! is_executable($tool)) {
                throw new AppReleaseRejected("{$tool} is missing: set TIDEBOX_ANDROID_BUILD_TOOLS to an Android SDK build-tools folder (37.0.0).");
            }
        }

        $badging = $this->run([$aapt2, 'dump', 'badging', $apk], 'aapt2');

        if (preg_match("/^package: name='([^']+)' versionCode='([0-9]+)' versionName='([^']*)'/m", $badging, $package) !== 1) {
            throw new AppReleaseRejected('aapt2 did not report the package name and versions of the APK.');
        }

        $minSdk = preg_match("/^(?:minSdkVersion|sdkVersion):'([0-9]+)'/m", $badging, $m) === 1 ? (int) $m[1] : 1;
        $targetSdk = preg_match("/^targetSdkVersion:'([0-9]+)'/m", $badging, $m) === 1 ? (int) $m[1] : $minSdk;

        // Exit code 0 only when every signature of the APK verifies.
        $certs = $this->run([$apksigner, 'verify', '--print-certs', $apk], 'apksigner');

        // "Signer #1 certificate ...", "V2 Signer: certificate ..." (one line per
        // scheme, the same certificate); a source stamp is not a signer.
        preg_match_all('/^(?!Source Stamp)[^\n]*Signer[^\n]*certificate SHA-256 digest: ([0-9a-f]{64})\s*$/mi', $certs, $matches);
        $digests = array_values(array_unique(array_map('strtolower', $matches[1])));

        if (count($digests) !== 1) {
            throw new AppReleaseRejected(count($digests) === 0
                ? 'apksigner reported no signing certificate: the APK is not signed.'
                : 'The APK has more than one signer; only APKs with a single signing certificate are published.');
        }

        $versionCode = (int) $package[2];

        if ($versionCode < 1 || $versionCode > 2_100_000_000) {
            throw new AppReleaseRejected("The versionCode {$package[2]} is out of range.");
        }

        return [
            'package' => $package[1],
            'version_code' => $versionCode,
            'version_name' => $package[3],
            'min_sdk' => $minSdk,
            'target_sdk' => $targetSdk,
            'signing_cert_sha256' => $digests[0],
        ];
    }

    /**
     * Keep the newest releases of the package just published, and always the
     * published one. Complete releases of another package are left alone; a
     * folder without a complete release counts like one of this package.
     */
    private function prune(int $published, string $package): void
    {
        $codes = array_values(array_filter(
            $this->versionCodes(),
            fn (int $code): bool => ($this->find($code)['package_name'] ?? $package) === $package,
        ));
        $keep = array_slice($codes, 0, $this->keep());

        foreach ($codes as $code) {
            if ($code !== $published && ! in_array($code, $keep, true)) {
                self::removeTree($this->androidDirectory().'/'.$code);
            }
        }
    }

    /**
     * @param  list<string>  $command
     *
     * @throws AppReleaseRejected
     */
    private function run(array $command, string $name): string
    {
        $env = [];
        $javaHome = config('tidebox.app_releases.java_home');

        if (is_string($javaHome) && $javaHome !== '') {
            $env['JAVA_HOME'] = $javaHome;
            $env['PATH'] = rtrim($javaHome, '/').'/bin:'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        }

        try {
            $result = Process::timeout(self::TOOL_TIMEOUT)->env($env)->run($command);
        } catch (Throwable $e) {
            throw new AppReleaseRejected("{$name} could not be run: ".$e->getMessage(), 0, $e);
        }

        if (! $result->successful()) {
            $why = trim($result->errorOutput()) ?: trim($result->output());

            throw new AppReleaseRejected("{$name} refused the APK: ".mb_substr($why, 0, 500));
        }

        return $result->output();
    }

    public static function cleanNotes(string $notes): string
    {
        // Literal "\n" from a shell argument becomes a line break.
        $notes = str_replace(["\r\n", "\r", '\n'], "\n", $notes);

        return trim($notes);
    }

    private static function isSafeFileName(string $name): bool
    {
        return preg_match('/^(?:tidebox|cloudspace)-[0-9A-Za-z][0-9A-Za-z._-]{0,63}\.apk$/', $name) === 1 && ! str_contains($name, '..');
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path.'/'.$entry);
            }
        }

        @rmdir($path);
    }
}
