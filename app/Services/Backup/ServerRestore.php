<?php

namespace App\Services\Backup;

use App\Models\BackupDestination;
use App\Services\BackupService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Brings a whole server back from a backup Tidebox made (tidebox:restore,
 * "./tidebox restore"; docs/backups.md, "Restoring a whole server").
 *
 *  1. the destination is reached as a destination of its own that is not
 *     saved (the database is about to be replaced), with the recovery key;
 *  2. the stage folder of the chosen snapshot comes back first, into
 *     work/restore: server.json (APP_KEY, version), database.json and the
 *     dump. A backup made by a newer Tidebox, or of another database
 *     engine, stops here;
 *  3. the blob store comes back into this server's blob root;
 *  4. the dump is loaded (DatabaseLoader), and the thumbnails, which are
 *     never in a backup, are unlinked so the backfill makes them again;
 *  5. what .env needs (APP_KEY, the previous keys) is read once by the
 *     helper (env()), and work/restore is removed.
 *
 * Only into a server without accounts: hasAccounts() is checked first.
 * Snapshots are read without a lock, so a read-only destination works.
 */
final class ServerRestore
{
    /** In work/restore once the database of the backup is loaded. */
    private const LOADED = 'database-loaded';

    /** In work/restore once the backups of the restored server are switched off. */
    private const PAUSED = 'backups-paused';

    public function __construct(
        private Destinations $destinations,
        private Restic $restic,
        private BackupService $backups,
        private DatabaseLoader $loader,
    ) {}

    /** Whether this server already has accounts (then nothing is restored). */
    public function hasAccounts(): bool
    {
        return Schema::hasTable('users') && DB::table('users')->exists();
    }

    /** Whether "migrate" already made tables that the restore replaces. */
    public function hasTables(): bool
    {
        return $this->loader->hasTables();
    }

    /**
     * A destination that is only used for the restore, never saved.
     *
     * @param  array<string, mixed>  $settings
     */
    public function destination(string $kind, array $settings = [], ?string $hostKey = null): BackupDestination
    {
        $destination = new BackupDestination([
            'kind' => $kind,
            'name' => 'restore',
            'settings' => $settings,
            'host_key' => $hostKey,
        ]);
        // Names the known_hosts file of the SSH connection.
        $destination->id = 0;

        return $destination;
    }

    public function repository(BackupDestination $destination): Repository
    {
        $this->destinations->reachable($destination);

        return $this->destinations->repository($destination);
    }

    /**
     * The full backups of the server at that place, newest first.
     *
     * @return list<array{id: string, short_id: string, time: string, blobs: string, stage: string}>
     */
    public function snapshots(Repository $repo, string $key): array
    {
        return SnapshotList::recognise($this->restic->snapshots($repo, $key, readOnly: true));
    }

    /**
     * Bring back the stage folder of a snapshot and read what it says.
     *
     * @param  array{id: string, blobs: string, stage: string}  $snapshot
     * @return array{made_at: string, version: string, app_url: string, blob_root: string, dump: string, format: string, sha256: ?string, counts: array<string, int>}
     */
    public function restoreStage(Repository $repo, string $key, array $snapshot): array
    {
        $dir = $this->workDir();
        File::deleteDirectory($dir);

        if (! @mkdir($dir.'/stage', 0700, true) && ! is_dir($dir.'/stage')) {
            throw new ResticException(ResticException::FAILED, "The folder {$dir} could not be created.");
        }

        $this->restic->restore($repo, $key, $snapshot['id'], $snapshot['stage'], $dir.'/stage');

        $server = $this->readJson($dir.'/stage/server.json');
        $database = $this->readJson($dir.'/stage/database.json');

        if ((int) ($server['format'] ?? 0) !== 1 || ! is_string($server['app_key'] ?? null) || $server['app_key'] === '') {
            throw new ResticException(ResticException::FAILED, 'server.json in the backup is not one this version of Tidebox can read.');
        }

        if (! is_file($dir.'/stage/database.dump')) {
            throw new ResticException(ResticException::FAILED, 'The backup holds no database dump.');
        }

        $mine = (string) config('app.version');
        $theirs = (string) ($server['version'] ?? '');

        if ($theirs !== '' && $mine !== '' && version_compare($theirs, $mine, '>')) {
            throw new ResticException(
                ResticException::FAILED,
                "This backup was made by Tidebox {$theirs}, newer than this one ({$mine}). Update first (./tidebox update {$theirs}), then restore.",
            );
        }

        return [
            'made_at' => (string) ($server['made_at'] ?? $snapshot['time'] ?? ''),
            'version' => $theirs,
            'app_url' => (string) ($server['app_url'] ?? ''),
            'blob_root' => (string) ($server['blob_root'] ?? $snapshot['blobs']),
            'dump' => $dir.'/stage/database.dump',
            'format' => (string) ($database['dump']['format'] ?? ''),
            'sha256' => is_string($database['dump']['sha256'] ?? null) ? $database['dump']['sha256'] : null,
            'counts' => array_map('intval', array_filter((array) ($database['counts'] ?? []), 'is_numeric')),
        ];
    }

    /**
     * Bring back every file, version and trashed item into this server's
     * blob root.
     *
     * @param  array{id: string, blobs: string}  $snapshot
     * @param  (callable(array<string, mixed>): void)|null  $progress
     * @return array{files: int, bytes: int, skipped: int}
     */
    public function restoreFiles(Repository $repo, string $key, array $snapshot, ?callable $progress = null): array
    {
        $root = $this->backups->paths()['blobs'];

        if ($root === null) {
            throw new ResticException(ResticException::FAILED, 'The files of this server are not on a local disk, so they cannot be restored here.');
        }

        if (! is_dir($root) && ! @mkdir($root, 0755, true) && ! is_dir($root)) {
            throw new ResticException(ResticException::FAILED, "The folder of the files ({$root}) could not be created.");
        }

        return $this->restic->restore($repo, $key, $snapshot['id'], $snapshot['blobs'], $root, $progress);
    }

    /**
     * Load the database of the backup, after checking it is the dump the
     * backup recorded.
     *
     * @param  array{dump: string, format: string, sha256: ?string}  $stage
     */
    public function loadDatabase(array $stage): void
    {
        if ($stage['sha256'] !== null && ! hash_equals($stage['sha256'], (string) hash_file('sha256', $stage['dump']))) {
            throw new ResticException(ResticException::FAILED, 'The database dump in the backup is damaged (its SHA-256 does not match). Choose another backup.');
        }

        $this->loader->load($stage['dump'], $stage['format']);
        @unlink($stage['dump']);

        // Thumbnails are not in the backup: the nightly backfill (and the
        // run "./tidebox restore" starts) makes them again for rows without one.
        DB::table('files')->whereNotNull('thumb_path')->update(['thumb_path' => null]);

        // From here on the database is the restored server's: env() may
        // hand out its APP_KEY, also to a "./tidebox restore" run again
        // after this one stopped.
        touch($this->workDir().'/'.self::LOADED);
    }

    /**
     * What .env needs from the restored server, once its database is
     * loaded. Null when no restore got that far. It stays readable until
     * forget(), so a restore that stops after the database was loaded can
     * always be finished by the next "./tidebox restore".
     *
     * @return array{APP_KEY: string, APP_PREVIOUS_KEYS: string, OLD_URL: string, BACKUPS_PAUSED: string}|null
     */
    public function env(): ?array
    {
        $file = $this->workDir().'/stage/server.json';

        if (! is_file($this->workDir().'/'.self::LOADED) || ! is_file($file)) {
            return null;
        }

        $server = $this->readJson($file);
        $previous = array_values(array_filter(array_map('strval', (array) ($server['previous_keys'] ?? []))));

        return [
            'APP_KEY' => (string) ($server['app_key'] ?? ''),
            'APP_PREVIOUS_KEYS' => implode(',', $previous),
            'OLD_URL' => (string) ($server['app_url'] ?? ''),
            'BACKUPS_PAUSED' => is_file($this->workDir().'/'.self::PAUSED) ? '1' : '',
        ];
    }

    /**
     * Switch off every destination of the restored server: another Tidebox
     * still uses them, and two servers writing into the same backups would
     * thin out each other's (the retention keeps one a day of both).
     */
    public function pauseBackups(): void
    {
        if (Schema::hasTable('backup_destinations')) {
            DB::table('backup_destinations')->update(['enabled' => false]);
        }

        // For a restore finished later, when the other Tidebox may be off.
        if (is_dir($this->workDir())) {
            touch($this->workDir().'/'.self::PAUSED);
        }
    }

    /**
     * The other servers the restored backups go to over SFTP, as
     * user@host[:port]. They know the SSH key of the old computer, not the
     * one of this computer, so each needs the new line in authorized_keys.
     * The server the restore came from is left out: its line is there.
     *
     * The settings of the destinations are encrypted with the APP_KEY of
     * the old server, which .env gets only after the restore: they are read
     * with the key in server.json. Call it after loadDatabase().
     *
     * @return list<string>
     */
    public function otherSftpServers(?BackupDestination $source): array
    {
        $server = $this->readJson($this->workDir().'/stage/server.json');
        $keys = array_values(array_filter(array_map(
            static fn ($key): string => self::keyBytes((string) $key),
            [$server['app_key'] ?? '', ...(array) ($server['previous_keys'] ?? [])],
        )));

        if ($keys === [] || ! Schema::hasTable('backup_destinations')) {
            return [];
        }

        $cipher = (string) config('app.cipher', 'AES-256-CBC');

        try {
            $encrypter = (new Encrypter($keys[0], $cipher))->previousKeys(array_slice($keys, 1));
        } catch (RuntimeException) {
            return [];
        }

        $skip = $source?->kind === BackupDestination::SFTP ? self::sftpLabel($source->settings) : null;
        $servers = [];

        foreach (DB::table('backup_destinations')->where('kind', BackupDestination::SFTP)->where('enabled', true)->orderBy('id')->pluck('settings') as $raw) {
            try {
                $settings = json_decode((string) $encrypter->decrypt((string) $raw, false), true);
            } catch (DecryptException) {
                continue;
            }

            if (is_array($settings) && ($label = self::sftpLabel($settings)) !== $skip) {
                $servers[$label] = true;
            }
        }

        return array_keys($servers);
    }

    /** @param  array<string, mixed>  $settings */
    private static function sftpLabel(array $settings): string
    {
        $port = (int) ($settings['port'] ?? 22);

        return ($settings['user'] ?? '').'@'.($settings['host'] ?? '').($port !== 22 ? ':'.$port : '');
    }

    /** The bytes of an APP_KEY ("base64:..." or raw), or '' when unusable. */
    private static function keyBytes(string $key): string
    {
        $key = trim($key);

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return $key;
    }

    /** Remove what the restore left in the work folder. */
    public function forget(): void
    {
        File::deleteDirectory($this->workDir());
    }

    private function workDir(): string
    {
        return Workspace::ensure().'/restore';
    }

    /** @return array<string, mixed> */
    private function readJson(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($data)) {
            throw new ResticException(ResticException::FAILED, 'The backup holds no readable '.basename($file).'.');
        }

        return $data;
    }
}
