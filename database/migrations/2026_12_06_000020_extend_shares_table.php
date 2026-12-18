<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Share links gain a third permission, 'upload' (a folder that visitors can
 * drop files into), and lose the plain index on token: the unique index
 * already covers every lookup by token.
 *
 * The permission column was created with enum(), which is a varchar plus a
 * CHECK constraint on both drivers. PostgreSQL names that constraint
 * shares_permission_check, so it is replaced in place. SQLite cannot alter
 * a constraint, so the column is changed to a plain string(16), which makes
 * Laravel rebuild the table without the old CHECK; the allowed values are
 * then enforced by the application's validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shares', function (Blueprint $table) {
            $table->dropIndex('shares_token_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shares DROP CONSTRAINT IF EXISTS shares_permission_check');
            DB::statement("ALTER TABLE shares ADD CONSTRAINT shares_permission_check CHECK (permission IN ('view', 'download', 'upload'))");

            return;
        }

        Schema::table('shares', function (Blueprint $table) {
            $table->string('permission', 16)->default('download')->change();
        });
    }

    public function down(): void
    {
        // Upload links cannot be expressed with the old schema. Turning them
        // into 'view' links would publish the content of a folder that was
        // only meant to receive files, so they are removed instead (the
        // folder and its files are untouched).
        DB::table('shares')->where('permission', 'upload')->delete();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shares DROP CONSTRAINT IF EXISTS shares_permission_check');
            DB::statement("ALTER TABLE shares ADD CONSTRAINT shares_permission_check CHECK (permission IN ('view', 'download'))");
        } else {
            Schema::table('shares', function (Blueprint $table) {
                $table->enum('permission', ['view', 'download'])->default('download')->change();
            });
        }

        Schema::table('shares', function (Blueprint $table) {
            $table->index('token');
        });
    }
};
