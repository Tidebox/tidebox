<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What another service knew about a photo or video, and the way it comes
 * out of an export (docs/plan/import.md, phase I2).
 *
 * - media_facts: date, place and description that came with a file, not in
 *   it. App\Services\MediaMetadata and MediaInspection use them for what
 *   the content does not say, so reading a photo again never loses them.
 *   source_path is the blob they are about; "loose" ones come from another
 *   content of the file, or from the photo it was made of, and only fill
 *   gaps.
 * - import_folders: the folders of a photo library in an import (a year,
 *   an album) and the album each one became.
 * - import_entries: "folder_id"; for a file "info_id", the entry with the
 *   information about it, and "mark" (App\Models\ImportEntry); for the
 *   information what it says ("facts") and "info_key", the photo it is
 *   about, to find it when an album holds the information only.
 * - imports.found: counts of the photo library, for the page; "arranged"
 *   says how much of App\Services\Import\PhotoLibrary::arrange() is done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_facts', function (Blueprint $table) {
            $table->id();
            $table->uuid('file_id');
            // google | icloud
            $table->string('source', 16);
            $table->string('source_path', 512);
            $table->boolean('loose')->default(false);
            $table->timestamp('taken_at')->nullable();
            $table->double('gps_lat')->nullable();
            $table->double('gps_lng')->nullable();
            $table->float('gps_alt')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['file_id', 'source_path']);
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });

        Schema::create('import_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('import_id')->constrained('imports')->cascadeOnDelete();
            $table->text('path');
            $table->char('path_hash', 40);
            // year | album | plain | other; null until all of the export was read
            $table->string('kind', 8)->nullable();
            // From the album's own information file.
            $table->boolean('has_info')->default(false);
            $table->text('title')->nullable();
            $table->boolean('paired')->default(false);
            // The album: the name it gets, and once there is one, which.
            $table->string('album_name', 120)->nullable();
            $table->uuid('album_id')->nullable();

            $table->unique(['import_id', 'path_hash']);
        });

        Schema::table('import_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('folder_id')->nullable();
            $table->unsignedBigInteger('info_id')->nullable();
            // The information is that of the photo it was made from.
            $table->boolean('inherited')->default(false);
            $table->string('mark', 8)->nullable();
            $table->text('facts')->nullable();
            $table->char('info_key', 40)->nullable();
        });

        // Only photo libraries use them: the rows of any other archive stay
        // out of the indexes.
        DB::statement('create index import_entries_folder_index on import_entries (folder_id, kind, id) where folder_id is not null');
        DB::statement('create index import_entries_info_index on import_entries (info_id) where info_id is not null');
        DB::statement('create index import_entries_info_key_index on import_entries (import_id, info_key) where info_key is not null');
        DB::statement('create index import_folders_unpaired_index on import_folders (import_id, id) where not paired');
        DB::statement('create index import_entries_content_index on import_entries (import_id, crc32) where folder_id is not null');

        Schema::table('imports', function (Blueprint $table) {
            $table->json('found')->nullable();
            $table->unsignedTinyInteger('arranged')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn(['found', 'arranged']);
        });

        foreach (['folder', 'info', 'info_key', 'content'] as $name) {
            DB::statement("drop index if exists import_entries_{$name}_index");
        }

        Schema::table('import_entries', function (Blueprint $table) {
            $table->dropColumn(['folder_id', 'info_id', 'inherited', 'mark', 'facts', 'info_key']);
        });

        Schema::dropIfExists('import_folders');
        Schema::dropIfExists('media_facts');
    }
};
