<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * CREATE EXTENSION may be refused (missing privilege, package not
     * installed). Outside a transaction a refused statement does not abort
     * the statements after it, so the migration can log and carry on.
     */
    public $withinTransaction = false;

    private const INDEX = 'files_name_trgm_idx';

    private const FUNCTION = 'cloudspace_unaccent';

    /**
     * Fast, case- and accent-insensitive "name contains" search on
     * PostgreSQL:
     *
     * - pg_trgm, for a GIN trigram index that serves LIKE '%term%';
     * - unaccent, wrapped in the IMMUTABLE function cloudspace_unaccent(text)
     *   (unaccent itself is only STABLE and cannot be used in an index);
     * - the index files_name_trgm_idx on cloudspace_unaccent(lower(name)), the
     *   exact expression File::scopeNameContains compares against.
     *
     * Each part degrades on its own: without unaccent the index is built on
     * lower(name) (and the scope compares that), without pg_trgm there is no
     * index and searching scans the user's rows. Other databases: no-op.
     */
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $trigramSchema = $this->ensureExtension($db, 'pg_trgm');
        $unaccentSchema = $this->ensureExtension($db, 'unaccent');

        $expression = 'lower(name)';

        if ($unaccentSchema !== null && $this->createUnaccentFunction($db, $unaccentSchema)) {
            $expression = self::FUNCTION.'(lower(name))';
        }

        if ($trigramSchema === null) {
            Log::warning('cloudspace: pg_trgm is not available, file name search runs without an index.');

            return;
        }

        try {
            $db->unprepared(sprintf(
                'CREATE INDEX IF NOT EXISTS %s ON files USING gin ((%s) %s.gin_trgm_ops)',
                self::INDEX,
                $expression,
                $this->quoteIdentifier($trigramSchema),
            ));
        } catch (Throwable $e) {
            Log::warning('cloudspace: could not create the trigram index on files.name, search runs without it.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        // The extensions stay: other objects of the database may use them.
        $db->unprepared('DROP INDEX IF EXISTS '.self::INDEX);
        $db->unprepared('DROP FUNCTION IF EXISTS '.self::FUNCTION.'(text)');
    }

    /**
     * Installs the extension when it is missing and returns the schema it
     * lives in, or null when it is not available.
     */
    private function ensureExtension(Connection $db, string $name): ?string
    {
        try {
            // pg_trgm and unaccent are trusted extensions (PostgreSQL 13+):
            // the database owner may install them without superuser rights.
            $db->unprepared('CREATE EXTENSION IF NOT EXISTS '.$name);
        } catch (Throwable $e) {
            Log::warning("cloudspace: could not install the PostgreSQL extension {$name}.", [
                'error' => $e->getMessage(),
            ]);
        }

        // It may already exist even when the CREATE was refused.
        $row = $db->selectOne(
            'select n.nspname as schema from pg_extension e join pg_namespace n on n.oid = e.extnamespace where e.extname = ?',
            [$name],
        );

        return $row?->schema === null ? null : (string) $row->schema;
    }

    /**
     * cloudspace_unaccent(text): unaccent with an explicit dictionary and
     * schema, so the result never depends on search_path and the function
     * can be declared IMMUTABLE (a requirement for index expressions).
     * Created in the first schema of search_path, where the queries find it.
     */
    private function createUnaccentFunction(Connection $db, string $schema): bool
    {
        $quoted = $this->quoteIdentifier($schema);
        $dictionary = str_replace("'", "''", $quoted.'.unaccent');

        try {
            $db->unprepared(sprintf(
                'CREATE OR REPLACE FUNCTION %s(text) RETURNS text '
                .'LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT '
                .'AS $fn$ SELECT %s.unaccent(\'%s\'::regdictionary, $1) $fn$',
                self::FUNCTION,
                $quoted,
                $dictionary,
            ));

            return true;
        } catch (Throwable $e) {
            Log::warning('cloudspace: could not create cloudspace_unaccent(), search ignores case but not accents.', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
