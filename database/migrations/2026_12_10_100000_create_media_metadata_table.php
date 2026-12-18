<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a photo or video says about itself (EXIF, ffprobe) and where it
     * was taken (offline reverse geocoding), one row per inspected file.
     * See docs/photo-metadata.md and App\Services\MediaInspector.
     *
     * source_path is the blob (files.disk_path) the row was read from: a
     * file whose content changed since is inspected again. The row goes
     * with the file when it is deleted for good.
     */
    public function up(): void
    {
        Schema::create('media_metadata', function (Blueprint $table) {
            $table->uuid('file_id')->primary();
            $table->string('source_path', 512)->nullable();

            // As stored in the file; orientation is EXIF 1-8 (5-8 swap the sides).
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedTinyInteger('orientation')->nullable();

            $table->string('camera_make', 64)->nullable();
            $table->string('camera_model', 96)->nullable();
            $table->string('lens', 128)->nullable();
            $table->float('focal_length')->nullable();
            $table->float('aperture')->nullable();
            $table->double('exposure_time')->nullable();
            $table->unsignedInteger('iso')->nullable();
            $table->boolean('flash')->nullable();

            $table->double('gps_lat')->nullable();
            $table->double('gps_lng')->nullable();
            $table->float('gps_alt')->nullable();

            $table->double('duration')->nullable();
            $table->string('video_codec', 32)->nullable();

            $table->string('media_kind', 16);

            // Nearest GeoNames place; names in English and Italian (null
            // when the Italian name is the same), the country as ISO code.
            $table->unsignedBigInteger('place_id')->nullable();
            $table->string('place_city', 128)->nullable();
            $table->string('place_city_it', 128)->nullable();
            $table->string('place_region', 128)->nullable();
            $table->string('place_region_it', 128)->nullable();
            $table->char('place_country', 2)->nullable();

            $table->timestamp('inspected_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();

            // Type chips and kind albums.
            $table->index('media_kind');
            // Places tab, place albums, trips.
            $table->index(['place_country', 'place_id']);
            $table->index('place_id');
            // The map: rows with a position.
            $table->index(['gps_lat', 'gps_lng']);
            // Camera albums.
            $table->index(['camera_make', 'camera_model']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Gallery preferences (the home place of the automatic albums).
            $table->json('photo_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('photo_settings');
        });

        Schema::dropIfExists('media_metadata');
    }
};
