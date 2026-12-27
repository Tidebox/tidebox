<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import of the archives other clouds give (docs/plan/import.md).
 *
 * - imports: one row per import, with its counts. "ticket" is the right to
 *   work on it: a worker takes a new one when it starts, and every write it
 *   makes names it, so a second worker, or a worker somebody stopped, can
 *   write nothing more (App\Services\Import\ImportEngine).
 * - import_archives: the archives of an import: a file of the account
 *   (file_id, pinned by the blob it had when it was read) or a file of the
 *   server (path). "read_offset" is how far its index was read.
 * - import_entries: what the archives hold, one row per file or folder,
 *   with where its bytes are in the archive. Deleted
 *   tidebox.import.keep_days after the end; the counts stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // zip | google | icloud
            $table->string('source', 16);
            // checking | ready | running | stopped | done | failed
            $table->string('status', 12);
            // queue: the worker; console: a command somebody runs
            $table->string('runner', 8)->default('queue');
            // Tidebox folder the content goes to, "/a/b"
            $table->text('target');
            $table->json('options');
            $table->string('ticket', 40);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('step_started_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->unsignedSmallInteger('crashes')->default(0);
            // Entries left out because of that, since the start or "Continue".
            $table->unsignedSmallInteger('crashed_entries')->default(0);
            // What the archives hold.
            $table->unsignedBigInteger('files_total')->default(0);
            $table->unsignedBigInteger('bytes_total')->default(0);
            $table->unsignedBigInteger('files_likely')->default(0);
            $table->unsignedBigInteger('bytes_likely')->default(0);
            $table->unsignedBigInteger('files_ignored')->default(0);
            // What became of it.
            $table->unsignedBigInteger('files_stored')->default(0);
            $table->unsignedBigInteger('files_known')->default(0);
            $table->unsignedBigInteger('files_failed')->default(0);
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->unsignedBigInteger('bytes_stored')->default(0);
            $table->unsignedBigInteger('bytes_current')->default(0);
            $table->text('current')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('status');
        });

        Schema::create('import_archives', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('import_id')->constrained('imports')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignUuid('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->text('disk_path')->nullable();
            $table->text('path')->nullable();
            $table->string('name');
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('mtime')->nullable();
            // waiting | read | done | failed | deleted
            $table->string('status', 12);
            $table->unsignedBigInteger('read_offset')->nullable();
            $table->unsignedInteger('entries')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            // Bytes of the file its entries account for, and entries that are
            // neither files nor folders (links): with something missing the
            // archive is never deleted.
            $table->unsignedBigInteger('packed_bytes')->default(0);
            $table->unsignedInteger('left_out')->default(0);
            $table->string('error_code', 32)->nullable();
            $table->timestamps();

            $table->unique(['import_id', 'position']);
            $table->index('file_id');
        });

        Schema::create('import_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('import_id')->constrained('imports')->cascadeOnDelete();
            $table->foreignId('archive_id')->constrained('import_archives')->cascadeOnDelete();
            // Order in the archive's index: a page of it is written once.
            $table->unsignedInteger('position');
            // file | folder
            $table->string('kind', 8);
            // Below the import's target, cleaned; name is its last part.
            $table->text('path');
            $table->string('name');
            $table->boolean('media')->default(false);
            // Where the bytes are in the archive.
            $table->unsignedBigInteger('header_offset');
            $table->unsignedInteger('method');
            $table->unsignedBigInteger('packed_size');
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('crc32');
            $table->timestamp('modified_at')->nullable();
            // Seems to be in the account already (an estimate of the check).
            $table->boolean('likely')->default(false);
            // waiting | stored | known | failed
            $table->string('state', 8);
            $table->string('error_code', 32)->nullable();
            // The file it became, or the one that was there. No foreign key:
            // every deleted file would have to look through this table.
            $table->uuid('file_id')->nullable()->index();

            $table->unique(['archive_id', 'position']);
            $table->index(['import_id', 'state', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_entries');
        Schema::dropIfExists('import_archives');
        Schema::dropIfExists('imports');
    }
};
