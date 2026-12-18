<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The change log behind GET /api/v1/changes (App\Services\FileChangeLog).
     *
     *  - files.rev: grows on every user-visible change of an item (name,
     *    folder, trash state, star, content); the API's If-Match.
     *  - file_changes: one row per changed files row, written by database
     *    triggers, so bulk statements, cascades, the importer and manual
     *    SQL are all seen. `seq` (the feed position, commit order) is set
     *    later by the stamper.
     *  - file_change_state: one row; log_id voids every cursor when it
     *    changes, last_seq is the highest stamped seq, pruned_through the
     *    highest seq deleted by the retention prune.
     *
     * Triggers exist for PostgreSQL (plpgsql) and sqlite (the test
     * connection).
     */
    private const REV_COLUMNS = ['parent_id', 'name', 'is_trashed', 'disk_path', 'is_starred'];

    private const CHANGE_COLUMNS = [
        'parent_id', 'name', 'is_trashed', 'disk_path', 'size', 'sha256', 'modified_at',
        'mime_type', 'is_starred', 'taken_at', 'thumb_path',
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $pgsql = $db->getDriverName() === 'pgsql';

        Schema::table('files', function (Blueprint $table) {
            $table->unsignedBigInteger('rev')->default(1);
        });

        Schema::create('file_changes', function (Blueprint $table) use ($pgsql) {
            // Allocation order, not commit order.
            $table->id();
            // Commit order: set by the stamper once the row is visible.
            $table->unsignedBigInteger('seq')->nullable()->unique();
            // No foreign keys: rows outlive users and files.
            $table->unsignedBigInteger('user_id');
            $table->uuid('file_id');
            // After the change; the last parent for a deleted item.
            $table->uuid('parent_id')->nullable();
            // created | updated | moved | trashed | restored | deleted
            $table->string('op', 10);
            $table->timestamp('created_at')->default($pgsql
                ? DB::raw("(now() AT TIME ZONE 'utc')")
                : DB::raw('CURRENT_TIMESTAMP'));

            $table->index(['user_id', 'seq'], 'file_changes_user_seq_idx');
            $table->index('created_at', 'file_changes_created_idx');
        });

        // The stamper reads the rows that have no seq yet.
        $db->statement('CREATE INDEX file_changes_unstamped_idx ON file_changes (id) WHERE seq IS NULL');

        Schema::create('file_change_state', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            // A new value voids every cursor (php artisan cloudspace:file-changes --reset).
            $table->uuid('log_id');
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->unsignedBigInteger('pruned_through')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        $db->table('file_change_state')->insert([
            'id' => 1,
            'log_id' => (string) Str::uuid(),
            'last_seq' => 0,
            'pruned_through' => 0,
            'updated_at' => now(),
        ]);

        $pgsql ? $this->pgsqlTriggers() : $this->sqliteTriggers();
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() === 'pgsql') {
            $db->statement('DROP TRIGGER IF EXISTS files_rev ON files');
            $db->statement('DROP TRIGGER IF EXISTS files_change_ins_del ON files');
            $db->statement('DROP TRIGGER IF EXISTS files_change_upd ON files');
            $db->statement('DROP FUNCTION IF EXISTS cloudspace_files_rev()');
            $db->statement('DROP FUNCTION IF EXISTS cloudspace_files_change()');
        } else {
            foreach (['files_rev', 'files_change_ins', 'files_change_del', 'files_change_upd'] as $trigger) {
                $db->statement("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }

        Schema::dropIfExists('file_change_state');
        Schema::dropIfExists('file_changes');

        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn('rev');
        });
    }

    private function pgsqlTriggers(): void
    {
        $db = DB::connection($this->getConnection());

        $revNew = $this->row('NEW', self::REV_COLUMNS);
        $revOld = $this->row('OLD', self::REV_COLUMNS);
        $changeNew = $this->row('NEW', self::CHANGE_COLUMNS);
        $changeOld = $this->row('OLD', self::CHANGE_COLUMNS);

        // rev: user-visible state only, so a thumbnail or capture date
        // computed after an upload does not break the app's If-Match.
        $db->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION cloudspace_files_rev() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$revNew} IS DISTINCT FROM {$revOld} THEN
                    NEW.rev := OLD.rev + 1;
                END IF;
                RETURN NEW;
            END \$\$;
            SQL);

        $db->unprepared('CREATE TRIGGER files_rev BEFORE UPDATE ON files FOR EACH ROW EXECUTE FUNCTION cloudspace_files_rev()');

        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cloudspace_files_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE kind text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (NEW.user_id, NEW.id, NEW.parent_id, 'created');
                ELSIF TG_OP = 'DELETE' THEN
                    INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (OLD.user_id, OLD.id, OLD.parent_id, 'deleted');
                ELSE
                    kind := CASE
                        WHEN NEW.is_trashed IS DISTINCT FROM OLD.is_trashed THEN CASE WHEN NEW.is_trashed THEN 'trashed' ELSE 'restored' END
                        WHEN (NEW.parent_id, NEW.name) IS DISTINCT FROM (OLD.parent_id, OLD.name) THEN 'moved'
                        ELSE 'updated' END;
                    INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (NEW.user_id, NEW.id, NEW.parent_id, kind);
                END IF;
                RETURN NULL;
            END $$;
            SQL);

        $db->unprepared('CREATE TRIGGER files_change_ins_del AFTER INSERT OR DELETE ON files FOR EACH ROW EXECUTE FUNCTION cloudspace_files_change()');

        $db->unprepared(<<<SQL
            CREATE TRIGGER files_change_upd AFTER UPDATE ON files
                FOR EACH ROW WHEN ({$changeNew} IS DISTINCT FROM {$changeOld})
                EXECUTE FUNCTION cloudspace_files_change()
            SQL);
    }

    /**
     * sqlite: one trigger per event instead of a function. rev is raised by
     * an AFTER UPDATE trigger whose inner UPDATE changes only rev, so it
     * matches neither WHEN again (and sqlite does not fire a trigger from
     * itself unless recursive_triggers is on).
     */
    private function sqliteTriggers(): void
    {
        $db = DB::connection($this->getConnection());

        $revChanged = $this->distinct(self::REV_COLUMNS);
        $changed = $this->distinct(self::CHANGE_COLUMNS);

        $db->unprepared(<<<SQL
            CREATE TRIGGER files_rev AFTER UPDATE ON files
            FOR EACH ROW WHEN {$revChanged}
            BEGIN
                UPDATE files SET rev = OLD.rev + 1 WHERE id = NEW.id;
            END
            SQL);

        $db->unprepared(<<<'SQL'
            CREATE TRIGGER files_change_ins AFTER INSERT ON files
            FOR EACH ROW
            BEGIN
                INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (NEW.user_id, NEW.id, NEW.parent_id, 'created');
            END
            SQL);

        $db->unprepared(<<<'SQL'
            CREATE TRIGGER files_change_del AFTER DELETE ON files
            FOR EACH ROW
            BEGIN
                INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (OLD.user_id, OLD.id, OLD.parent_id, 'deleted');
            END
            SQL);

        $db->unprepared(<<<SQL
            CREATE TRIGGER files_change_upd AFTER UPDATE ON files
            FOR EACH ROW WHEN {$changed}
            BEGIN
                INSERT INTO file_changes (user_id, file_id, parent_id, op) VALUES (
                    NEW.user_id, NEW.id, NEW.parent_id,
                    CASE
                        WHEN NEW.is_trashed IS NOT OLD.is_trashed THEN CASE WHEN NEW.is_trashed THEN 'trashed' ELSE 'restored' END
                        WHEN NEW.parent_id IS NOT OLD.parent_id OR NEW.name IS NOT OLD.name THEN 'moved'
                        ELSE 'updated'
                    END
                );
            END
            SQL);
    }

    /** "(NEW.a, NEW.b)" */
    private function row(string $alias, array $columns): string
    {
        return '('.implode(', ', array_map(fn (string $column) => "{$alias}.{$column}", $columns)).')';
    }

    /** "(NEW.a IS NOT OLD.a OR NEW.b IS NOT OLD.b)": sqlite's null-safe comparison. */
    private function distinct(array $columns): string
    {
        return '('.implode(' OR ', array_map(fn (string $column) => "NEW.{$column} IS NOT OLD.{$column}", $columns)).')';
    }
};
