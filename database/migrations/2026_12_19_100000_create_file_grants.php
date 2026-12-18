<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sharing between accounts of the same server.
 *
 * - file_grants: one row per person a file or folder is shared with.
 *   "view" lets the grantee browse, preview, download and copy; "edit"
 *   also lets them add, rename, move inside the shared tree, replace and
 *   delete (into the owner's trash). Everything inside stays the owner's:
 *   files.user_id never changes. The rows go with the file (cascade) and
 *   with either account.
 * - upload_sessions.uploaded_by: the account that drives an upload into a
 *   folder shared with it. user_id stays the folder's owner (blob path,
 *   quota, pending bytes); null for the owner's own uploads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('file_id')->constrained('files')->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('grantee_id')->constrained('users')->cascadeOnDelete();
            // view | edit
            $table->string('permission', 8);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['file_id', 'grantee_id']);
            $table->index(['grantee_id', 'file_id']);
            $table->index('owner_id');
        });

        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->cascadeOnDelete();
            $table->index('uploaded_by');
        });
    }

    public function down(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropForeign(['uploaded_by']);
            $table->dropIndex(['uploaded_by']);
            $table->dropColumn('uploaded_by');
        });

        Schema::dropIfExists('file_grants');
    }
};
