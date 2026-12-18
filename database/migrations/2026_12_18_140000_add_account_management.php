<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account management by an admin (Settings > Users).
 *
 * - users.disabled_at: the account cannot sign in and every session,
 *   device token and app password it holds is refused; its public links
 *   answer 404. Null for an active account.
 * - users.deleting_at: an admin asked to delete the (disabled) account;
 *   the queued deletion is running. Null otherwise.
 * - account_links: one-time links an admin hands out by hand. "invite"
 *   creates a new account (role and quota chosen by the admin, valid 7
 *   days); "password_reset" sets a new password for an existing account
 *   (valid 24 hours). Only the SHA-256 of the token is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('deleting_at')->nullable();
        });

        Schema::create('account_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // invite | password_reset
            $table->string('kind', 16);
            $table->char('token_hash', 64)->unique();
            // password_reset: the account; invite: the account it created.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // invite only: prefilled (the e-mail then cannot be changed),
            // the role and the personal quota in bytes (null: none).
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->unsignedBigInteger('storage_quota')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_links');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['disabled_at', 'deleting_at']);
        });
    }
};
