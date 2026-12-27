<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * server_alerts: the problems the admin was told about by e-mail and that
 * are not over yet, so that each one is sent once, not at every check
 * (App\Models\ServerAlert).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->string('kind', 32);
            $table->text('data');
            $table->timestamp('opened_at');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_alerts');
    }
};
