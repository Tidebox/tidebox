<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Measured quality of a photo (App\Services\Duplicates\PhotoQuality), used
 * to suggest the copy to keep in Duplicates and the best shot of a burst:
 *
 *  - sharpness: variance of the Laplacian over the sharpest quarter of the
 *    picture, fitted in 1024 x 1024 px (a portrait with a soft background still
 *    counts as sharp);
 *  - brightness: mean luminance 0..1; dark / bright: fraction of pixels
 *    crushed to black or blown to white; contrast: luminance deviation 0..1;
 *  - score: 0..100, sharpness and exposure together.
 *
 * source_path is the blob the row was computed from: when the content
 * changes (a new disk_path) the row is stale and is computed again.
 * Additive: nothing reads it on an older release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_quality', function (Blueprint $table) {
            $table->uuid('file_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source_path', 512)->nullable();
            // What was measured: preview, original or thumb.
            $table->string('source', 16)->nullable();
            $table->float('sharpness')->nullable();
            $table->float('brightness')->nullable();
            $table->float('dark')->nullable();
            $table->float('bright')->nullable();
            $table->float('contrast')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('computed_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_quality');
    }
};
