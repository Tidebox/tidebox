<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('file_id')->constrained('files')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('disk_path');
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();

            $table->index(['file_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_versions');
    }
};
