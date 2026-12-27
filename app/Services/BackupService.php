<?php

namespace App\Services;

use App\Exceptions\BackupFailed;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Backups of the database, and the state of everything else the backup of
 * this installation depends on.
 *
 * What a full restore needs is two things: the blob store (write-once files
 * with random names, copied off the machine by the host's restic job) and
 * the database, which restic cannot reconstruct. run() writes the database
 * part into "<backup.path>/db/cloudspace-db-<Ymd>-<His>[-label].dump" (see
 * DatabaseDumper), with a manifest of what the database held at that
 * moment, and is the only thing that deletes old dumps (the host script
 * never prunes). Every run, good or failed, is recorded in
 * "<backup.path>/last-run.json".
 *
 * status() puts three things side by side for the Backups page:
 *  - the last dump (last-run.json, or the newest dump file);
 *  - the external marker (tidebox.backup.external_marker), a file the
 *    host's restic script touches after every successful run, so an
 *    off-machine backup that has been failing for weeks shows up here;
 *  - the last integrity check, from the last-check.json tidebox:fsck
 *    writes into the same directory.
 *
 * alert() condenses them: 'failed' after a failed dump or when the last
 * check found missing or damaged blobs, 'stale' when the last good dump or
 * the external marker is older than tidebox.backup.stale_after_hours
 * (or there is none yet), null when all is well.
 *
 * Dumps contain the whole database, every account included, so only the
 * owner of the installation (the first account) manages them.
 */
class BackupService
{
    /** File names of dumps: the time of the run (UTC) and an optional label. */
    public const NAME_PATTERN = '/^cloudspace-db-(\d{8})-(\d{6})(?:-([a-z0-9][a-z0-9-]{0,39}))?\.dump$/';

    /** The same names, as a route parameter constraint (no groups, no anchors). */
    public const ROUTE_PATTERN = 'cloudspace-db-[0-9]{8}-[0-9]{6}(?:-[a-z0-9][a-z0-9-]{0,39})?\.dump';

    public const LAST_RUN = 'last-run.json';

    public const MANIFEST = 'manifest.json';

    public const LAST_CHECK = 'last-check.json';

    /** The scheduled integrity check runs weekly; a day of grace on top. */
    public const CHECK_OVERDUE_HOURS = 8 * 24;

    /** Cache keys of the shared prop (see HandleInertiaRequests). */
    public const ALERT_CACHE_KEY = 'cloudspace:backup-alert';

    public const ALERT_CACHE_SECONDS = 300;

    private const LOCK = 'cloudspace:backup'; // internal lock name, kept from before the rename

    /** Longest a run may hold the lock (pg_dump times out after 600 s). */
    private const LOCK_SECONDS = 1800;

    /** Leftovers of a run that was killed are removed after a day. */
    private const PARTIAL_MAX_AGE = 86400;

    public function __construct(private DatabaseDumper $dumper) {}

    // ── Running ─────────────────────────────────────────────────────────────

    /**
     * Dump the database now.
     *
     * @return array{name: string, bytes: int, manifest: array<string, mixed>, pruned: list<string>}
     *
     * @throws BackupFailed
     */
    public function run(?string $label = null): array
    {
        $label = self::normaliseLabel($label);
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw BackupFailed::busy();
        }

        $started = CarbonImmutable::now('UTC');

        try {
            $this->ensureDirectory($this->dbDirectory());
            $this->removeLeftovers();

            $name = $this->freshName($label);
            $file = $this->dbDirectory().'/'.$name;

            $dump = $this->dumper->dump($file);

            try {
                $manifest = $this->manifest($name, $file, $dump, $label, $started);
                $this->writeJson($this->dbDirectory().'/'.self::sidecarName($name), $manifest);
                $this->writeJson($this->directory().'/'.self::MANIFEST, $manifest);
            } catch (Throwable $e) {
                // A dump without its manifest is still a good dump: keep it,
                // say so in the log, and go on.
                report($e);
                $manifest = ['error' => $e->getMessage()];
            }

            $pruned = $this->prune($name);

            $finished = CarbonImmutable::now('UTC');

            $this->writeLastRun([
                'status' => 'ok',
                'started_at' => $started->toIso8601String(),
                'finished_at' => $finished->toIso8601String(),
                'duration_seconds' => (int) round($finished->diffInSeconds($started, true)),
                'label' => $label,
                'name' => $name,
                'bytes' => $dump['bytes'],
                'error' => null,
                'reason' => null,
                'last_ok_at' => $finished->toIso8601String(),
                'last_ok_name' => $name,
            ]);

            return ['name' => $name, 'bytes' => $dump['bytes'], 'manifest' => $manifest, 'pruned' => $pruned];
        } catch (Throwable $e) {
            $failure = $e instanceof BackupFailed ? $e : BackupFailed::dumpFailed($e->getMessage(), $e);
            $previous = $this->lastRun();
            $finished = CarbonImmutable::now('UTC');

            try {
                $this->writeLastRun([
                    'status' => 'failed',
                    'started_at' => $started->toIso8601String(),
                    'finished_at' => $finished->toIso8601String(),
                    'duration_seconds' => (int) round($finished->diffInSeconds($started, true)),
                    'label' => $label,
                    'name' => null,
                    'bytes' => null,
                    'error' => mb_strimwidth($failure->getMessage(), 0, 2000, '…'),
                    'reason' => $failure->reason,
                    // The last good dump stays known across failures.
                    'last_ok_at' => $previous['last_ok_at'] ?? $this->newestDumpTime()?->toIso8601String(),
                    'last_ok_name' => $previous['last_ok_name'] ?? ($this->list()[0]['name'] ?? null),
                ]);
            } catch (Throwable $writeError) {
                Log::error('tidebox:backup could not record its failure', ['error' => $writeError->getMessage()]);
            }

            throw $failure;
        } finally {
            $lock->release();
            self::forgetAlert();
        }
    }

    // ── Dumps on disk ───────────────────────────────────────────────────────

    /**
     * Every dump, newest first.
     *
     * @return list<array{name: string, bytes: int, created_at: string, label: ?string, counts: array<string, int>|null, sha256: ?string}>
     */
    public function list(): array
    {
        $dir = $this->dbDirectory();

        if (! is_dir($dir)) {
            return [];
        }

        $dumps = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if (! preg_match(self::NAME_PATTERN, $entry, $m)) {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (! is_file($path) || is_link($path)) {
                continue;
            }

            $sidecar = $this->readJson($dir.'/'.self::sidecarName($entry));

            $dumps[] = [
                'name' => $entry,
                'bytes' => (int) @filesize($path),
                'created_at' => self::timeFromName($m[1], $m[2])?->toIso8601String()
                    ?? CarbonImmutable::createFromTimestamp((int) @filemtime($path), 'UTC')->toIso8601String(),
                'label' => ($m[3] ?? '') !== '' ? $m[3] : null,
                'counts' => is_array($sidecar['counts'] ?? null) ? array_map('intval', $sidecar['counts']) : null,
                'sha256' => is_string($sidecar['dump']['sha256'] ?? null) ? $sidecar['dump']['sha256'] : null,
                'sort' => $m[1].$m[2].'-'.str_pad((string) (int) @filemtime($path), 12, '0', STR_PAD_LEFT),
            ];
        }

        usort($dumps, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']) ?: strcmp($b['name'], $a['name']));

        return array_map(static function (array $dump): array {
            unset($dump['sort']);

            return $dump;
        }, $dumps);
    }

    /**
     * Absolute path of a dump, or null when the name is not one of ours or
     * the file is not there. Only bare names of the strict pattern are
     * accepted: nothing that could point outside the dump directory.
     */
    public function path(string $name): ?string
    {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            return null;
        }

        $dir = realpath($this->dbDirectory());

        if ($dir === false) {
            return null;
        }

        $path = $dir.'/'.$name;

        if (! is_file($path) || is_link($path)) {
            return null;
        }

        $real = realpath($path);

        return $real !== false && dirname($real) === $dir ? $real : null;
    }

    /** Delete one dump and its manifest. False when there is no such dump. */
    public function delete(string $name): bool
    {
        $path = $this->path($name);

        if ($path === null) {
            return false;
        }

        if (! @unlink($path)) {
            throw BackupFailed::writeFailed("{$name} could not be deleted.");
        }

        $sidecar = dirname($path).'/'.self::sidecarName($name);

        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        self::forgetAlert();

        return true;
    }

    /** "<backup.path>", without a trailing slash. */
    public function directory(): string
    {
        return rtrim((string) config('tidebox.backup.path'), '/');
    }

    public function dbDirectory(): string
    {
        return $this->directory().'/db';
    }

    // ── Status ──────────────────────────────────────────────────────────────

    /**
     * @return array{
     *     dump: array{state: string, last_run: array<string, mixed>|null, last_ok_at: ?string, last_ok_name: ?string, count: int, bytes: int},
     *     external: array{state: string, path: ?string, at: ?string},
     *     check: array{state: string, at: ?string, ok: ?bool, error: ?string, integrity: int, counts: array<string, int>, mode: array<string, bool>},
     *     stale_after_hours: int,
     *     alert: ?string,
     * }
     */
    public function status(): array
    {
        $staleHours = $this->staleAfterHours();
        $staleBefore = CarbonImmutable::now('UTC')->subHours($staleHours);

        // The last dump.
        $lastRun = $this->lastRun();
        $dumps = $this->list();

        $lastOkAt = self::parseTime($lastRun['last_ok_at'] ?? null)
            ?? self::parseTime($dumps[0]['created_at'] ?? null);

        $dumpState = match (true) {
            ($lastRun['status'] ?? null) === 'failed' => 'failed',
            $lastOkAt === null => 'never',
            $lastOkAt->lessThan($staleBefore) => 'stale',
            default => 'ok',
        };

        // The off-machine backup, through the marker the host script touches.
        $marker = trim((string) config('tidebox.backup.external_marker'));
        $markerAt = null;

        if ($marker === '') {
            $externalState = 'unconfigured';
        } else {
            clearstatcache(true, $marker);
            $mtime = @filemtime($marker);
            $markerAt = $mtime === false ? null : CarbonImmutable::createFromTimestamp($mtime, 'UTC');

            $externalState = match (true) {
                $markerAt === null => 'missing',
                $markerAt->lessThan($staleBefore) => 'stale',
                default => 'ok',
            };
        }

        // The last integrity check.
        $check = $this->readJson($this->directory().'/'.self::LAST_CHECK);
        $checkAt = self::parseTime($check['finished_at'] ?? null);
        $counts = is_array($check['counts'] ?? null) ? array_map('intval', $check['counts']) : [];
        $integrity = ($counts['missing'] ?? 0) + ($counts['size_mismatch'] ?? 0) + ($counts['corrupt'] ?? 0)
            + ($counts['unreadable'] ?? 0) + ($counts['invalid_path'] ?? 0);
        $checkError = is_string($check['error'] ?? null) && $check['error'] !== '' ? $check['error'] : null;

        $checkState = match (true) {
            $check === null || $checkAt === null => 'never',
            $integrity > 0 => 'problems',
            $checkError !== null => 'error',
            $checkAt->lessThan(CarbonImmutable::now('UTC')->subHours(self::CHECK_OVERDUE_HOURS)) => 'overdue',
            default => 'ok',
        };

        $mode = is_array($check['mode'] ?? null) ? $check['mode'] : [];

        $status = [
            'dump' => [
                'state' => $dumpState,
                'last_run' => $lastRun,
                'last_ok_at' => $lastOkAt?->toIso8601String(),
                'last_ok_name' => is_string($lastRun['last_ok_name'] ?? null) ? $lastRun['last_ok_name'] : ($dumps[0]['name'] ?? null),
                'count' => count($dumps),
                'bytes' => array_sum(array_column($dumps, 'bytes')),
            ],
            'external' => [
                'state' => $externalState,
                'path' => $marker !== '' ? $marker : null,
                'at' => $markerAt?->toIso8601String(),
            ],
            'check' => [
                'state' => $checkState,
                'at' => $checkAt?->toIso8601String(),
                'ok' => is_bool($check['ok'] ?? null) ? $check['ok'] : null,
                'error' => $checkError !== null ? mb_strimwidth($checkError, 0, 500, '…') : null,
                'integrity' => $integrity,
                'counts' => array_intersect_key($counts, array_flip([
                    'files', 'versions', 'bytes', 'missing', 'size_mismatch', 'corrupt', 'unreadable', 'invalid_path', 'orphans', 'orphan_bytes',
                ])),
                'mode' => [
                    'checksums' => (bool) ($mode['checksums'] ?? false),
                    'orphans' => (bool) ($mode['orphans'] ?? false),
                ],
            ],
            'stale_after_hours' => $staleHours,
            'destinations' => $this->destinationStates($staleBefore),
        ];

        $status['alert'] = self::alertFrom($status);

        return $status;
    }

    /** null | 'failed' | 'stale' (see the class comment). */
    public function alert(): ?string
    {
        return $this->status()['alert'];
    }

    /**
     * The alert for the shared prop, cached for a few minutes: it is shown
     * on every page, and reading it touches several files.
     */
    public function cachedAlert(): ?string
    {
        try {
            $value = Cache::remember(self::ALERT_CACHE_KEY, self::ALERT_CACHE_SECONDS, fn (): string => $this->alert() ?? 'none');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return in_array($value, ['failed', 'stale'], true) ? $value : null;
    }

    public static function forgetAlert(): void
    {
        try {
            Cache::forget(self::ALERT_CACHE_KEY);
        } catch (Throwable) {
            // The cached value expires on its own.
        }
    }

    /**
     * Whether the user may see and manage the backups: an admin of the
     * installation (Gate "admin"). A dump holds every account, so a member
     * never gets to it.
     */
    public static function canManage(?User $user): bool
    {
        return $user !== null && $user->isAdmin();
    }

    /**
     * Absolute paths the host's off-machine backup has to cover.
     *
     * @return array{backups: string, blobs: ?string, thumbs: ?string, blob_disk: string}
     */
    public function paths(): array
    {
        $diskName = (string) config('tidebox.disk', 'cloudspace');
        $thumbDisk = config('tidebox.thumb_disk');

        $root = static function (?string $disk): ?string {
            if ($disk === null || $disk === '' || config("filesystems.disks.{$disk}.driver") !== 'local') {
                return null;
            }

            $path = (string) config("filesystems.disks.{$disk}.root");

            return $path === '' ? null : (realpath($path) ?: rtrim($path, '/'));
        };

        $blobs = $root($diskName);
        $thumbs = is_string($thumbDisk) && $thumbDisk !== '' && $thumbDisk !== $diskName ? $root($thumbDisk) : null;

        return [
            'backups' => realpath($this->directory()) ?: $this->directory(),
            'blobs' => $blobs,
            'thumbs' => $thumbs !== $blobs ? $thumbs : null,
            'blob_disk' => $diskName,
        ];
    }

    /** The database driver, and whether it can be dumped. */
    public function supportsDriver(): bool
    {
        try {
            $connection = DB::connection();
        } catch (Throwable) {
            return false;
        }

        return match ($connection->getDriverName()) {
            'pgsql' => true,
            'sqlite' => ! in_array((string) $connection->getConfig('database'), ['', ':memory:'], true),
            default => false,
        };
    }

    public function staleAfterHours(): int
    {
        return max(1, (int) config('tidebox.backup.stale_after_hours', 36));
    }

    /** @return array<string, mixed>|null */
    public function lastRun(): ?array
    {
        return $this->readJson($this->directory().'/'.self::LAST_RUN);
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The destinations of the backups Tidebox makes itself (App\Services\Backup),
     * each with the state of its last backup and its last check:
     * ok, warning (made without some files), failed, stale (the last good one
     * is older than stale_after_hours, or none came in that time since it was
     * added), never (added recently, the first backup is still to come); off
     * when it is switched off.
     *
     * @return list<array{id: int, kind: string, name: string, location: string, enabled: bool, state: string, created_at: ?string, has_backups: bool, space: array<string, mixed>|null, last_ok_at: ?string, last_run: array<string, mixed>|null, check: array{state: string, at: ?string, error: ?string}}>
     */
    private function destinationStates(CarbonImmutable $staleBefore): array
    {
        try {
            if (! Schema::hasTable('backup_destinations')) {
                return [];
            }

            $destinations = BackupDestination::query()->orderBy('id')->get();
        } catch (Throwable) {
            return [];
        }

        $states = [];

        foreach ($destinations as $destination) {
            $last = $destination->runs()->where('kind', BackupRun::BACKUP)->where('status', '!=', BackupRun::RUNNING)->latest('started_at')->first();
            $lastOk = $destination->runs()->where('kind', BackupRun::BACKUP)->whereIn('status', [BackupRun::OK, BackupRun::WARNING])->latest('started_at')->first();
            $check = $destination->runs()->where('kind', BackupRun::CHECK)->where('status', '!=', BackupRun::RUNNING)->latest('started_at')->first();
            $lastOkAt = $lastOk?->finished_at ?? $lastOk?->started_at;

            $state = match (true) {
                ! $destination->enabled => 'off',
                $last?->status === BackupRun::FAILED => 'failed',
                // Added recently: the first backup is still to come.
                $lastOkAt === null => $destination->created_at !== null && $destination->created_at->lessThan($staleBefore) ? 'stale' : 'never',
                $lastOkAt->lessThan($staleBefore) => 'stale',
                $last?->status === BackupRun::WARNING => 'warning',
                default => 'ok',
            };

            $states[] = [
                'id' => $destination->id,
                'kind' => $destination->kind,
                'name' => $destination->name,
                'location' => $destination->location(),
                'enabled' => $destination->enabled,
                'state' => $state,
                'created_at' => $destination->created_at?->toIso8601String(),
                'has_backups' => $destination->repository_id !== null,
                'space' => $destination->kind === BackupDestination::DISK ? BackupRunner::diskSpace($destination->id) : null,
                'last_ok_at' => $lastOkAt?->toIso8601String(),
                'last_run' => $last === null ? null : [
                    'status' => $last->status,
                    'started_at' => $last->started_at->toIso8601String(),
                    'finished_at' => $last->finished_at?->toIso8601String(),
                    'snapshot_id' => $last->snapshot_id,
                    'files_new' => $last->files_new,
                    'files_changed' => $last->files_changed,
                    'bytes_added' => $last->bytes_added,
                    'bytes_total' => $last->bytes_total,
                    'files_total' => $last->files_total,
                    'error_code' => $last->error_code,
                    'error' => $last->error,
                ],
                // damaged: the check found damage; failed: it could not run
                // (the disk was not there, the server did not answer).
                'check' => [
                    'state' => match (true) {
                        $check === null => 'never',
                        $check->status === BackupRun::FAILED => $check->error_code === 'check_failed' ? 'damaged' : 'failed',
                        default => $check->status,
                    },
                    'at' => $check?->started_at->toIso8601String(),
                    'error' => $check?->error,
                ],
            ];
        }

        return $states;
    }

    /** @param array<string, mixed> $status */
    private static function alertFrom(array $status): ?string
    {
        if ($status['dump']['state'] === 'failed' || $status['check']['state'] === 'problems') {
            return 'failed';
        }

        foreach ($status['destinations'] ?? [] as $destination) {
            if ($destination['state'] === 'failed' || $destination['check']['state'] === 'damaged') {
                return 'failed';
            }
        }

        foreach ($status['destinations'] ?? [] as $destination) {
            if ($destination['state'] === 'stale') {
                return 'stale';
            }
        }

        if (in_array($status['dump']['state'], ['stale', 'never'], true)
            || in_array($status['external']['state'], ['stale', 'missing'], true)) {
            return 'stale';
        }

        return null;
    }

    /** A label becomes lower-case letters, digits and dashes, at most 40 long. */
    public static function normaliseLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $label = strtolower(trim($label));
        $label = (string) preg_replace('/[^a-z0-9]+/', '-', $label);
        $label = trim(substr(trim($label, '-'), 0, 40), '-');

        return $label === '' ? null : $label;
    }

    private function freshName(?string $label): string
    {
        // Two runs in the same second would share a name: wait for the next.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $name = 'cloudspace-db-'.CarbonImmutable::now('UTC')->format('Ymd-His').($label !== null ? '-'.$label : '').'.dump';

            if (! file_exists($this->dbDirectory().'/'.$name) && ! file_exists($this->dbDirectory().'/'.$name.'.partial')) {
                return $name;
            }

            usleep(1_100_000);
        }

        throw BackupFailed::writeFailed('No free name for the dump.');
    }

    private static function sidecarName(string $dumpName): string
    {
        return substr($dumpName, 0, -strlen('.dump')).'.manifest.json';
    }

    /**
     * Keep the newest tidebox.backup.keep dumps (0 keeps all). The dump
     * just written is never removed.
     *
     * @return list<string> names removed
     */
    private function prune(string $current): array
    {
        $keep = (int) config('tidebox.backup.keep', 30);

        if ($keep <= 0) {
            return [];
        }

        $removed = [];

        foreach (array_slice($this->list(), $keep) as $dump) {
            if ($dump['name'] === $current) {
                continue;
            }

            try {
                if ($this->delete($dump['name'])) {
                    $removed[] = $dump['name'];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $removed;
    }

    /** Partial files of a run that was killed (never of the one running: we hold the lock). */
    private function removeLeftovers(): void
    {
        $dir = $this->dbDirectory();

        foreach (scandir($dir) ?: [] as $entry) {
            if (! str_ends_with($entry, '.dump.partial') || ! str_starts_with($entry, 'cloudspace-db-')) {
                continue;
            }

            $path = $dir.'/'.$entry;
            $mtime = @filemtime($path);

            if (is_file($path) && $mtime !== false && $mtime < time() - self::PARTIAL_MAX_AGE) {
                @unlink($path);
            }
        }
    }

    /**
     * @param  array{driver: string, format: string, bytes: int}  $dump
     * @return array<string, mixed>
     */
    private function manifest(string $name, string $file, array $dump, ?string $label, CarbonImmutable $started): array
    {
        $connection = DB::connection();
        $migrations = config('database.migrations');
        $migrationsTable = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : ($migrations ?: 'migrations');

        $lastMigration = null;
        $migrationCount = 0;

        if (Schema::hasTable($migrationsTable)) {
            $row = DB::table($migrationsTable)->orderByDesc('id')->first(['migration', 'batch']);
            $lastMigration = $row ? ['migration' => (string) $row->migration, 'batch' => (int) $row->batch] : null;
            $migrationCount = DB::table($migrationsTable)->count();
        }

        $paths = $this->paths();

        return [
            'version' => 1,
            'created_at' => $started->toIso8601String(),
            'app' => [
                'name' => (string) config('app.name'),
                'env' => (string) config('app.env'),
                'url' => (string) config('app.url'),
            ],
            'dump' => [
                'name' => $name,
                'label' => $label,
                'bytes' => $dump['bytes'],
                'format' => $dump['format'],
                'sha256' => hash_file('sha256', $file) ?: null,
                'excluded_table_data' => $dump['driver'] === 'pgsql' ? DatabaseDumper::transientTables() : [],
            ],
            'database' => [
                'driver' => $dump['driver'],
                'name' => $dump['driver'] === 'sqlite' ? basename((string) $connection->getConfig('database')) : (string) $connection->getConfig('database'),
                'last_migration' => $lastMigration,
                'migrations' => $migrationCount,
            ],
            'counts' => $this->counts(),
            'blobs' => [
                'disk' => $paths['blob_disk'],
                'driver' => (string) config('filesystems.disks.'.$paths['blob_disk'].'.driver'),
                'root' => $paths['blobs'],
                'thumb_root' => $paths['thumbs'],
                ...$this->blobTotals(),
            ],
            'note' => 'Counts are read right after the dump; writes in between can make them differ by a few rows.',
        ];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];

        foreach (['users', 'files', 'file_versions', 'shares', 'upload_sessions', 'app_passwords', 'devices', 'passkeys', 'dav_locks'] as $table) {
            if (Schema::hasTable($table)) {
                $counts[$table] = DB::table($table)->count();
            }
        }

        if (isset($counts['files'])) {
            $counts['files_content'] = DB::table('files')->where('type', 'file')->count();
            $counts['folders'] = DB::table('files')->where('type', 'folder')->count();
            $counts['trashed'] = DB::table('files')->where('is_trashed', true)->count();
        }

        return $counts;
    }

    /**
     * Distinct blobs the database refers to and their bytes (a copy can share
     * a blob with its source, so this is less than the sum of file sizes).
     *
     * @return array{count: int, bytes: int}
     */
    private function blobTotals(): array
    {
        if (! Schema::hasTable('files')) {
            return ['count' => 0, 'bytes' => 0];
        }

        $union = DB::table('files')->whereNotNull('disk_path')->select(['disk_path', 'size']);

        if (Schema::hasTable('file_versions')) {
            $union->unionAll(DB::table('file_versions')->whereNotNull('disk_path')->select(['disk_path', 'size']));
        }

        $perBlob = DB::query()->fromSub($union, 'refs')
            ->groupBy('disk_path')
            ->selectRaw('disk_path, max(size) as blob_size');

        $row = DB::query()->fromSub($perBlob, 'blobs')
            ->selectRaw('count(*) as blob_count, coalesce(sum(blob_size), 0) as blob_bytes')
            ->first();

        return ['count' => (int) ($row->blob_count ?? 0), 'bytes' => (int) ($row->blob_bytes ?? 0)];
    }

    private function newestDumpTime(): ?CarbonImmutable
    {
        return self::parseTime($this->list()[0]['created_at'] ?? null);
    }

    /** @param array<string, mixed> $data */
    private function writeLastRun(array $data): void
    {
        $this->ensureDirectory($this->directory());
        $this->writeJson($this->directory().'/'.self::LAST_RUN, ['version' => 1, ...$data]);
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw BackupFailed::writeFailed("The backup directory {$dir} cannot be created.");
        }

        if (! is_writable($dir)) {
            throw BackupFailed::writeFailed("The backup directory {$dir} cannot be written.");
        }
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false) {
            throw BackupFailed::writeFailed('The data for '.basename($file).' cannot be encoded.');
        }

        $tmp = dirname($file).'/.'.basename($file).'.'.bin2hex(random_bytes(4));

        if (@file_put_contents($tmp, $json."\n") === false) {
            throw BackupFailed::writeFailed("{$tmp} cannot be written.");
        }

        @chmod($tmp, 0640);

        if (! @rename($tmp, $file)) {
            @unlink($tmp);

            throw BackupFailed::writeFailed("{$file} cannot be written.");
        }
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $file): ?array
    {
        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $raw = @file_get_contents($file, false, null, 0, 4 * 1024 * 1024);

        if ($raw === false || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private static function timeFromName(string $date, string $time): ?CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Ymd His', $date.' '.$time, 'UTC');
        } catch (Throwable) {
            return null;
        }

        // A name like 20261399 would overflow into another date: not ours.
        return $parsed instanceof CarbonImmutable && $parsed->format('YmdHis') === $date.$time ? $parsed : null;
    }

    private static function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
