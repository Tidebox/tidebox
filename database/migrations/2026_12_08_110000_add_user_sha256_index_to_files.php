<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'files_user_sha256_idx';

    /**
     * The duplicate finder groups a user's live files by checksum and size
     * (App\Http\Controllers\DuplicatesController).
     *
     * On PostgreSQL the index is partial: only live files that have a
     * checksum, the exact rows the finder reads, so folders, the trash and
     * files still waiting for the checksum backfill cost nothing. The size
     * is the third column, so the grouping can be answered from the index
     * alone. Other databases (sqlite) get the same columns as a plain index.
     */
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() === 'pgsql') {
            $db->statement(sprintf(
                "CREATE INDEX IF NOT EXISTS %s ON files (user_id, sha256, size) WHERE type = 'file' AND is_trashed = false AND sha256 IS NOT NULL",
                self::INDEX,
            ));

            return;
        }

        Schema::table('files', function (Blueprint $table) {
            $table->index(['user_id', 'sha256', 'size'], self::INDEX);
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() === 'pgsql') {
            $db->statement(sprintf('DROP INDEX IF EXISTS %s', self::INDEX));

            return;
        }

        Schema::table('files', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
