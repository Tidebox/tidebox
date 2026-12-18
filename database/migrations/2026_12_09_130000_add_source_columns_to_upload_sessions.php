<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who is uploading, for the live activity of the web app
     * (GET /activity, App\Services\UploadActivity):
     *
     *  - device_id: the paired device whose token opened the upload (the
     *    Android app, later the desktop client);
     *  - client_key: "<browser>:<tab>" random ids a browser tab sends with
     *    its uploads (X-CloudSpace-Client), so a tab can leave its own
     *    uploads out of what it shows (it has its own upload panel);
     *  - client_label: "Firefox · Linux", from the User-Agent of a browser upload;
     *  - error: why a session whose bytes are all in could not become a
     *    file (parent_missing, conflict, ...), cleared once it does.
     *
     * upload_sessions_open_idx: the open sessions of a user by last
     * progress, read by every poll of the activity endpoint.
     */
    public function up(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->foreignUuid('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('client_key', 80)->nullable();
            $table->string('client_label', 80)->nullable();
            $table->string('error', 32)->nullable();
        });

        DB::connection($this->getConnection())->statement(
            'CREATE INDEX upload_sessions_open_idx ON upload_sessions (user_id, updated_at) WHERE completed_at IS NULL',
        );
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->statement('DROP INDEX IF EXISTS upload_sessions_open_idx');

        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_id');
            $table->dropColumn(['client_key', 'client_label', 'error']);
        });
    }
};
