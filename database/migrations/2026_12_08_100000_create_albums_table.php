<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Photo albums. An album only references photos and videos (see
     * album_file); the files stay in their folders, and deleting an album
     * never deletes a file.
     *
     * cover_file_id is the cover the owner chose; null means "the newest
     * item". It is cleared when that file is permanently deleted.
     */
    public function up(): void
    {
        Schema::create('albums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->uuid('cover_file_id')->nullable();
            $table->timestamps();

            $table->foreign('cover_file_id')->references('id')->on('files')->nullOnDelete();
            $table->index(['user_id', 'updated_at']);
            $table->index('cover_file_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('albums');
    }
};
