<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two promises a client of the mobile API can make when it opens an
     * upload (App\Services\UploadSessionService::start):
     *
     *  - expected_sha256: the hex SHA-256 the client computed; a finished
     *    upload whose bytes hash differently is discarded
     *    (checksum_mismatch) instead of becoming a file;
     *  - replace_etag: with on_conflict=replace, the content etag of the
     *    file the client means to overwrite; when the file has changed
     *    since, nothing is written (precondition_failed).
     */
    public function up(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->char('expected_sha256', 64)->nullable();
            $table->string('replace_etag', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropColumn(['expected_sha256', 'replace_etag']);
        });
    }
};
