<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bookkeeping of the optional ML service (docs/ml.md):
 *
 *  - ml_analyses: one row per file and task (clip, ocr, faces) once the
 *    service has analysed it, or failed to. source_path is the blob that
 *    was analysed: when the content changes the row is stale and the file
 *    is analysed again. The results themselves live in the tables of each
 *    task (from phase P2 on).
 *  - ml_settings: the owner's choices in Settings > Intelligence: which
 *    tasks run (null: the defaults) and whether analysis is paused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_analyses', function (Blueprint $table) {
            $table->id();
            $table->uuid('file_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('task', 16);
            $table->string('state', 16);
            $table->string('source_path', 512)->nullable();
            $table->string('model', 128)->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->string('error', 255)->nullable();
            $table->timestamp('analysed_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->unique(['file_id', 'task']);
            $table->index(['user_id', 'task', 'state']);
        });

        Schema::create('ml_settings', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('tasks')->nullable();
            $table->boolean('paused')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_settings');
        Schema::dropIfExists('ml_analyses');
    }
};
