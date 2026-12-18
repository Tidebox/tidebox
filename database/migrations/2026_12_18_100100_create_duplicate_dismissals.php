<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Groups of different shots (bursts, similar shots) the owner looked at
 * and decided to keep as they are: the page stops showing them
 * (App\Services\Duplicates\Dismissals). signature is the MD5 of the sorted
 * file ids of the group, so a group that gains or loses a shot shows up
 * again. Rows go with the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duplicate_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tier', 16);
            $table->char('signature', 32);
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'tier', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duplicate_dismissals');
    }
};
