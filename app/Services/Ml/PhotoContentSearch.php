<?php

namespace App\Services\Ml;

use App\Models\File;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Search photos by what they show ("cane sulla spiaggia"), with the
 * picture vectors of the ML task "clip" (docs/ml.md). Shared by the web
 * pages and the mobile API.
 *
 * state: ok (ids are the matches, best first), off (the service is not
 * configured, the owner switched the task off, or no photo has been
 * analysed yet), unavailable (the service does not answer right now).
 */
class PhotoContentSearch
{
    public const STATE_OK = 'ok';

    public const STATE_OFF = 'off';

    public const STATE_UNAVAILABLE = 'unavailable';

    public const MAX_TEXT = 200;

    /**
     * The row above the file search results shows only clear matches:
     * words that name no picture ("invoice") should show no photo.
     */
    public const QUICK_MIN_SCORE = 0.07;

    /** The vector of a search text is kept this long. */
    private const TEXT_CACHE_SECONDS = 600;

    public function __construct(
        private readonly MlClient $client,
        private readonly MlAnalyzer $analyzer,
        private readonly MlEmbeddings $embeddings,
    ) {}

    /** Whether search by content can be offered to this user. */
    public function enabled(int $userId): bool
    {
        return $this->client->configured()
            && in_array(MlTasks::CLIP, $this->analyzer->enabledTasks($userId), true)
            && $this->embeddings->any($userId);
    }

    /**
     * @return array{state: string, ids: list<string>, scores: list<float>}
     */
    public function search(int $userId, string $text): array
    {
        $text = mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, self::MAX_TEXT);

        if ($text === '' || ! $this->enabled($userId)) {
            return ['state' => self::STATE_OFF, 'ids' => [], 'scores' => []];
        }

        try {
            $query = $this->textVector($text);
            $neutral = $this->textVector(MlEmbeddings::NEUTRAL_TEXT);
        } catch (Throwable) {
            return ['state' => self::STATE_UNAVAILABLE, 'ids' => [], 'scores' => []];
        }

        if ($neutral['model'] !== $query['model']) {
            return ['state' => self::STATE_UNAVAILABLE, 'ids' => [], 'scores' => []];
        }

        $scores = $this->embeddings->search($userId, (string) $query['model'], (array) $query['vector'], (array) $neutral['vector']);

        return [
            'state' => self::STATE_OK,
            'ids' => array_map('strval', array_keys($scores)),
            'scores' => array_values($scores),
        ];
    }

    /** @return array{model: string, vector: list<float>} */
    private function textVector(string $text): array
    {
        return Cache::remember(
            'cloudspace:ml:text:'.sha1(mb_strtolower($text)),
            self::TEXT_CACHE_SECONDS,
            fn (): array => $this->client->embedText($text),
        );
    }

    /**
     * The files of $ids, in that order, with their metadata loaded.
     *
     * @param  list<string>  $ids
     * @return Collection<int, File>
     */
    public function files(int $userId, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $files = File::query()
            ->with('mediaMeta')
            ->where('user_id', $userId)
            ->where('is_trashed', false)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (File $file): string => strtolower((string) $file->id));

        return collect($ids)
            ->map(fn (string $id): ?File => $files->get(strtolower($id)))
            ->filter()
            ->values();
    }
}
