<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Prevents two rows with the same (user_id, parent_id, name) among
     * non-trashed files — closes a race window where two concurrent
     * requests (double submit, retried upload) can both pass the
     * application-level "does this name already exist" check and each
     * insert a row, leaving a silent duplicate.
     *
     * A partial index (Postgres-only, matches DB_CONNECTION=pgsql) is used
     * instead of a plain unique constraint because:
     *  - it must exclude trashed rows: a file can share a name with one
     *    already in the trash (that's expected — trash is a separate
     *    namespace), so a constraint covering trashed rows would break
     *    normal delete-then-recreate workflows.
     *  - parent_id is nullable (root-level files) and NULL is never equal
     *    to NULL in a unique constraint, so root-level duplicates need
     *    parent_id coalesced to a sentinel value to be caught at all.
     */
    public function up(): void
    {
        // Tests run against sqlite (:memory:); the app's own DB_CONNECTION
        // is pgsql. sqlite has no uuid type, so the cast that pgsql needs
        // on the COALESCE sentinel would break it there.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX files_user_parent_name_unique
                ON files (user_id, COALESCE(parent_id, '00000000-0000-0000-0000-000000000000'), name)
                WHERE is_trashed = 0
            SQL);

            return;
        }

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX files_user_parent_name_unique
            ON files (user_id, COALESCE(parent_id, '00000000-0000-0000-0000-000000000000'::uuid), name)
            WHERE is_trashed = false
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS files_user_parent_name_unique');
    }
};
