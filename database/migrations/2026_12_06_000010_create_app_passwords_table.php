<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * App passwords: revocable per-device secrets for WebDAV. Only the
     * SHA-256 of the secret is stored; the secret itself is shown once,
     * when it is created.
     */
    public function up(): void
    {
        Schema::create('app_passwords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The label the owner gave it ("Laptop", "Phone").
            $table->string('name', 60);
            // Hex SHA-256 of the canonical secret (lower case, no dashes).
            $table->char('token_hash', 64)->unique();
            // The first characters of the secret, to tell entries apart.
            $table->string('hint', 8);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->string('last_used_agent', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_passwords');
    }
};
