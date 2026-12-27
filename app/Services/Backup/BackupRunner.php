<?php

namespace App\Services\Backup;

use App\Exceptions\BackupFailed;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Services\BackupService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Backups made by Tidebox itself (docs/plan/backups.md).
 *
 * A backup, while holding the lock of Workspace:
 *  1. dumps the database (BackupService::run, which also keeps the last
 *     tidebox.backup.keep dumps on this machine);
 *  2. stages what a restore needs besides the files: the dump, its
 *     manifest, server.json (APP_KEY, version, address, server settings)
 *     and the list of every account's files (CatalogWriter: recovering
 *     single files without loading the dump), in work/stage;
 *  3. for every enabled destination, one after the other: checks it holds
 *     its own repository (made the first time), removes stale locks, makes
 *     a snapshot of the blob store and the stage folder, applies the
 *     retention (and prunes on Sundays or when asked), notes which backups
 *     are there now (SnapshotList);
 *  4. records one backup_runs row per destination with what restic said.
 *
 * The dump comes first and the snapshot after it. Blobs are write-once with
 * random names, so every blob the dump refers to is in the snapshot; a blob
 * written in between is an orphan after a restore (harmless, tidebox:fsck
 * lists it). Thumbnails and previews are left out: they are made again.
 *
 * One destination failing does not stop the others.
 */
final class BackupRunner
{
    /** Cache key of the progress of the run in progress (Settings > Backups). */
    public const PROGRESS_KEY = 'cloudspace:backup-progress';

    /** Cache key prefix of the free space of the backup disk, measured at each backup. */
    public const DISK_SPACE_KEY = 'cloudspace:backup-disk-space:';

    /** What every progress report of the run in progress carries. */
    private array $progressBase = [];

    public function __construct(
        private BackupService $dumps,
        private Destinations $destinations,
        private Restic $restic,
    ) {}

    /**
     * Back up now.
     *
     * @param  string  $trigger  nightly | manual
     * @param  (callable(string): void)|null  $say  progress lines for a terminal
     * @return list<BackupRun> one per destination (empty when there is none)
     */
    public function backup(string $trigger = 'nightly', ?int $destinationId = null, ?bool $prune = null, ?callable $say = null): array
    {
        $say ??= static function (string $line): void {};

        return Workspace::exclusively(function () use ($trigger, $destinationId, $prune, $say): array {
            $this->closeStaleRuns();
            $targets = $this->targets($destinationId);
            $started = CarbonImmutable::now();
            $this->progressBase = ['kind' => BackupRun::BACKUP, 'trigger' => $trigger, 'started_at' => $started->toIso8601String(), 'count' => $targets->count()];

            try {
                $this->reportProgress(['phase' => 'dump']);
                $say('Dumping the database…');

                try {
                    $dump = $this->dumps->run($trigger === 'manual' ? 'manual' : null);
                } catch (BackupFailed $e) {
                    $this->failAll($targets, $trigger, $started, ResticException::DUMP_FAILED, $e->getMessage());

                    throw new ResticException(ResticException::DUMP_FAILED, 'The database could not be dumped: '.$e->getMessage());
                }

                if ($targets->isEmpty()) {
                    return [];
                }

                try {
                    $paths = $this->stage($dump);
                    $password = $this->password();
                } catch (Throwable $e) {
                    $reason = $e instanceof ResticException ? $e->reason : ResticException::FAILED;
                    $this->failAll($targets, $trigger, $started, $reason, $e->getMessage());

                    throw $e;
                }

                $prune ??= CarbonImmutable::now()->isSunday();
                $runs = [];

                foreach ($targets->values() as $index => $destination) {
                    $this->progressBase['index'] = $index + 1;
                    $runs[] = $this->backupOne($destination, $password, $paths, $trigger, $prune, $say);
                }

                return $runs;
            } finally {
                Workspace::clean();
                $this->progressBase = [];
                Cache::forget(self::PROGRESS_KEY);
                $this->forgetOldRuns();
                BackupService::forgetAlert();
                rescue(static fn () => FileRecovery::prune());
            }
        });
    }

    /**
     * Read the backups back (restic check, a share of the data).
     *
     * @return list<BackupRun>
     */
    public function check(?int $destinationId = null, ?string $subset = null, ?callable $say = null, string $trigger = 'nightly'): array
    {
        $say ??= static function (string $line): void {};
        $subset ??= (string) config('tidebox.backup.check_subset', '5%');

        return Workspace::exclusively(function () use ($destinationId, $subset, $say, $trigger): array {
            $this->closeStaleRuns();
            $password = $this->password();
            $runs = [];
            $targets = $this->targets($destinationId);
            $this->progressBase = ['kind' => BackupRun::CHECK, 'trigger' => $trigger, 'started_at' => now()->toIso8601String(), 'count' => $targets->count()];

            try {
                foreach ($targets->values() as $index => $destination) {
                    $this->progressBase['index'] = $index + 1;

                    // Nothing to read back before the first backup.
                    if ($destination->repository_id === null) {
                        $say("{$destination->name}: no backup there yet.");

                        continue;
                    }

                    $run = $this->startRun($destination, BackupRun::CHECK, $trigger);
                    $this->reportProgress(['phase' => 'check', 'destination_id' => $destination->id, 'destination' => $destination->name]);
                    $say("Checking {$destination->name} ({$destination->location()})…");

                    try {
                        $repo = $this->destinations->repository($destination);
                        $this->destinations->connect($destination, $password);
                        $this->restic->check($repo, $password, $subset);
                        $this->finish($run, BackupRun::OK);
                    } catch (ResticException $e) {
                        $this->finish($run, BackupRun::FAILED, $e->reason, $e->getMessage());
                    } catch (Throwable $e) {
                        report($e);
                        $this->finish($run, BackupRun::FAILED, ResticException::FAILED, $e->getMessage());
                    }

                    $runs[] = $run;
                }
            } finally {
                $this->progressBase = [];
                Cache::forget(self::PROGRESS_KEY);
                BackupService::forgetAlert();
            }

            return $runs;
        });
    }

    /**
     * The progress of the backup running now, as the last status line restic
     * printed, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function progress(): ?array
    {
        try {
            $value = Cache::get(self::PROGRESS_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * Free and total space of the backup disk at its last backup, or null.
     *
     * @return array{free: int, total: int, at: string}|null
     */
    public static function diskSpace(int $destinationId): ?array
    {
        try {
            $value = Cache::get(self::DISK_SPACE_KEY.$destinationId);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /** The recovery key, made the first time. */
    public function password(): string
    {
        return RecoveryKey::ensure()['key'];
    }

    // ── One destination ─────────────────────────────────────────────────────

    /**
     * @param  array{paths: list<string>, excludes: list<string>}  $paths
     * @param  callable(string): void  $say
     */
    private function backupOne(BackupDestination $destination, string $password, array $paths, string $trigger, bool $prune, callable $say): BackupRun
    {
        $run = $this->startRun($destination, BackupRun::BACKUP, $trigger);
        $say("Backing up to {$destination->name} ({$destination->location()})…");

        try {
            $this->reportProgress(['phase' => 'connect', 'destination_id' => $destination->id, 'destination' => $destination->name]);
            $repo = $this->destinations->repository($destination);
            $this->destinations->connect($destination, $password);
            $this->restic->unlock($repo, $password);

            $lastWrite = 0.0;
            $result = $this->restic->backup($repo, $password, $paths['paths'], $paths['excludes'], function (array $status) use ($destination, $run, &$lastWrite): void {
                if (microtime(true) - $lastWrite < 4.5) {
                    return;
                }

                $lastWrite = microtime(true);
                $this->reportProgress([
                    'phase' => 'upload',
                    'run_id' => $run->id,
                    'destination_id' => $destination->id,
                    'destination' => $destination->name,
                    'percent' => (float) ($status['percent_done'] ?? 0),
                    'files_done' => (int) ($status['files_done'] ?? 0),
                    'files_total' => (int) ($status['total_files'] ?? 0),
                    'bytes_done' => (int) ($status['bytes_done'] ?? 0),
                    'bytes_total' => (int) ($status['total_bytes'] ?? 0),
                    'seconds_remaining' => isset($status['seconds_remaining']) ? (int) $status['seconds_remaining'] : null,
                ]);
            });

            if ($destination->kind === BackupDestination::DISK) {
                $this->rememberDiskSpace($destination);
            }

            $run->forceFill([
                'snapshot_id' => $result['snapshot_id'],
                'files_new' => $result['files_new'],
                'files_changed' => $result['files_changed'],
                'files_total' => $result['files_total'],
                'bytes_added' => $result['bytes_added'],
                'bytes_total' => $result['bytes_total'],
            ]);

            $status = BackupRun::OK;
            $error = null;
            $code = null;

            if (! $result['complete']) {
                $status = BackupRun::WARNING;
                $code = 'unreadable';
                $error = 'Some files could not be read and are not in this backup: '.implode('; ', array_slice($result['unreadable'], 0, 5));
            }

            $say(sprintf(
                'Snapshot %s: %d new, %d changed, %s added.',
                substr((string) $result['snapshot_id'], 0, 8),
                $result['files_new'],
                $result['files_changed'],
                self::bytes($result['bytes_added']),
            ));

            // The retention never makes a good backup fail: a problem here is
            // recorded on the run and tried again the next night.
            try {
                $this->reportProgress(['phase' => 'retention', 'destination_id' => $destination->id, 'destination' => $destination->name]);
                $say($prune ? 'Applying the retention and freeing space…' : 'Applying the retention…');
                $this->restic->forget($repo, $password, self::keep(), $prune);
            } catch (ResticException $e) {
                Log::warning('Backup retention failed', ['destination' => $destination->id, 'reason' => $e->reason, 'error' => $e->getMessage()]);

                if ($status === BackupRun::OK) {
                    $status = BackupRun::WARNING;
                    $code = 'retention_failed';
                    $error = 'The backup was made, but old backups could not be removed: '.$e->getMessage();
                }
            }

            $this->rememberSnapshots($destination, $repo, $password);
            $this->finish($run, $status, $code, $error);
        } catch (ResticException $e) {
            $this->finish($run, BackupRun::FAILED, $e->reason, $e->getMessage());
            $say("Failed: {$e->getMessage()}");
        } catch (Throwable $e) {
            report($e);
            $this->finish($run, BackupRun::FAILED, ResticException::FAILED, $e->getMessage());
            $say("Failed: {$e->getMessage()}");
        }

        return $run;
    }

    /** @param  array<string, mixed>  $values */
    private function reportProgress(array $values): void
    {
        try {
            // Kept an hour: a quiet step (freeing space) can take long, and
            // the lock, not this, says whether a run is going on.
            Cache::put(self::PROGRESS_KEY, $values + $this->progressBase + ['at' => now()->toIso8601String()], 3600);
        } catch (Throwable) {
            // The progress is only shown; a cache problem never stops a backup.
        }
    }

    /** Which backups are there now, for the page that recovers files. */
    private function rememberSnapshots(BackupDestination $destination, Repository $repo, string $password): void
    {
        try {
            SnapshotList::save($destination->id, SnapshotList::recognise($this->restic->snapshots($repo, $password)));
        } catch (Throwable $e) {
            // The backup is made; the page asks for the list again.
            SnapshotList::forget($destination->id);
            Log::warning('The list of backups could not be read', ['destination' => $destination->id, 'error' => $e->getMessage()]);
        }
    }

    /** Measured here because only the backup service sees the disk. */
    private function rememberDiskSpace(BackupDestination $destination): void
    {
        try {
            $folder = $this->destinations->diskFolder();
            $free = @disk_free_space($folder);
            $total = @disk_total_space($folder);

            if ($free !== false && $total !== false) {
                Cache::forever(self::DISK_SPACE_KEY.$destination->id, ['free' => (int) $free, 'total' => (int) $total, 'at' => now()->toIso8601String()]);
            }
        } catch (Throwable) {
            // Only shown in Settings > Backups.
        }
    }

    /** @return Collection<int, BackupDestination> */
    private function targets(?int $destinationId)
    {
        $query = BackupDestination::query()->orderBy('id');

        if ($destinationId !== null) {
            $query->whereKey($destinationId);
        } else {
            $query->where('enabled', true);
        }

        return $query->get();
    }

    /**
     * Put the dump, its manifest, server.json and the lists of files in
     * work/stage, and say what goes into the snapshot.
     *
     * @param  array{name: string, bytes: int, manifest: array<string, mixed>, pruned: list<string>}  $dump
     * @return array{paths: list<string>, excludes: list<string>}
     */
    private function stage(array $dump): array
    {
        $blobs = $this->dumps->paths()['blobs'];

        if ($blobs === null || ! is_dir($blobs)) {
            throw new ResticException(ResticException::FAILED, 'The files are not on a local disk, so Tidebox cannot back them up itself.');
        }

        $work = Workspace::ensure();
        $stage = $work.'/stage';
        Workspace::clean();

        $source = $this->dumps->dbDirectory().'/'.$dump['name'];
        $target = $stage.'/database.dump';

        // A hard link costs nothing; a copy when the dump is on another file system.
        if (! @link($source, $target) && ! @copy($source, $target)) {
            throw new ResticException(ResticException::FAILED, "The dump {$dump['name']} could not be put into the backup.");
        }

        $json = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        file_put_contents($stage.'/database.json', json_encode($dump['manifest'] + ['file' => $dump['name']], $json));

        $old = umask(0077);

        try {
            file_put_contents($stage.'/server.json', json_encode($this->serverInfo($blobs), $json));
            CatalogWriter::write($stage);
        } finally {
            umask($old);
        }

        $excludes = [
            $blobs.'/cloudspace/*/thumbs',
            $blobs.'/previews',
            // Never inside the blob root in a normal install; left out in
            // case someone points the blob root at a parent folder.
            $work.'/cache',
            $work.'/tmp',
            $work.'/ssh',
            $work.'/snapshots',
            $work.'/recover',
            $this->dumps->directory(),
        ];

        return ['paths' => [$blobs, $stage], 'excludes' => $excludes];
    }

    /**
     * What a restore needs to bring this server back besides the files and
     * the database: the key that decrypts what the database holds encrypted
     * (APP_KEY), and how this server was set up.
     *
     * @return array<string, mixed>
     */
    private function serverInfo(string $blobs): array
    {
        $settings = [];

        try {
            foreach (DB::table('server_settings')->where('key', '!=', 'backup_recovery_key')->pluck('value', 'key') as $key => $value) {
                $settings[$key] = json_decode((string) $value, true);
            }
        } catch (Throwable) {
            // Older schema: no settings to keep.
        }

        return [
            'format' => 1,
            'made_at' => now('UTC')->toIso8601String(),
            'version' => (string) config('app.version'),
            'app_url' => (string) config('app.url'),
            'app_key' => (string) config('app.key'),
            'previous_keys' => array_values(array_filter((array) config('app.previous_keys', []))),
            'docker' => (bool) config('tidebox.ml.docker'),
            'blob_root' => $blobs,
            'storage_quota' => config('tidebox.storage_quota'),
            'settings' => $settings,
        ];
    }

    // ── Records ─────────────────────────────────────────────────────────────

    private function startRun(BackupDestination $destination, string $kind, string $trigger): BackupRun
    {
        return BackupRun::query()->create([
            'destination_id' => $destination->id,
            'kind' => $kind,
            'status' => BackupRun::RUNNING,
            'trigger' => $trigger === 'manual' ? 'manual' : 'nightly',
            'started_at' => now(),
        ]);
    }

    private function finish(BackupRun $run, string $status, ?string $code = null, ?string $error = null): void
    {
        $run->forceFill([
            'status' => $status,
            'finished_at' => now(),
            'error_code' => $code,
            'error' => $error !== null ? mb_strimwidth($error, 0, 1000, '…') : null,
        ])->save();
    }

    /** @param  Collection<int, BackupDestination>  $targets */
    private function failAll($targets, string $trigger, CarbonImmutable $started, string $code, string $error): void
    {
        foreach ($targets as $destination) {
            $run = $this->startRun($destination, BackupRun::BACKUP, $trigger);
            $run->started_at = $started;
            $this->finish($run, BackupRun::FAILED, $code, $error);
        }
    }

    /**
     * Runs left "running" by a process that was killed are closed as failed.
     * Called holding the lock, before this run records anything: none of
     * them can still be running.
     */
    private function closeStaleRuns(): void
    {
        BackupRun::query()
            ->where('status', BackupRun::RUNNING)
            ->update([
                'status' => BackupRun::FAILED,
                'error_code' => ResticException::CANCELLED,
                'error' => 'The backup was stopped before it finished (the server or the backup service restarted).',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** Records older than tidebox.backup.runs_keep_days go. */
    private function forgetOldRuns(): void
    {
        try {
            $days = max(7, (int) config('tidebox.backup.runs_keep_days', 90));
            BackupRun::query()->where('started_at', '<', now()->subDays($days))->delete();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{daily: int, weekly: int, monthly: int} */
    public static function keep(): array
    {
        return [
            'daily' => max(1, (int) config('tidebox.backup.keep_daily', 7)),
            'weekly' => max(0, (int) config('tidebox.backup.keep_weekly', 4)),
            'monthly' => max(0, (int) config('tidebox.backup.keep_monthly', 12)),
        ];
    }

    public static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }
}
