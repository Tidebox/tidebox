<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fingerprints of a file's content for the duplicate finder: copies that
 * are not byte-identical but show the same thing (a photo resized or
 * recompressed, a video re-encoded, a document saved again).
 *
 *  - image: dHash and pHash (64 bits, 16 hex digits) of the thumbnail, and
 *    the 32x32 greyscale picture itself (base64) to confirm a match block
 *    by block (two photos that differ only in a caption hash alike);
 *  - video: the dHash of five frames spread over the video, and its length;
 *  - document: SHA-256 of its normalised text (PDF, DOCX).
 *
 * source_path is the blob the row was computed from: when the file's
 * content changes (a new disk_path) the row is stale and is computed again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_fingerprints', function (Blueprint $table) {
            $table->uuid('file_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('source_path', 512)->nullable();
            $table->char('dhash', 16)->nullable();
            $table->char('phash', 16)->nullable();
            $table->text('pixels')->nullable();
            $table->json('frames')->nullable();
            $table->double('duration')->nullable();
            $table->char('text_hash', 64)->nullable();
            $table->unsignedInteger('text_length')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('computed_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->index(['user_id', 'kind']);
            $table->index(['user_id', 'text_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_fingerprints');
    }
};
