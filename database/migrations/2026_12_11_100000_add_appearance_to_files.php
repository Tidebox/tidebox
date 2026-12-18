<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Folder colour and icon (App\Support\FolderAppearance): two nullable
     * names, null being the default look.
     *
     * Both are user-visible state, so the change log triggers of
     * 2026_12_09_110000_create_file_changes are rebuilt with them in their
     * column lists: changing a folder's colour bumps files.rev and writes an
     * 'updated' row to file_changes, and the phones see it in the feed.
     * Additive: the release before this one ignores the columns and the
     * triggers still work for it.
     */
    private const OLD_REV_COLUMNS = ['parent_id', 'name', 'is_trashed', 'disk_path', 'is_starred'];

    private const OLD_CHANGE_COLUMNS = [
        'parent_id', 'name', 'is_trashed', 'disk_path', 'size', 'sha256', 'modified_at',
        'mime_type', 'is_starred', 'taken_at', 'thumb_path',
    ];

    private const APPEARANCE_COLUMNS = ['color', 'icon'];

    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->string('color', 16)->nullable();
            $table->string('icon', 48)->nullable();
        });

        $this->triggers(
            [...self::OLD_REV_COLUMNS, ...self::APPEARANCE_COLUMNS],
            [...self::OLD_CHANGE_COLUMNS, ...self::APPEARANCE_COLUMNS],
        );
    }

    public function down(): void
    {
        // The triggers first: they name the columns about to go.
        $this->triggers(self::OLD_REV_COLUMNS, self::OLD_CHANGE_COLUMNS);

        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn(['color', 'icon']);
        });
    }

    /**
     * Rebuilds the two triggers whose column lists change (files_rev and
     * files_change_upd); the insert/delete triggers do not list columns.
     *
     * @param  list<string>  $revColumns
     * @param  list<string>  $changeColumns
     */
    private function triggers(array $revColumns, array $changeColumns): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() === 'pgsql') {
            $revNew = $this->row('NEW', $revColumns);
            $revOld = $this->row('OLD', $revColumns);
            $changeNew = $this->row('NEW', $changeColumns);
            $changeOld = $this->row('OLD', $changeColumns);

            // Replacing the function is enough for files_rev: the trigger
            // calls it by name.
            $db->unprepared(<<<SQL
                CREATE OR REPLACE FUNCTION cloudspace_files_rev() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF {$revNew} IS DISTINCT FROM {$revOld} THEN
                        NEW.rev := OLD.rev + 1;
                    END IF;
                    RETURN NEW;
                END \$\$;
                SQL);

            // The column list of files_change_upd is in its WHEN clause.
            $db->unprepared('DROP TRIGGER IF EXISTS files_change_upd ON files');
            $db->unprepared(<<<SQL
                CREATE TRIGGER files_change_upd AFTER UPDATE ON files
                    FOR EACH ROW WHEN ({$changeNew} IS DISTINCT FROM {$changeOld})
                    EXECUTE FUNCTION cloudspace_files_change()
                SQL);

            return;
        }

        $revChanged = $this->distinct($revColumns);
        $changed = $this->distinct($changeColumns);

        $db->unprepared('DROP TRIGGER IF EXISTS files_rev');
        $db->unprepared(<<<SQL
            CREATE TRIGGER files_rev AFTER UPDATE ON files
            FOR EACH ROW WHEN {$revChanged}
            BEGIN
                UPDATE files SET rev = OLD.rev + 1 WHERE id = NEW.id;
            END
            SQL);

        $db->unprepared('DROP TRIGGER IF EXISTS files_change_upd');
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
