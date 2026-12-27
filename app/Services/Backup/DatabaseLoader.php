<?php

namespace App\Services\Backup;

use App\Services\DatabaseDumper;
use Illuminate\Database\Connection;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Loads a dump made by DatabaseDumper into the database of this server, for
 * a restore of the whole server (tidebox:restore).
 *
 *  - PostgreSQL: the custom-format archive, through pg_restore and psql,
 *    in one transaction that stops at the first error, so the database
 *    holds the whole dump or stays as it was. The comments on extensions
 *    are left out: only a superuser may set them, and they change nothing.
 *  - SQLite: the dump is a copy of the database file; it takes the place
 *    of the current file.
 *
 * The database must hold no data that matters: tidebox:restore checks that
 * it has no accounts first. Tables made by "migrate" on an empty database
 * are removed before the load (wipe()), since the dump makes them again.
 */
final class DatabaseLoader
{
    /** The load may run this long before it is stopped (a large database). */
    private const TIMEOUT_SECONDS = 6 * 3600;

    /** The tables of the database, when it has any. */
    public function hasTables(): bool
    {
        return Schema::getTableListing() !== [];
    }

    /**
     * Load the dump.
     *
     * @param  string  $format  pg_dump-custom | sqlite (database.json, dump.format)
     */
    public function load(string $file, string $format): void
    {
        /** @var Connection $db */
        $db = DB::connection();
        $driver = $db->getDriverName();

        match (true) {
            $driver === 'pgsql' && $format === 'pg_dump-custom' => $this->loadPostgres($db, $file),
            $driver === 'sqlite' && $format === 'sqlite' => $this->loadSqlite($db, $file),
            default => throw new ResticException(
                ResticException::FAILED,
                "The backup holds a {$format} database, and this server runs {$driver}: it cannot be loaded here.",
            ),
        };
    }

    private function loadPostgres(Connection $db, string $file): void
    {
        $this->wipePostgres($db);

        $config = $db->getConfig();
        $env = [
            'PGCONNECT_TIMEOUT' => '15',
            'PGDATABASE' => (string) ($config['database'] ?? ''),
        ];

        if (($host = trim((string) ($config['host'] ?? ''))) !== '') {
            $env['PGHOST'] = trim(explode(',', $host)[0]);
        }

        if (($port = trim((string) ($config['port'] ?? ''))) !== '') {
            $env['PGPORT'] = $port;
        }

        if (($user = (string) ($config['username'] ?? '')) !== '') {
            $env['PGUSER'] = $user;
        }

        if (($password = (string) ($config['password'] ?? '')) !== '') {
            $env['PGPASSWORD'] = $password;
        }

        if (($sslmode = trim((string) ($config['sslmode'] ?? ''))) !== '') {
            $env['PGSSLMODE'] = $sslmode;
        }

        $restore = self::pgRestoreBinary();

        // The table of contents, without the comments on extensions.
        $list = Process::timeout(300)->run([$restore, '--list', $file]);

        if (! $list->successful()) {
            throw new ResticException(ResticException::FAILED, 'pg_restore cannot read the dump: '.mb_strimwidth(trim($list->errorOutput()), 0, 500, '…'));
        }

        $scratch = Workspace::ensure().'/tmp/restore-'.bin2hex(random_bytes(8));
        $kept = array_filter(
            preg_split('/\R/', $list->output()) ?: [],
            static fn (string $line): bool => ! preg_match('/^\d+;\s*\d+\s+\d+\s+COMMENT\s+-\s+EXTENSION\s/', $line),
        );
        file_put_contents($scratch.'.toc', implode("\n", $kept)."\n");

        // pg_restore writes the SQL, psql runs it. Not pg_restore straight
        // into the database: pg_restore 17 (the one of the image) starts
        // with "SET transaction_timeout", which PostgreSQL 16 (the one of
        // the Docker install) refuses; the line is dropped on the way. The
        // SQL is one transaction (BEGIN ... COMMIT) and psql stops at the
        // first error, so the database gets the whole dump or nothing: a
        // pg_restore that dies half way never writes the COMMIT.
        $script = <<<'SH'
            { "$1" --single-transaction --no-owner --no-privileges --use-list="$2" --file=- "$3"; echo "$?" > "$5"; } \
              | awk 'NR <= 60 && /^SET transaction_timeout = / { next } { print }' \
              | "$4" --no-psqlrc --quiet --no-password --set=ON_ERROR_STOP=1 --output=/dev/null
            SH;

        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->env($env)->run([
                'sh', '-c', $script, 'sh', $restore, $scratch.'.toc', $file, self::psqlBinary(), $scratch.'.status',
            ]);
            $restored = trim((string) @file_get_contents($scratch.'.status'));
        } catch (ProcessTimedOutException) {
            throw new ResticException(ResticException::FAILED, 'The database load did not finish within '.(self::TIMEOUT_SECONDS / 3600).' hours, and was left as it was.');
        } finally {
            @unlink($scratch.'.toc');
            @unlink($scratch.'.status');
        }

        if (! $result->successful() || $restored !== '0') {
            $error = trim($result->errorOutput()) ?: trim($result->output());

            throw new ResticException(ResticException::FAILED, 'The database could not be loaded, and was left as it was: '.mb_strimwidth($error !== '' ? $error : 'no output', 0, 1500, '…'));
        }

        // This connection was opened on the schema that is gone.
        DB::purge();
    }

    /**
     * Remove what "migrate" made on an empty database, so the dump can make
     * it again: the public schema, with every table, sequence, function and
     * extension in it.
     */
    private function wipePostgres(Connection $db): void
    {
        if (! $this->hasTables()) {
            return;
        }

        $db->statement('DROP SCHEMA public CASCADE');
        $db->statement('CREATE SCHEMA public');
        DB::purge();
    }

    private function loadSqlite(Connection $db, string $file): void
    {
        $target = (string) $db->getConfig('database');

        if ($target === '' || $target === ':memory:' || str_contains($target, 'mode=memory')) {
            throw new ResticException(ResticException::FAILED, 'This server runs an in-memory database: there is no file to restore into.');
        }

        $handle = @fopen($file, 'rb');
        $magic = $handle !== false ? (string) fread($handle, 16) : '';

        if ($handle !== false) {
            fclose($handle);
        }

        if ($magic !== "SQLite format 3\0") {
            throw new ResticException(ResticException::FAILED, 'The database in the backup is not an SQLite file.');
        }

        DB::disconnect();
        $partial = $target.'.restore';

        if (! @copy($file, $partial)) {
            throw new ResticException(ResticException::FAILED, "The database could not be copied next to {$target}.");
        }

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            @unlink($target.$suffix);
        }

        if (! @rename($partial, $target)) {
            @unlink($partial);

            throw new ResticException(ResticException::FAILED, "The database could not take the place of {$target}.");
        }

        DB::purge();
    }

    /** pg_restore next to the pg_dump Tidebox uses, otherwise the one on PATH. */
    public static function pgRestoreBinary(): string
    {
        return self::clientBinary('pg_restore');
    }

    /** psql next to the pg_dump Tidebox uses (the same version as pg_restore). */
    public static function psqlBinary(): string
    {
        return self::clientBinary('psql');
    }

    private static function clientBinary(string $name): string
    {
        $dump = DatabaseDumper::pgDumpBinary();

        if (str_contains($dump, '/')) {
            $sibling = dirname($dump).'/'.$name;

            if (is_file($sibling) && is_executable($sibling)) {
                return $sibling;
            }
        }

        return (new ExecutableFinder)->find($name, $name, [
            '/usr/bin',
            '/usr/local/bin',
            '/usr/lib/postgresql/17/bin',
            '/usr/lib/postgresql/16/bin',
            '/opt/homebrew/bin',
        ]) ?? $name;
    }
}
