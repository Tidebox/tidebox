<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The whole file schema later features rely on, in one migration:
     * content-derived columns on files and file_versions, and the indexes
     * the folder tree needs.
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            // Hex SHA-256 of the current content (null until computed).
            $table->char('sha256', 64)->nullable();
            // When the CONTENT last changed; rename, star and move leave it alone.
            $table->timestamp('modified_at')->nullable();
            // Capture date of photos and videos.
            $table->timestamp('taken_at')->nullable();
            // Set when thumbnail generation failed, so it is not retried forever.
            $table->timestamp('thumb_failed_at')->nullable();
            // The current content was written by a writer that saves often
            // (editor, WebDAV) and may be replaced without keeping a version.
            $table->boolean('coalescable')->default(false);
        });

        Schema::table('file_versions', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable();
            $table->timestamp('modified_at')->nullable();
            $table->string('mime_type', 127)->nullable();
        });

        Schema::table('files', function (Blueprint $table) {
            // No index started with parent_id: the ON DELETE SET NULL action
            // of the self-referencing key and every "children of" lookup
            // scanned the table.
            $table->index('parent_id');
            // Same leading columns as the index it replaces, plus the name
            // for sibling lookups (name clashes, WebDAV getChild).
            $table->index(['user_id', 'parent_id', 'name']);
            $table->index(['user_id', 'taken_at']);
        });

        Schema::table('files', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'parent_id']);
        });

        // Until now a file's row was only updated when its content was, so
        // updated_at is the best available content date.
        DB::table('files')
            ->where('type', 'file')
            ->whereNull('modified_at')
            ->update(['modified_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->index(['user_id', 'parent_id']);
        });

        Schema::table('files', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'taken_at']);
            $table->dropIndex(['user_id', 'parent_id', 'name']);
            $table->dropIndex(['parent_id']);
        });

        Schema::table('file_versions', function (Blueprint $table) {
            $table->dropColumn(['sha256', 'modified_at', 'mime_type']);
        });

        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn(['sha256', 'modified_at', 'taken_at', 'thumb_failed_at', 'coalescable']);
        });
    }
};
