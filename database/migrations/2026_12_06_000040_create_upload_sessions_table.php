<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resumable uploads. The server owns the received offset: the bytes of
     * an upload in progress are in a part file named after the row id in
     * the scratch directory, and "received" says how many of them count.
     */
    public function up(): void
    {
        Schema::create('upload_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The folder the file goes into (null = root). No foreign key:
            // the folder may be deleted while bytes are still arriving, and
            // finalizing reports that instead of losing the row.
            $table->uuid('parent_id')->nullable();
            $table->string('name', 255);
            // What the client said at first; the detected type once the
            // bytes are complete.
            $table->string('mime', 127)->nullable();
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('received')->default(0);
            // File.lastModified of the browser, to the second.
            $table->timestamp('client_modified_at')->nullable();
            $table->string('on_conflict', 16)->nullable();
            // Serialized (base64) SHA-256 state of the bytes received so far.
            $table->text('hash_state')->nullable();
            // Hex SHA-256 of the whole content, kept once all bytes are in.
            $table->char('sha256', 64)->nullable();
            $table->string('thumb_path')->nullable();
            // Where the finished bytes went in the blob store; written
            // BEFORE they are moved there, so a crash leaves them findable.
            $table->string('blob_path')->nullable();
            $table->uuid('file_id')->nullable();
            // created | replaced | renamed | unchanged | skipped
            $table->string('outcome', 16)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'completed_at']);
            $table->index(['user_id', 'name', 'size']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_sessions');
    }
};
