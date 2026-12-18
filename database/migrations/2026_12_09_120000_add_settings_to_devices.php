<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Settings the app keeps on the server (GET/PATCH
     * /api/v1/devices/current/settings): a JSON document, and the camera
     * backup folder as a real column, so a folder deleted for good turns
     * the setting into null ("missing") instead of a dangling id.
     */
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->json('settings')->nullable();
            $table->uuid('backup_folder_id')->nullable();
            $table->timestamp('settings_updated_at')->nullable();

            $table->foreign('backup_folder_id')->references('id')->on('files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropForeign(['backup_folder_id']);
            $table->dropColumn(['settings', 'backup_folder_id', 'settings_updated_at']);
        });
    }
};
