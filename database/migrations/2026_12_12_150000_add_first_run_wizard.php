<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The first-run wizard: settings of the whole server chosen in the browser
 * (server_settings, read over the env defaults by App\Services\ServerSettings),
 * and where the owner is in it: onboarded_at once the wizard is finished
 * or skipped, first_steps_dismissed_at once the "First steps" notice of the
 * files page is closed. Accounts that exist already have done both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamp('first_steps_dismissed_at')->nullable();
        });

        DB::table('users')->update([
            'onboarded_at' => now(),
            'first_steps_dismissed_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['onboarded_at', 'first_steps_dismissed_at']);
        });

        Schema::dropIfExists('server_settings');
    }
};
