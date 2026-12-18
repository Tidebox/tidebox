<?php

namespace App\Services\Ml;

use App\Models\File;
use App\Models\MlEmbedding;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Picture vectors of the ML task "clip" and what they are used for:
 * search by content (a text vector against every photo) and similar
 * shots (photo against photo).
 *
 * Vectors are L2-normalised float32, stored base64-encoded, so a cosine
 * is a dot product. The scan is done in PHP: for a personal library (tens
 * of thousands of photos) it takes well under a second, and it works the
 * same on PostgreSQL and sqlite, with no database extension.
 */
class MlEmbeddings
{
    /**
     * A photo matches a search text when it is at least this much closer
     * to the text than to a neutral text ("una foto", NEUTRAL_TEXT). Raw
     * cosines of this model sit around 0.15 to 0.25 for matches and
     * non-matches alike (a nonsense word scores like "dog"); the margin over
     * the neutral text is what tells them apart. Measured on a real
     * library of 368 photos, 2026-12-12.
     */
    public const SEARCH_MIN_SCORE = 0.06;

    /** Photos further below the best match than this are left out. */
    public const SEARCH_SPREAD = 0.06;

    /** The neutral text whose cosine is subtracted from every score. */
    public const NEUTRAL_TEXT = 'una foto';

    /** At most this many photos answer a search. */
    public const SEARCH_LIMIT = 500;

    public function store(File $file, string $model, array $vector): void
    {
        $floats = array_map('floatval', array_values($vector));

        if ($floats === []) {
            throw new \InvalidArgumentException('Empty vector.');
        }

        MlEmbedding::query()->updateOrCreate(
            ['file_id' => $file->id],
            [
                'user_id' => $file->user_id,
                'model' => mb_substr($model, 0, 128),
                'vector' => base64_encode(pack('g*', ...$floats)),
                'created_at' => now(),
            ],
        );
    }

    public function forget(int $userId): int
    {
        return MlEmbedding::query()->where('user_id', $userId)->delete();
    }

    /** @return list<float> */
    public static function unpack(string $encoded): array
    {
        $values = unpack('g*', (string) base64_decode($encoded, true));

        return $values === false ? [] : array_values($values);
    }

    /** @param  list<float>  $a  @param  list<float>  $b */
    public static function dot(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        $sum = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $sum += $a[$i] * $b[$i];
        }

        return $sum;
    }

    /**
     * Current vectors of the user's live photos: the vector belongs to the
     * content the file has now (its analysis is done on the same blob).
     */
    public function rows(int $userId, ?string $model = null): QueryBuilder
    {
        return DB::table('ml_embeddings')
            ->join('files', 'files.id', '=', 'ml_embeddings.file_id')
            ->join('ml_analyses', function ($join) {
                $join->on('ml_analyses.file_id', '=', 'ml_embeddings.file_id')
                    ->where('ml_analyses.task', '=', MlTasks::CLIP)
                    ->whereColumn('ml_analyses.source_path', 'files.disk_path');
            })
            ->where('ml_embeddings.user_id', $userId)
            ->where('files.user_id', $userId)
            ->where('files.is_trashed', false)
            ->when($model !== null, fn (QueryBuilder $q) => $q->where('ml_embeddings.model', $model));
    }

    /**
     * Photos matching a text vector, best first: file id => score, the
     * cosine to the text minus the cosine to the neutral text.
     *
     * @param  list<float>  $query
     * @param  list<float>  $neutral
     * @return array<string, float>
     */
    public function search(int $userId, string $model, array $query, array $neutral): array
    {
        $scores = [];

        // dot(q, p) - dot(n, p) = dot(q - n, p): one product per photo.
        $direction = array_map(fn (float $q, float $n): float => $q - $n, $query, array_pad($neutral, count($query), 0.0));

        foreach ($this->rows($userId, $model)->select(['ml_embeddings.file_id', 'ml_embeddings.vector'])->cursor() as $row) {
            $score = self::dot($direction, self::unpack((string) $row->vector));

            if ($score >= self::SEARCH_MIN_SCORE) {
                $scores[(string) $row->file_id] = $score;
            }
        }

        if ($scores === []) {
            return [];
        }

        arsort($scores);
        $floor = reset($scores) - self::SEARCH_SPREAD;

        return array_slice(array_filter($scores, fn (float $s): bool => $s >= $floor), 0, self::SEARCH_LIMIT, true);
    }

    /** Number of photos with a current vector. */
    public function count(int $userId): int
    {
        return $this->rows($userId)->count();
    }

    /** Whether the owner has any usable vector (stops at the first row). */
    public function any(int $userId): bool
    {
        return $this->rows($userId)->exists();
    }
}
