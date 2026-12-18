<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The picture vectors of the ML task "clip" (docs/ml.md): one row per
 * photo, 512 float32 values packed little-endian and base64-encoded (portable
 * across PostgreSQL and sqlite), L2-normalised, so the
 * cosine of two vectors is their dot product. They power search by
 * content and the "similar shots" tier of the duplicate finder. model
 * names the model that made the vector: vectors of different models are
 * never compared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_embeddings', function (Blueprint $table) {
            $table->uuid('file_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('model', 128);
            $table->text('vector');
            $table->timestamp('created_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->index(['user_id', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_embeddings');
    }
};
