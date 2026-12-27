<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use App\Services\BlobStore;
use App\Services\Mail\MailServer;
use App\Services\Mail\Outbox;
use App\Services\Ml\MlClient;
use App\Support\ScheduleAlerts;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Production readiness check, run by deploy.sh (installed as cloudspace-deploy) after every deploy
 * and by hand whenever something looks wrong.
 *
 * Every check ends as ok, warn or fail; the command exits 1 when any check
 * failed and names it. What it covers: environment and debug, APP_KEY,
 * database and pending migrations, the blob root (writable, sentinel,
 * free space), the scratch and PHP temp directories (same device as the
 * blobs, so finishing an upload is a rename and nothing lands on the system
 * disk), single-user switches, trusted proxies, the session cookie, PHP
 * extensions, ffmpeg/ffprobe, the optional ML service,
 * upload limits against the chunk size, the user it runs as, Laravel's
 * caches, the scheduler heartbeat and the backup alert.
 *
 * The upload limits and PHP temp directories that matter are those of the
 * php-fpm pool, not of the CLI: they are read from the installed pool file
 * (/etc/php/8.3/fpm/pool.d/cloudspace.conf, or --fpm-pool), else from the
 * repository copy deploy/php-fpm/cloudspace.conf, else from this PHP.
 *
 * --no-env-check skips the checks that only a deployed production
 * instance can pass (APP_ENV, cached config/routes/events), so the command
 * can be run on a development checkout or in tests.
 */
class Doctor extends Command
{
    protected $signature = 'tidebox:doctor
        {--first-run : A missing scheduler heartbeat or backup is only a warning (first deploy)}
        {--no-env-check : Skip the production-only checks (APP_ENV, cached config/routes/events)}
        {--fpm-pool= : The php-fpm pool file to read upload limits and temp directories from}
        {--min-free-gb=20 : Free space the blob volume must keep, in GiB}
        {--json : Print the result as JSON}';

    protected $description = 'Check that this Tidebox instance is ready to run in production';

    /** Installed pool file (deploy/install.sh copies it there). */
    public const INSTALLED_POOL = '/etc/php/8.3/fpm/pool.d/cloudspace.conf';

    /** Extensions every deployment needs (the database driver adds its own). */
    public const REQUIRED_EXTENSIONS = [
        'ctype', 'dom', 'exif', 'fileinfo', 'filter', 'intl', 'mbstring', 'openssl',
        'pdo', 'session', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip',
    ];

    /** Extensions that are strongly advised (queue timeouts, user checks). */
    public const ADVISED_EXTENSIONS = ['pcntl', 'posix'];

    /** @var list<array{check: string, status: string, detail: string}> */
    private array $results = [];

    public function handle(): int
    {
        $envCheck = ! $this->option('no-env-check');
        $firstRun = (bool) $this->option('first-run');

        $this->probe('environment', fn () => $this->checkEnvironment($envCheck));
        $this->probe('debug', fn () => config('app.debug')
            ? $this->failed('APP_DEBUG is on: error pages would show code, paths and settings')
            : $this->passed('off'));
        $this->probe('app key', fn () => blank(config('app.key'))
            ? $this->failed('APP_KEY is not set (php artisan key:generate, then store it in the password manager)')
            : $this->passed('set'));
        $this->probe('app url', fn () => $this->checkAppUrl());
        $this->probe('database', fn () => $this->checkDatabase());
        $this->probe('migrations', fn () => $this->checkMigrations());

        $root = $this->blobRoot();
        $this->probe('blob root', fn () => $this->checkBlobRoot($root));
        $this->probe('store sentinel', fn () => $this->checkSentinel($root));
        $this->probe('free space', fn () => $this->checkFreeSpace($root));
        $this->probe('scratch directory', fn () => $this->checkSameDevice('tidebox.tmp_path', (string) config('tidebox.tmp_path'), $root));

        $fpm = $this->fpmSettings();
        $this->probe('php-fpm settings', fn () => match (true) {
            $fpm['source'] === 'cli' => $this->warned('no pool file found, the values below are those of this PHP CLI'),
            $envCheck && $fpm['source'] !== self::INSTALLED_POOL && $fpm['source'] !== $this->option('fpm-pool') => $this->warned(self::INSTALLED_POOL.' not found; read the repository copy '.$fpm['source']),
            default => $this->passed($fpm['source']),
        });
        $this->probe('upload_tmp_dir', fn () => $this->checkSameDevice('upload_tmp_dir', $fpm['upload_tmp_dir'], $root));
        $this->probe('sys_temp_dir', fn () => $this->checkSameDevice('sys_temp_dir', $fpm['sys_temp_dir'], $root));
        $this->probe('post_max_size', fn () => $this->checkPostSize($fpm['post_max_size']));

        $this->probe('registration', fn () => config('tidebox.registration')
            ? $this->failed('TIDEBOX_REGISTRATION is true: anybody who reaches the site can create an account')
            : $this->passed('closed'));
        $this->probe('e-mail', fn () => $this->checkMail());
        $this->probe('password reset', fn () => match (true) {
            ! config('tidebox.password_reset') => $this->passed('closed'),
            MailServer::configured() => $this->passed('open, by e-mail'),
            default => $this->warned('switched on, but closed until a mail server is set up'),
        });
        $this->probe('trusted proxies', fn () => $this->checkProxies());
        $this->probe('session cookie', fn () => config('session.secure') === true
            ? $this->passed('secure')
            : $this->failed('SESSION_SECURE_COOKIE is not true: the session cookie would also travel over plain HTTP'));
        $this->probe('php extensions', fn () => $this->checkExtensions());
        $this->probe('ffmpeg', fn () => $this->checkBinary((string) config('tidebox.thumbnails.ffmpeg', 'ffmpeg'), true));
        $this->probe('ffprobe', fn () => $this->checkBinary((string) config('tidebox.ffprobe', 'ffprobe'), true));
        $this->probe('pdftoppm', fn () => $this->checkBinary((string) config('tidebox.thumbnails.pdftoppm', 'pdftoppm'), false));
        $this->probe('ml service', fn () => $this->checkMlService());
        $this->probe('user', fn () => $this->checkUser());
        $this->probe('writable directories', fn () => $this->checkWritableAppDirs());
        $this->probe('caches', fn () => $this->checkCaches($envCheck));
        $this->probe('scheduler heartbeat', fn () => $this->checkHeartbeat($firstRun));
        $this->probe('backup', fn () => $this->checkBackup($firstRun));

        return $this->report();
    }

    // ------------------------------------------------------------------
    // Checks
    // ------------------------------------------------------------------

    /** Outgoing e-mail is optional (docs/email.md); one that does not work is worth a look. */
    private function checkMail(): array
    {
        $server = MailServer::describe();

        if ($server['unreadable']) {
            return $this->warned('the saved mail password cannot be read with this APP_KEY: enter it again in Settings > E-mail and alerts');
        }

        if ($server['source'] === null) {
            return $this->passed('not set up: no alerts, invites are sent by hand');
        }

        $name = $server['host'] === null ? $server['mailer'] : "{$server['host']}:{$server['port']}";
        $failure = app(Outbox::class)->lastFailure();

        return $failure === null
            ? $this->passed($name)
            : $this->warned("{$name}: the last e-mail did not go out ({$failure['at']}): {$failure['message']}");
    }

    /** The optional ML service (docs/ml.md): only a warning when set up but not working. */
    private function checkMlService(): array
    {
        $status = app(MlClient::class)->status(fresh: true);
        $version = (string) ($status['info']['version'] ?? '');

        return match ($status['state']) {
            'disabled' => $this->skipped('not configured (TIDEBOX_ML_URL is empty): ML features are off'),
            'ok' => $this->passed('tidebox-ml '.$version.' at '.config('tidebox.ml.url')),
            'unauthorized' => $this->warned('the service refused TIDEBOX_ML_TOKEN: use the token it was started with'),
            'incompatible' => $this->warned('tidebox-ml '.$version.' speaks another API version: update the service'),
            default => $this->warned('cannot reach '.config('tidebox.ml.url').': '.($status['error'] ?? 'no answer')),
        };
    }

    private function checkEnvironment(bool $envCheck): array
    {
        $env = (string) app()->environment();

        if (! $envCheck) {
            return $this->skipped("APP_ENV={$env} (not checked: --no-env-check)");
        }

        return $env === 'production'
            ? $this->passed('production')
            : $this->failed("APP_ENV is \"{$env}\", not \"production\"");
    }

    private function checkAppUrl(): array
    {
        $url = (string) config('app.url');
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return $this->failed("APP_URL \"{$url}\" has no host name");
        }

        return $scheme === 'https'
            ? $this->passed($url)
            : $this->warned("APP_URL {$url} is not https: links and the secure cookie expect the https origin");
    }

    private function checkDatabase(): array
    {
        $connection = DB::connection();
        $connection->getPdo();
        $connection->select('select 1');

        return $this->passed($connection->getDriverName().' / '.$connection->getDatabaseName());
    }

    private function checkMigrations(): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return $this->failed('the migrations table does not exist (php artisan migrate --force)');
        }

        $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
        $ran = $migrator->getRepository()->getRan();
        $pending = array_values(array_diff(array_keys($files), $ran));

        if ($pending !== []) {
            $shown = implode(', ', array_slice($pending, 0, 3)).(count($pending) > 3 ? ', ...' : '');

            return $this->failed(count($pending).' pending migration(s): '.$shown);
        }

        return $this->passed(count($ran).' applied, none pending');
    }

    /** Absolute root of the blob disk, or null when the disk is not local. */
    private function blobRoot(): ?string
    {
        try {
            $store = app(BlobStore::class);
            if (! $store->isLocal()) {
                return null;
            }

            $root = rtrim($store->disk()->path(''), '/');

            return $root === '' ? '/' : $root;
        } catch (Throwable) {
            $root = config('filesystems.disks.'.config('tidebox.disk', 'cloudspace').'.root');

            return is_string($root) && $root !== '' ? rtrim($root, '/') : null;
        }
    }

    private function checkBlobRoot(?string $root): array
    {
        if ($root === null) {
            return $this->warned('the blob disk "'.config('tidebox.disk').'" is not a local directory; nothing checked');
        }

        if (! is_dir($root)) {
            return $this->failed("{$root} does not exist (is the volume mounted? TIDEBOX_ROOT)");
        }

        // A real write, so ownership, read-only mounts and ACLs all count.
        $probe = $root.'/.doctor-'.bin2hex(random_bytes(6));
        $written = @file_put_contents($probe, 'tidebox doctor');
        @unlink($probe);

        return $written === false
            ? $this->failed("{$root} is not writable by ".$this->currentUser())
            : $this->passed("{$root} (writable)");
    }

    private function checkSentinel(?string $root): array
    {
        if ($root === null) {
            return $this->skipped('blob disk is not local');
        }

        $path = $root.'/'.BlobStore::SENTINEL;

        if (! is_file($path)) {
            return $this->failed("{$path} is missing: create it on the mounted volume (deploy/install.sh does)");
        }

        return config('tidebox.require_store_sentinel')
            ? $this->passed('present and required')
            : $this->warned('present, but TIDEBOX_REQUIRE_STORE_SENTINEL is false: an unmounted volume would not stop writes');
    }

    private function checkFreeSpace(?string $root): array
    {
        if ($root === null || ! is_dir($root)) {
            return $this->skipped('no local blob root');
        }

        $free = @disk_free_space($root);
        if ($free === false) {
            return $this->failed("cannot read the free space of {$root}");
        }

        $minGb = max(0, (float) $this->option('min-free-gb'));
        $min = (int) ($minGb * 1024 ** 3);
        $text = $this->humanBytes((int) $free).' free';

        return $free < $min
            ? $this->failed("{$text}, below the {$minGb} GiB minimum")
            : $this->passed($text);
    }

    /**
     * A temp directory must exist, be writable and sit on the blob
     * volume: finished uploads are renamed into place, and large bodies
     * must never be spooled on the system disk.
     */
    private function checkSameDevice(string $label, ?string $dir, ?string $root): array
    {
        $dir = is_string($dir) ? rtrim(trim($dir), '/') : '';

        if ($dir === '') {
            return $this->failed("{$label} is not set (it would fall back to the system temp directory)");
        }

        if (! is_dir($dir)) {
            return $this->failed("{$dir} does not exist");
        }

        if (! is_writable($dir)) {
            return $this->failed("{$dir} is not writable by ".$this->currentUser());
        }

        if ($root === null) {
            return $this->warned("{$dir} (blob disk not local: device not compared)");
        }

        if (! is_dir($root)) {
            return $this->failed("{$dir}: the blob root {$root} does not exist to compare with");
        }

        $a = @stat($dir);
        $b = @stat($root);

        if ($a === false || $b === false) {
            return $this->failed("cannot stat {$dir} or {$root}");
        }

        return $a['dev'] === $b['dev']
            ? $this->passed("{$dir} (same device as the blobs)")
            : $this->failed("{$dir} is on another device than {$root}: uploads would be copied instead of renamed and spool on the wrong disk");
    }

    private function checkPostSize(?string $postMax): array
    {
        $chunk = (int) config('tidebox.upload_max_chunk', 32 * 1024 * 1024);
        $post = $this->iniBytes($postMax);

        if ($post === null) {
            return $this->failed('post_max_size is not set');
        }

        if ($post === 0) {
            return $this->passed('unlimited, upload_max_chunk '.$this->humanBytes($chunk));
        }

        // A chunk travels as the raw body of one request; leave room for
        // the headers the ValidatePostSize middleware also counts.
        return $post > $chunk
            ? $this->passed($this->humanBytes($post).' > upload_max_chunk '.$this->humanBytes($chunk))
            : $this->failed('post_max_size '.$this->humanBytes($post).' is not above upload_max_chunk '.$this->humanBytes($chunk).': chunked uploads would be refused');
    }

    private function checkProxies(): array
    {
        $proxies = config('trustedproxy.proxies');
        $list = is_array($proxies) ? $proxies : array_map('trim', explode(',', (string) $proxies));
        $list = array_values(array_filter($list, fn ($p) => is_string($p) && trim($p) !== ''));

        foreach ($list as $proxy) {
            if (in_array(trim($proxy), ['*', '**', '0.0.0.0/0', '::/0'], true)) {
                return $this->failed("TRUSTED_PROXIES contains \"{$proxy}\": any client could fake its address and scheme");
            }
        }

        if ($list === []) {
            return $this->warned('no trusted proxy: the https scheme forwarded by nginx would be ignored');
        }

        return $this->passed(implode(', ', $list));
    }

    private function checkExtensions(): array
    {
        $required = self::REQUIRED_EXTENSIONS;
        $driver = (string) config('database.connections.'.config('database.default').'.driver');
        if ($driver !== '') {
            $required[] = 'pdo_'.$driver;
        }

        $missing = array_values(array_filter($required, fn (string $ext) => ! extension_loaded($ext)));
        if ($missing !== []) {
            return $this->failed('missing: '.implode(', ', $missing));
        }

        $advised = array_values(array_filter(self::ADVISED_EXTENSIONS, fn (string $ext) => ! extension_loaded($ext)));

        return $advised !== []
            ? $this->warned('all required present (CLI); advised but missing: '.implode(', ', $advised))
            : $this->passed(count($required).' required present (CLI)');
    }

    private function checkBinary(string $binary, bool $required): array
    {
        $binary = trim($binary);
        $path = null;

        if ($binary !== '' && str_contains($binary, '/')) {
            $path = is_file($binary) && is_executable($binary) ? $binary : null;
        } elseif ($binary !== '') {
            $path = (new ExecutableFinder)->find($binary);
        }

        if ($path !== null) {
            return $this->passed($path);
        }

        $why = $binary === '' ? 'not configured' : "\"{$binary}\" not found";

        return $required
            ? $this->failed("{$why}: video thumbnails, media dates and previews need it")
            : $this->warned("{$why}: PDF thumbnails are skipped (apt install poppler-utils)");
    }

    private function checkUser(): array
    {
        if (! function_exists('posix_geteuid')) {
            return $this->warned('posix extension missing: cannot tell which user this is');
        }

        return posix_geteuid() === 0
            ? $this->failed('running as root: files it creates would not be readable or writable by the cloudspace user')
            : $this->passed($this->currentUser());
    }

    private function checkWritableAppDirs(): array
    {
        $bad = [];
        foreach ([storage_path(), storage_path('logs'), storage_path('framework'), storage_path('app'), base_path('bootstrap/cache')] as $dir) {
            if (! is_dir($dir) || ! is_writable($dir)) {
                $bad[] = $dir;
            }
        }

        return $bad === []
            ? $this->passed('storage and bootstrap/cache')
            : $this->failed('not writable by '.$this->currentUser().': '.implode(', ', $bad));
    }

    private function checkCaches(bool $envCheck): array
    {
        $missing = [];
        if (! app()->configurationIsCached()) {
            $missing[] = 'config';
        }
        if (! app()->routesAreCached()) {
            $missing[] = 'routes';
        }
        if (! app()->eventsAreCached()) {
            $missing[] = 'events';
        }

        if ($missing === []) {
            return $this->passed('config, routes and events cached');
        }

        $text = 'not cached: '.implode(', ', $missing).' (php artisan optimize)';

        return $envCheck ? $this->failed($text) : $this->skipped($text.' (not checked: --no-env-check)');
    }

    private function checkHeartbeat(bool $firstRun): array
    {
        $last = ScheduleAlerts::lastBeat();

        if ($last === null) {
            return $firstRun
                ? $this->warned('no heartbeat yet (first run; cloudspace-scheduler writes one every 5 minutes)')
                : $this->failed('no heartbeat: the scheduler (cloudspace-scheduler.service, php artisan schedule:work) has never run');
        }

        $minutes = (int) floor(abs(now()->getTimestamp() - $last->getTimestamp()) / 60);
        $text = "last beat {$minutes} min ago ({$last->toIso8601String()})";

        return $minutes >= ScheduleAlerts::HEARTBEAT_STALE_MINUTES
            ? $this->failed($text.': the scheduler is not running')
            : $this->passed($text);
    }

    private function checkBackup(bool $firstRun): array
    {
        $service = app(BackupService::class);

        if (! method_exists($service, 'alert')) {
            return $this->warned('this version has no backup status to check');
        }

        $alert = $service->alert();

        if ($alert === null) {
            return $this->passed('no alert');
        }

        $text = "backup alert \"{$alert}\": see Settings > Backups";

        return $firstRun ? $this->warned($text.' (first run)') : $this->failed($text);
    }

    // ------------------------------------------------------------------
    // php-fpm pool
    // ------------------------------------------------------------------

    /**
     * @return array{source: string, post_max_size: ?string, upload_tmp_dir: ?string, sys_temp_dir: ?string}
     */
    private function fpmSettings(): array
    {
        $candidates = array_filter([
            $this->option('fpm-pool'),
            self::INSTALLED_POOL,
            base_path('deploy/php-fpm/cloudspace.conf'),
        ]);

        foreach ($candidates as $file) {
            if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
                continue;
            }

            $values = $this->parsePool((string) file_get_contents($file));

            return [
                'source' => $file,
                'post_max_size' => $values['post_max_size'] ?? (ini_get('post_max_size') ?: null),
                'upload_tmp_dir' => $values['upload_tmp_dir'] ?? (ini_get('upload_tmp_dir') ?: null),
                'sys_temp_dir' => $values['sys_temp_dir'] ?? (ini_get('sys_temp_dir') ?: null),
            ];
        }

        return [
            'source' => 'cli',
            'post_max_size' => ini_get('post_max_size') ?: null,
            'upload_tmp_dir' => ini_get('upload_tmp_dir') ?: null,
            'sys_temp_dir' => ini_get('sys_temp_dir') ?: null,
        ];
    }

    /**
     * php_value / php_admin_value entries of a pool file.
     *
     * @return array<string, string>
     */
    private function parsePool(string $contents): array
    {
        $values = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '#') {
                continue;
            }

            if (preg_match('/^php(?:_admin)?_(?:value|flag)\[([^\]]+)\]\s*=\s*(.*)$/', $line, $m)) {
                $value = trim(preg_replace('/\s;.*$/', '', $m[2]) ?? $m[2]);
                $values[trim($m[1])] = trim($value, "\"'");
            }
        }

        return $values;
    }

    // ------------------------------------------------------------------
    // Plumbing
    // ------------------------------------------------------------------

    /**
     * @param  callable(): array{status: string, detail: string}  $check
     */
    private function probe(string $name, callable $check): void
    {
        try {
            $result = $check();
        } catch (Throwable $e) {
            $result = $this->failed(class_basename($e).': '.$e->getMessage());
        }

        $this->results[] = ['check' => $name] + $result;
    }

    private function report(): int
    {
        $failed = array_values(array_filter($this->results, fn ($r) => $r['status'] === 'fail'));
        $warned = array_values(array_filter($this->results, fn ($r) => $r['status'] === 'warn'));

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $failed === [],
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $failed === [] ? self::SUCCESS : self::FAILURE;
        }

        $labels = ['ok' => '<fg=green>ok</>', 'warn' => '<fg=yellow>warn</>', 'fail' => '<fg=red>FAIL</>', 'skip' => '<fg=gray>skip</>'];

        $this->table(['Check', 'Status', 'Detail'], array_map(fn ($r) => [
            $r['check'],
            $labels[$r['status']] ?? $r['status'],
            $r['detail'],
        ], $this->results));

        if ($failed !== []) {
            $this->error(count($failed).' check(s) failed: '.implode(', ', array_column($failed, 'check')));

            return self::FAILURE;
        }

        $this->info('All checks passed'.($warned !== [] ? ' ('.count($warned).' warning(s))' : '').'.');

        return self::SUCCESS;
    }

    private function passed(string $detail): array
    {
        return ['status' => 'ok', 'detail' => $detail];
    }

    private function warned(string $detail): array
    {
        return ['status' => 'warn', 'detail' => $detail];
    }

    private function failed(string $detail): array
    {
        return ['status' => 'fail', 'detail' => $detail];
    }

    private function skipped(string $detail): array
    {
        return ['status' => 'skip', 'detail' => $detail];
    }

    private function currentUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());

            if (is_array($info) && isset($info['name'])) {
                return $info['name'];
            }
        }

        return get_current_user() ?: 'this user';
    }

    /** Bytes of a php.ini size ("64M", "2G", "0"), or null when unset. */
    private function iniBytes(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        if (! preg_match('/^(\d+)\s*([KMG]?)$/i', $value, $m)) {
            return null;
        }

        $number = (int) $m[1];

        return match (strtoupper($m[2])) {
            'K' => $number * 1024,
            'M' => $number * 1024 ** 2,
            'G' => $number * 1024 ** 3,
            default => $number,
        };
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $size = (float) $bytes;
        $i = 0;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) $bytes : number_format($size, $size < 10 ? 1 : 0)).' '.$units[$i];
    }
}
