<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quick sign-in requests: a signed-out browser shows a QR code, a
     * signed-in phone approves it, and the browser is signed in on its next
     * poll. The secret in the QR code is stored only as a SHA-256 hash, and
     * the request is bound to the browser session that created it through
     * the hash of a key kept in that session.
     */
    public function up(): void
    {
        Schema::create('login_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('secret_hash', 64)->unique();
            // SHA-256 of the random key stored in the creating session.
            $table->char('session_hash', 64);
            // Two digits shown on both screens.
            $table->unsignedTinyInteger('match_number');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            // pending | approved | denied | consumed | expired
            $table->string('status', 16)->default('pending');
            // The account the browser is signed in to: whoever approved.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('approved_by_device_id')->nullable()->constrained('devices')->nullOnDelete();
            // Wrong match numbers typed in the app; the request is denied
            // after a few of them.
            $table->unsignedTinyInteger('failed_matches')->default(0);
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_requests');
    }
};
