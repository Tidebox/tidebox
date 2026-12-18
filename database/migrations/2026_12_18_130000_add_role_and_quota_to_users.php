<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * More than one account per installation.
 *
 * - is_admin: the accounts that run the server (storage allocation,
 *   backups, server-wide settings, the ML service's details). The oldest
 *   existing account, the owner so far, becomes the first admin.
 * - storage_quota: a personal limit in bytes, null for none. Every write
 *   also stays within the server allocation (tidebox.storage_quota),
 *   counted across all accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
            $table->unsignedBigInteger('storage_quota')->nullable();
        });

        $owner = DB::table('users')->min('id');

        if ($owner !== null) {
            DB::table('users')->where('id', $owner)->update(['is_admin' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_admin', 'storage_quota']);
        });
    }
};
