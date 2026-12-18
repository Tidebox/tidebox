<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which files are in which album. Both keys cascade: deleting an album
     * drops its rows here (never the files), and a file that is permanently
     * deleted leaves every album it was in. A file in the trash keeps its
     * rows, so it comes back into its albums when it is restored; the
     * album queries skip trashed files.
     */
    public function up(): void
    {
        Schema::create('album_file', function (Blueprint $table) {
            $table->uuid('album_id');
            $table->uuid('file_id');
            $table->timestamp('added_at')->useCurrent();

            $table->primary(['album_id', 'file_id']);
            // The cascade from files looks rows up by file_id.
            $table->index('file_id');

            $table->foreign('album_id')->references('id')->on('albums')->cascadeOnDelete();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('album_file');
    }
};
