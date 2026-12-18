<?php

namespace App\Services;

use App\Exceptions\BackupFailed;
use Illuminate\Database\Connection;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Writes a consistent copy of the application database to one file.
 *
 *  - PostgreSQL: pg_dump in its custom format (compressed, restorable table
 *    by table with pg_restore), without owners and grants so it restores
 *    into any role, and without the rows of the tables that only hold
 *    transient state (sessions, cache, cache locks, queued jobs, job
 *    batches): their structure is dumped, their content is not. The
 *    password reaches pg_dump through PGPASSWORD in the child's
 *    environment only, never on its command line.
 *  - SQLite (a file, not :memory:): VACUUM INTO, which writes a consistent
 *    copy even while the database is in use; a plain file copy after a WAL
 *    checkpoint when the library is too old for it.
 *
 * The dump is written to "<dest>.partial", flushed to disk, made readable by
 * the owner only and then renamed into place, so a file with the final name
 * is always complete. On any failure nothing is left behind.
 */
class DatabaseDumper
{
    /** pg_dump may run this long before it is stopped. */
    public const TIMEOUT_SECONDS = 600;

    /** Every custom-format pg_dump archive starts with these bytes. */
    private const PG_MAGIC = 'PGDMP';

    /** Every SQLite 3 database starts with these bytes. */
    private const SQLITE_MAGIC = "SQLite format 3\0";

    /**
     * @return array{driver: string, format: string, bytes: int}
     *
     * @throws BackupFailed
     */
    public function dump(string $destFile, ?string $connection = null): array
    {
        /** @var Connection $db */
        $db = DB::connection($connection);
        $driver = $db->getDriverName();

        $dir = dirname($destFile);

        if (! is_dir($dir) || ! is_writable($dir)) {
            throw BackupFailed::writeFailed("The directory {$dir} does not exist or cannot be written.");
        }

        if (file_exists($destFile)) {
            throw BackupFailed::writeFailed("{$destFile} already exists.");
        }

        $partial = $destFile.'.partial';
        $this->discard($partial);

        try {
            $format = match ($driver) {
                'pgsql' => $this->dumpPostgres($db, $partial),
                'sqlite' => $this->dumpSqlite($db, $partial),
                default => throw BackupFailed::unsupported($driver, 'Only PostgreSQL and file-based SQLite are supported.'),
            };

            $bytes = $this->seal($partial, $destFile);
        } catch (Throwable $e) {
            $this->discard($partial);

            throw $e instanceof BackupFailed ? $e : BackupFailed::dumpFailed($e->getMessage(), $e);
        }

        return ['driver' => $driver, 'format' => $format, 'bytes' => $bytes];
    }

    /**
     * Tables whose rows are never worth restoring (they are recreated empty).
     *
     * @return list<string>
     */
    public static function transientTables(): array
    {
        $tables = [
            config('session.table') ?: 'sessions',
            config('cache.stores.database.table') ?: 'cache',
            config('cache.stores.database.lock_table') ?: 'cache_locks',
            config('queue.connections.database.table') ?: 'jobs',
            config('queue.batching.table') ?: 'job_batches',
        ];

        // Only plain identifiers: anything else would be read as a pattern.
        return array_values(array_unique(array_filter(
            array_map('strval', $tables),
            static fn (string $table): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $table) === 1,
        )));
    }

    private function dumpPostgres(Connection $db, string $partial): string
    {
        $config = $db->getConfig();

        $command = [
            self::pgDumpBinary(),
            '--format=custom',
            '--no-owner',
            '--no-privileges',
            '--no-password',
            '--file='.$partial,
        ];

        foreach (self::transientTables() as $table) {
            $command[] = '--exclude-table-data='.$table;
        }

        if (($host = trim((string) ($config['host'] ?? ''))) !== '') {
            // A list of hosts ("a,b") is a read/write split; dump the first.
            $command[] = '--host='.trim(explode(',', $host)[0]);
        }

        if (($port = trim((string) ($config['port'] ?? ''))) !== '') {
            $command[] = '--port='.$port;
        }

        if (($user = (string) ($config['username'] ?? '')) !== '') {
            $command[] = '--username='.$user;
        }

        $database = (string) ($config['database'] ?? '');

        if ($database === '') {
            throw BackupFailed::unsupported('pgsql', 'No database name is configured.');
        }

        $command[] = '--dbname='.$database;

        $env = ['PGCONNECT_TIMEOUT' => '15'];

        if (($password = (string) ($config['password'] ?? '')) !== '') {
            $env['PGPASSWORD'] = $password;
        }

        if (($sslmode = trim((string) ($config['sslmode'] ?? ''))) !== '') {
            $env['PGSSLMODE'] = $sslmode;
        }

        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)
                ->env($env)
                ->run($command);
        } catch (ProcessTimedOutException) {
            throw BackupFailed::dumpFailed('pg_dump did not finish within '.self::TIMEOUT_SECONDS.' seconds.');
        }

        if (! $result->successful()) {
            $error = trim($result->errorOutput()) ?: trim($result->output());

            throw BackupFailed::dumpFailed(sprintf(
                'pg_dump exited with code %s: %s',
                $result->exitCode() ?? '?',
                mb_strimwidth($error !== '' ? $error : 'no output', 0, 2000, '…'),
            ));
        }

        $this->expectMagic($partial, self::PG_MAGIC, 'pg_dump');

        return 'pg_dump-custom';
    }

    /**
     * The pg_dump to run: tidebox.backup.pg_dump when set, otherwise the
     * one on PATH or in the usual places. PHP-FPM pools often run with an
     * empty environment (clear_env), where a bare name would not be found.
     */
    public static function pgDumpBinary(): string
    {
        $configured = trim((string) config('tidebox.backup.pg_dump'));

        if ($configured !== '') {
            return $configured;
        }

        return (new ExecutableFinder)->find('pg_dump', 'pg_dump', [
            '/usr/bin',
            '/usr/local/bin',
            '/usr/lib/postgresql/17/bin',
            '/usr/lib/postgresql/16/bin',
            '/opt/homebrew/bin',
        ]) ?? 'pg_dump';
    }

    private function dumpSqlite(Connection $db, string $partial): string
    {
        $database = (string) ($db->getConfig('database') ?? '');

        if ($database === '' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
            throw BackupFailed::unsupported('sqlite', 'An in-memory database has no file to back up.');
        }

        $source = realpath($database);

        if ($source === false || ! is_file($source)) {
            throw BackupFailed::dumpFailed("The SQLite database {$database} does not exist.");
        }

        $pdo = $db->getPdo();

        try {
            $pdo->exec('VACUUM INTO '.$pdo->quote($partial));
        } catch (Throwable $vacuum) {
            // SQLite before 3.27 has no VACUUM INTO: fold the write-ahead
            // log into the main file, then copy it.
            $this->discard($partial);

            try {
                $pdo->exec('PRAGMA wal_checkpoint(FULL)');
            } catch (Throwable) {
                // Not in WAL mode: the main file is the whole database.
            }

            if (! @copy($source, $partial)) {
                throw BackupFailed::dumpFailed("The SQLite database could not be copied ({$vacuum->getMessage()}).");
            }
        }

        $this->expectMagic($partial, self::SQLITE_MAGIC, 'The SQLite copy');

        return 'sqlite';
    }

    /** The dump really is what the tool promises, not an empty or foreign file. */
    private function expectMagic(string $file, string $magic, string $what): void
    {
        clearstatcache(true, $file);

        $handle = @fopen($file, 'rb');
        $head = $handle === false ? false : fread($handle, strlen($magic));

        if ($handle !== false) {
            fclose($handle);
        }

        if ($head !== $magic) {
            throw BackupFailed::dumpFailed("{$what} produced no usable file.");
        }
    }

    /** Flush, restrict to the owner and move into place. Returns the size. */
    private function seal(string $partial, string $destFile): int
    {
        $handle = @fopen($partial, 'r+b');

        if ($handle === false) {
            throw BackupFailed::writeFailed("{$partial} cannot be reopened.");
        }

        try {
            if (function_exists('fsync')) {
                @fsync($handle);
            }
        } finally {
            fclose($handle);
        }

        @chmod($partial, 0600);

        // Never replace an existing dump (two runs in the same second).
        if (file_exists($destFile)) {
            throw BackupFailed::writeFailed("{$destFile} already exists.");
        }

        if (! @rename($partial, $destFile)) {
            throw BackupFailed::writeFailed("{$partial} could not be moved to {$destFile}.");
        }

        clearstatcache(true, $destFile);

        return (int) filesize($destFile);
    }

    private function discard(string $file): void
    {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
