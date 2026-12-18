<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Devices: phones (and later the native app) paired with an account.
     * A device signs its API requests with a bearer token; only the SHA-256
     * of that token is stored, so it can be shown exactly once, when the
     * device is paired. Each device usually also owns one app password for
     * WebDAV, revoked together with the device.
     */
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // What the app called itself when it was paired ("Pixel 8").
            $table->string('name', 60);
            // android | ios | other
            $table->string('platform', 20);
            // Hex SHA-256 of the whole bearer token.
            $table->char('token_hash', 64)->unique();
            // The WebDAV app password issued at pairing. Revoking the app
            // password alone (Settings > Connections) leaves the device.
            $table->foreignId('app_password_id')->nullable()->constrained('app_passwords')->nullOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            // Set when the device is revoked; the row is kept for a while so
            // the app can be told why it was signed out.
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
