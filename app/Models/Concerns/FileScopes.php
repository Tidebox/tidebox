<?php

namespace App\Models\Concerns;

use App\Models\File;
use App\Services\MediaMetadata;
use App\Support\FileKind;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Query scopes of App\Models\File.
 *
 * @mixin File
 */
trait FileScopes
{
    /**
     * Per connection: whether the accent-folding SQL function created by the
     * trigram migration exists (it is missing on sqlite, and on PostgreSQL
     * when the unaccent extension could not be installed).
     *
     * @var array<string, bool>
     */
    protected static array $unaccentAvailable = [];

    public function scopeNotTrashed(Builder $query): Builder
    {
        return $query->where('is_trashed', false);
    }

    public function scopeTrashed(Builder $query): Builder
    {
        return $query->where('is_trashed', true);
    }

    /**
     * Trashed items whose parent is not in the trash: what the trash view
     * lists (a deleted folder carries its subtree with it).
     */
    public function scopeTrashRoots(Builder $query): Builder
    {
        return $query->where('is_trashed', true)
            ->whereDoesntHave('parent', fn (Builder $parent) => $parent->where('is_trashed', true));
    }

    public function scopeStarred(Builder $query): Builder
    {
        return $query->where('is_starred', true);
    }

    public function scopeImages(Builder $query): Builder
    {
        return $query->where('type', 'file')
            ->where('mime_type', 'like', 'image/%');
    }

    /**
     * Gallery media: files whose stored mime type is in the image or video
     * family of App\Support\FileKind. The same rule as
     * MediaMetadata::isMedia, so exactly these rows carry a taken_at.
     */
    public function scopeMedia(Builder $query): Builder
    {
        $mime = $query->getModel()->qualifyColumn('mime_type');

        return $query->where($query->getModel()->qualifyColumn('type'), 'file')
            ->where(function (Builder $match) use ($mime) {
                foreach (MediaMetadata::mimePrefixes() as $prefix) {
                    $match->orWhereRaw("lower({$mime}) like ?", [$prefix.'%']);
                }
            });
    }

    /**
     * Everything but gallery media: folders, and files that scopeMedia()
     * leaves out (no mime type included). The Files view lists these; the
     * photos and videos live in the Photos view (owner decision
     * 2026-12-18).
     */
    public function scopeWithoutMedia(Builder $query): Builder
    {
        $model = $query->getModel();
        $mime = $model->qualifyColumn('mime_type');

        return $query->where(function (Builder $kept) use ($model, $mime) {
            $kept->where($model->qualifyColumn('type'), 'folder')
                ->orWhereNull($mime)
                ->orWhere(function (Builder $plain) use ($mime) {
                    foreach (MediaMetadata::mimePrefixes() as $prefix) {
                        $plain->whereRaw("lower({$mime}) not like ?", [$prefix.'%']);
                    }
                });
        });
    }

    /**
     * Newest capture first. Rows whose date was not worked out yet (before
     * tidebox:media-scan ran) sort by their modification or creation
     * date instead of piling up at one end; the id breaks ties so the order
     * is stable.
     */
    public function scopeByCaptureDate(Builder $query): Builder
    {
        $model = $query->getModel();
        $date = 'COALESCE('.$model->qualifyColumn('taken_at').', '
            .$model->qualifyColumn('modified_at').', '
            .$model->qualifyColumn('created_at').')';

        return $query->orderByRaw("{$date} desc")
            ->orderByDesc($model->qualifyColumn('id'));
    }

    /** Folders first, then by name: the order of every server-sorted listing. */
    public function scopeFoldersFirst(Builder $query): Builder
    {
        return $query->orderByRaw("CASE WHEN type = 'folder' THEN 0 ELSE 1 END")
            ->orderBy('name');
    }

    // ── Search ──────────────────────────────────────────────────────────────

    /**
     * The name contains $term, ignoring letter case everywhere and accents on
     * PostgreSQL ("perche" finds "Perché", "CITTA" finds "città"). % and _
     * in the term are taken literally.
     *
     * The LIKE escape character is '!', not a backslash: a backslash inside
     * a quoted SQL literal can confuse PDO's placeholder scanner, which
     * would then miss the placeholders of the terms that follow.
     *
     * On PostgreSQL the comparison is cloudspace_unaccent(lower(name)) LIKE
     * ..., the exact expression of the trigram index files_name_trgm_idx,
     * so terms of three or more characters use the index. Without the
     * unaccent function it is lower(name) LIKE (the index is then built on
     * lower(name)). On sqlite it is lower(name) LIKE, which folds ASCII only.
     */
    public function scopeNameContains(Builder $query, string $term): Builder
    {
        $term = mb_strtolower($term, 'UTF-8');

        if ($term === '') {
            return $query;
        }

        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $column = $query->getModel()->qualifyColumn('name');
        $connection = $query->getConnection();

        if (static::canUnaccent($connection)) {
            return $query->whereRaw(
                "cloudspace_unaccent(lower({$column})) like cloudspace_unaccent(lower(?)) escape '!'",
                [$pattern],
            );
        }

        return $query->whereRaw("lower({$column}) like lower(?) escape '!'", [$pattern]);
    }

    /**
     * The name contains $term, or the text the ML task "ocr" read in the
     * picture does (ml_texts), with the same folding as scopeNameContains:
     * on PostgreSQL the comparison is the expression of the trigram index
     * ml_texts_text_trgm_idx.
     */
    public function scopeNameOrTextContains(Builder $query, string $term): Builder
    {
        $term = mb_strtolower($term, 'UTF-8');

        if ($term === '') {
            return $query;
        }

        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $id = $query->getModel()->qualifyColumn('id');
        $fold = static::canUnaccent($query->getConnection())
            ? fn (string $sql): string => "cloudspace_unaccent(lower({$sql}))"
            : fn (string $sql): string => "lower({$sql})";

        return $query->where(fn (Builder $match) => $match
            ->nameContains($term)
            ->orWhereExists(fn (QueryBuilder $text) => $text
                ->selectRaw('1')
                ->from('ml_texts')
                ->whereColumn('ml_texts.file_id', $id)
                ->whereRaw($fold('ml_texts.text')." like {$fold('?')} escape '!'", [$pattern])));
    }

    /**
     * Every term must appear in the name or in the picture's text (AND),
     * each term in either.
     *
     * @param  iterable<string>  $terms
     */
    public function scopeNameOrTextContainsAll(Builder $query, iterable $terms): Builder
    {
        foreach ($terms as $term) {
            $query->nameOrTextContains($term);
        }

        return $query;
    }

    /**
     * Every term must appear in the name (AND), in any order.
     *
     * @param  iterable<string>  $terms
     */
    public function scopeNameContainsAll(Builder $query, iterable $terms): Builder
    {
        foreach ($terms as $term) {
            $query->nameContains($term);
        }

        return $query;
    }

    /**
     * Items of one kind of App\Support\FileKind: 'folder', or files whose
     * mime type or extension says image, video, audio, pdf, document,
     * archive or text. An unknown kind matches nothing.
     */
    public function scopeOfKind(Builder $query, string $kind): Builder
    {
        if ($kind === FileKind::FOLDER) {
            return $query->where('type', 'folder');
        }

        $predicates = FileKind::predicates($kind);

        if ($predicates === null) {
            return $query->whereRaw('1 = 0');
        }

        $name = $query->getModel()->qualifyColumn('name');

        return $query->where('type', 'file')->where(function (Builder $match) use ($predicates, $name) {
            foreach ($predicates['mime_prefixes'] as $prefix) {
                $match->orWhere('mime_type', 'like', $prefix.'%');
            }

            if ($predicates['mimes'] !== []) {
                $match->orWhereIn('mime_type', $predicates['mimes']);
            }

            foreach ($predicates['extensions'] as $extension) {
                $match->orWhereRaw("lower({$name}) like ?", ['%.'.$extension]);
            }
        });
    }

    /**
     * Content date (modified_at, or created_at for folders and rows written
     * before the column existed) at or after $from and/or before $before.
     */
    public function scopeContentDateBetween(Builder $query, ?DateTimeInterface $from, ?DateTimeInterface $before): Builder
    {
        $date = static::contentDateSql($query);

        if ($from !== null) {
            $query->whereRaw("{$date} >= ?", [$from]);
        }

        if ($before !== null) {
            $query->whereRaw("{$date} < ?", [$before]);
        }

        return $query;
    }

    /** Files of at least $min and less than $max bytes (folders excluded). */
    public function scopeSizeBetween(Builder $query, ?int $min, ?int $max): Builder
    {
        $query->where('type', 'file');

        if ($min !== null) {
            $query->where('size', '>=', $min);
        }

        if ($max !== null) {
            $query->where('size', '<', $max);
        }

        return $query;
    }

    /**
     * The orders of the search view: 'name' (folders first), 'newest',
     * 'oldest' (by content date) and 'largest'. Every order ends with the id
     * so that pages never overlap or skip rows.
     */
    public function scopeSearchOrder(Builder $query, string $sort): Builder
    {
        $date = static::contentDateSql($query);
        $id = $query->getModel()->qualifyColumn('id');
        $size = $query->getModel()->qualifyColumn('size');
        $type = $query->getModel()->qualifyColumn('type');
        $name = $query->getModel()->qualifyColumn('name');

        match ($sort) {
            'newest' => $query->orderByRaw("{$date} desc"),
            'oldest' => $query->orderByRaw("{$date} asc"),
            // Folders and files without a size go last.
            'largest' => $query
                ->orderByRaw("CASE WHEN {$size} IS NULL OR {$type} = 'folder' THEN 1 ELSE 0 END")
                ->orderByDesc($size)
                ->orderBy($name),
            default => $query
                ->orderByRaw("CASE WHEN {$type} = 'folder' THEN 0 ELSE 1 END")
                ->orderBy($name),
        };

        return $query->orderBy($id);
    }

    /** SQL of the date shown for an item: when its content last changed. */
    protected static function contentDateSql(Builder $query): string
    {
        $model = $query->getModel();

        return 'COALESCE('.$model->qualifyColumn('modified_at').', '.$model->qualifyColumn('created_at').')';
    }

    /** Whether cloudspace_unaccent(text) can be called on this connection. */
    protected static function canUnaccent(ConnectionInterface $connection): bool
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }

        $key = $connection->getName() ?? 'default';

        if (! array_key_exists($key, static::$unaccentAvailable)) {
            $row = $connection->selectOne(
                "select to_regprocedure('cloudspace_unaccent(text)') is not null as available"
            );

            static::$unaccentAvailable[$key] = (bool) ($row->available ?? false);
        }

        return static::$unaccentAvailable[$key];
    }
}
