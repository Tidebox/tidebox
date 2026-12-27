<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backups made by Tidebox itself (docs/plan/backups.md).
 *
 * - backup_destinations: where the restic snapshots go. "kind" is disk
 *   (the backup disk of this computer), sftp (another server) or s3;
 *   "settings" holds the connection details encrypted with APP_KEY
 *   (App\Models\BackupDestination casts it). "repository_id" is the id
 *   restic gave the repository, so a different repository found later at
 *   the same place is noticed. "host_key" is the SSH host key the owner
 *   confirmed (sftp), pinned for every later connection.
 * - backup_runs: one row per destination for every backup, check or prune,
 *   with what restic reported. "error_code" is a short code the pages
 *   translate; "error" the one line restic or the run gave. Rows older than
 *   tidebox.backup.runs_keep_days are deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_destinations', function (Blueprint $table) {
            $table->id();
            // disk | sftp | s3
            $table->string('kind', 8);
            $table->string('name', 120);
            $table->text('settings');
            $table->string('repository_id', 80)->nullable();
            $table->text('host_key')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('destination_id')->nullable()->constrained('backup_destinations')->nullOnDelete();
            // backup | check | prune
            $table->string('kind', 8);
            // running | ok | warning | failed
            $table->string('status', 8);
            // nightly | manual
            $table->string('trigger', 8)->default('nightly');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('snapshot_id', 80)->nullable();
            $table->unsignedBigInteger('files_new')->nullable();
            $table->unsignedBigInteger('files_changed')->nullable();
            $table->unsignedBigInteger('files_total')->nullable();
            $table->unsignedBigInteger('bytes_added')->nullable();
            $table->unsignedBigInteger('bytes_total')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['destination_id', 'kind', 'started_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_destinations');
    }
};
