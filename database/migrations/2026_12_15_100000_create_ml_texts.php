<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The text the ML task "ocr" read in a photo (docs/ml.md): one row per
 * photo that has any text, the lines joined with newlines. File search
 * matches its words as well as the name.
 *
 * On PostgreSQL a GIN trigram index on cloudspace_unaccent(lower(text))
 * (or lower(text) without the unaccent function), the expression
 * File::scopeNameOrTextContains compares against, like
 * files_name_trgm_idx for names. Without pg_trgm there is no index and
 * the search scans the user's texts. Other databases: the table only.
 */
return new class extends Migration
{
    /** A refused CREATE INDEX must not abort the table. */
    public $withinTransaction = false;

    private const INDEX = 'ml_texts_text_trgm_idx';

    public function up(): void
    {
        Schema::create('ml_texts', function (Blueprint $table) {
            $table->uuid('file_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('model', 128);
            $table->text('text');
            $table->unsignedSmallInteger('lines')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->index('user_id');
        });

        $db = DB::connection($this->getConnection());

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $this->createIndex($db);
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_texts');
    }

    private function createIndex(Connection $db): void
    {
        $trigram = $db->selectOne(
            "select n.nspname as schema from pg_extension e join pg_namespace n on n.oid = e.extnamespace where e.extname = 'pg_trgm'"
        );

        if ($trigram?->schema === null) {
            Log::warning('tidebox: pg_trgm is not available, search in picture text runs without an index.');

            return;
        }

        $unaccent = $db->selectOne("select to_regprocedure('cloudspace_unaccent(text)') is not null as available");
        $expression = ($unaccent->available ?? false) ? 'cloudspace_unaccent(lower(text))' : 'lower(text)';

        try {
            $db->unprepared(sprintf(
                'CREATE INDEX IF NOT EXISTS %s ON ml_texts USING gin ((%s) "%s".gin_trgm_ops)',
                self::INDEX,
                $expression,
                str_replace('"', '""', (string) $trigram->schema),
            ));
        } catch (Throwable $e) {
            Log::warning('tidebox: could not create the trigram index on ml_texts.text, search runs without it.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
};
