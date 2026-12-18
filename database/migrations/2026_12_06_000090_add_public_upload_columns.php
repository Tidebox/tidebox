<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upload-only public links (file requests).
 *
 *  - shares.uploads_count: files stored through the link, shown to the
 *    owner on the Sharing page (there is no other notification);
 *  - upload_sessions.share_id: the link a visitor's upload came through
 *    (null for the owner's own uploads). Deleting the link deletes its
 *    sessions; the files they became stay in the folder;
 *  - upload_sessions.guest_key: sha1 of the visitor's session id, so one
 *    visitor can never see, continue or cancel another visitor's upload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shares', function (Blueprint $table) {
            $table->unsignedInteger('uploads_count')->default(0);
        });

        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->foreignUuid('share_id')->nullable()->constrained('shares')->cascadeOnDelete();
            $table->char('guest_key', 40)->nullable();

            $table->index(['share_id', 'guest_key']);
        });
    }

    public function down(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropIndex(['share_id', 'guest_key']);
            $table->dropConstrainedForeignId('share_id');
            $table->dropColumn('guest_key');
        });

        Schema::table('shares', function (Blueprint $table) {
            $table->dropColumn('uploads_count');
        });
    }
};
