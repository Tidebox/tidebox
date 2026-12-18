<?php

namespace App\Services;

use App\Models\File;
use App\Services\Ml\MlTexts;
use App\Services\Sharing\FileAccess;
use App\Support\FileKind;
use App\Support\FileName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The search over a user's live items, shared by the web page
 * (Files\SearchController) and the mobile API (Api\V1\SearchController).
 *
 * Parameters:
 *   q        words that must all appear in the name (case- and, on
 *            PostgreSQL, accent-insensitive), at most 200 characters and
 *            6 words; each word may instead appear in the text the ML task
 *            "ocr" read in a picture, while the owner keeps that task on
 *   type     folder, image, video, audio, pdf, document, archive, text
 *   date     today, week (7 days), month (30 days), year (365 days)
 *   from/to  content date range, YYYY-MM-DD, both inclusive
 *   size     small (< 1 MB), medium (1-100 MB), large (100 MB-1 GB), huge (>= 1 GB)
 *   starred  true for starred items only
 *   sort     name (default, folders first), newest, oldest, largest
 *   page     1-based page (web only)
 */
class FileSearch
{
    public const MAX_QUERY_LENGTH = 200;

    public const MAX_TERMS = 6;

    /** Highest page served; deeper offsets are refused as invalid. */
    public const MAX_PAGE = 10_000;

    public const SORTS = ['name', 'newest', 'oldest', 'largest'];

    public function __construct(private readonly MlTexts $texts) {}

    public const DATES = ['today', 'week', 'month', 'year'];

    private const MIB = 1024 * 1024;

    /** size bucket => [at least, less than] bytes */
    public const SIZES = [
        'small' => [null, self::MIB],
        'medium' => [self::MIB, 100 * self::MIB],
        'large' => [100 * self::MIB, 1024 * self::MIB],
        'huge' => [1024 * self::MIB, null],
    ];

    /** The parameters read; others are left alone. */
    public const PARAMS = ['q', 'type', 'date', 'from', 'to', 'size', 'starred', 'sort', 'page'];

    /**
     * The search parameters, normalised, and the names of those whose value
     * was unusable. The web drops those (lenient); the API refuses them
     * ($strict: a ValidationException naming each one).
     *
     * @param  array<string, mixed>  $input  the query string
     * @return array{0: array{q: string, type: ?string, date: ?string, from: ?string, to: ?string, size: ?string, starred: bool, sort: ?string, page: int}, 1: list<string>}
     *
     * @throws ValidationException in strict mode
     */
    public function readParams(array $input, bool $strict = false): array
    {
        $invalid = [];
        $raw = [];

        foreach (self::PARAMS as $name) {
            $value = $input[$name] ?? null;

            if ($value === null) {
                $raw[$name] = null;

                continue;
            }

            if (! is_string($value)) {
                $invalid[] = $name;
                $raw[$name] = null;

                continue;
            }

            $raw[$name] = trim($value);
        }

        $choice = function (string $name, array $allowed) use (&$raw, &$invalid): ?string {
            $value = $raw[$name];

            if ($value === null || $value === '') {
                return null;
            }

            if (! in_array($value, $allowed, true)) {
                $invalid[] = $name;

                return null;
            }

            return $value;
        };

        $date = function (string $name) use (&$raw, &$invalid): ?string {
            $value = $raw[$name];

            if ($value === null || $value === '') {
                return null;
            }

            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                ? CarbonImmutable::createFromFormat('!Y-m-d', $value)
                : null;

            if ($parsed === null || $parsed->format('Y-m-d') !== $value) {
                $invalid[] = $name;

                return null;
            }

            return $value;
        };

        // Long pasted text is cut rather than refused; NFC so that a
        // decomposed "è" (macOS input) matches the stored names.
        $q = FileName::normalize((string) ($raw['q'] ?? ''));
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));

        if (mb_strlen($q, 'UTF-8') > self::MAX_QUERY_LENGTH) {
            $q = rtrim(mb_substr($q, 0, self::MAX_QUERY_LENGTH, 'UTF-8'));
        }

        $from = $date('from');
        $to = $date('to');

        // A reversed range means the same days.
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $starred = false;

        if ($raw['starred'] !== null && $raw['starred'] !== '') {
            $flag = filter_var($raw['starred'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($flag === null) {
                $invalid[] = 'starred';
            } else {
                $starred = $flag;
            }
        }

        $page = 1;

        if ($raw['page'] !== null && $raw['page'] !== '') {
            $number = filter_var($raw['page'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => self::MAX_PAGE],
            ]);

            if ($number === false) {
                $invalid[] = 'page';
            } else {
                $page = $number;
            }
        }

        $params = [
            'q' => $q,
            'type' => $choice('type', FileKind::all()),
            'date' => $choice('date', self::DATES),
            'from' => $from,
            'to' => $to,
            'size' => $choice('size', array_keys(self::SIZES)),
            'starred' => $starred,
            'sort' => $choice('sort', self::SORTS),
            'page' => $page,
        ];

        $invalid = array_values(array_unique($invalid));

        if ($strict && $invalid !== []) {
            throw ValidationException::withMessages(array_combine(
                $invalid,
                array_map(fn (string $name) => "The {$name} value is not one this search accepts.", $invalid),
            ));
        }

        return [$params, $invalid];
    }

    /**
     * Whether the parameters narrow the search beyond the query words.
     *
     * @param  array{type: ?string, date: ?string, from: ?string, to: ?string, size: ?string, starred: bool}  $params
     */
    public function hasFilter(array $params): bool
    {
        return $params['type'] !== null
            || $params['date'] !== null
            || $params['from'] !== null
            || $params['to'] !== null
            || $params['size'] !== null
            || $params['starred'];
    }

    /**
     * The search query over the user's live items, ordered by $sort (every
     * order ends with the id, so pages never overlap or skip rows). Active
     * public links are counted as shares_count. $filesOnly leaves folders out.
     *
     * With $withShared (the web app, and the mobile API's search with
     * shared=1 under people_sharing) the items
     * inside trees other accounts shared with the user are searched as
     * well, by name only (the text the ML service read in the owner's
     * pictures stays the owner's); the caller checks and annotates them
     * (FileAccess) and hides what is the owner's business.
     *
     * @param  array{q: string, type: ?string, date: ?string, from: ?string, to: ?string, size: ?string, starred: bool}  $params
     * @return Builder<File>
     */
    public function query(int $userId, array $params, string $sort, bool $filesOnly = false, bool $withShared = false): Builder
    {
        $terms = $this->terms($params['q']);
        [$sharedSql, $sharedBindings] = FileAccess::sharedTreeSql($userId);
        $id = (new File)->qualifyColumn('id');

        $textual = $terms !== [] && $this->texts->searchable($userId);
        $own = fn (Builder $q) => $q
            ->where('user_id', $userId)
            ->when(
                $textual,
                fn (Builder $match) => $match->nameOrTextContainsAll($terms),
                fn (Builder $match) => $match->nameContainsAll($terms),
            );

        $query = File::query()
            ->when(
                $withShared,
                fn (Builder $q) => $q->where(fn (Builder $scope) => $scope
                    ->where($own)
                    ->orWhere(fn (Builder $shared) => $shared
                        ->whereRaw("{$id} IN ({$sharedSql})", $sharedBindings)
                        ->nameContainsAll($terms))),
                fn (Builder $q) => $q->where($own),
            )
            ->notTrashed()
            ->withCount(['shares as shares_count' => fn (Builder $shares) => $shares->active()]);

        if ($filesOnly) {
            $query->where('type', 'file');
        }

        if ($params['type'] !== null) {
            $query->ofKind($params['type']);
        }

        if ($params['date'] !== null) {
            $now = CarbonImmutable::now();

            $query->contentDateBetween(match ($params['date']) {
                'today' => $now->startOfDay(),
                'week' => $now->subDays(7),
                'month' => $now->subDays(30),
                default => $now->subDays(365),
            }, null);
        }

        if ($params['from'] !== null || $params['to'] !== null) {
            $query->contentDateBetween(
                $params['from'] === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $params['from']),
                $params['to'] === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $params['to'])?->addDay(),
            );
        }

        if ($params['size'] !== null) {
            [$min, $max] = self::SIZES[$params['size']];
            $query->sizeBetween($min, $max);
        }

        if ($params['starred']) {
            $query->starred();
        }

        return $query->searchOrder($sort);
    }

    /**
     * The words of the query: split on whitespace, duplicates removed, at
     * most MAX_TERMS (the rest is ignored).
     *
     * @return list<string>
     */
    public function terms(string $q): array
    {
        if ($q === '') {
            return [];
        }

        $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $unique = [];

        foreach ($words as $word) {
            $unique[mb_strtolower($word, 'UTF-8')] = $word;
        }

        return array_slice(array_values($unique), 0, self::MAX_TERMS);
    }

    /** The search with no parameter at all: the defaults. */
    public static function emptyParams(): array
    {
        return ['q' => '', 'type' => null, 'date' => null, 'from' => null, 'to' => null, 'size' => null, 'starred' => false, 'sort' => null, 'page' => 1];
    }
}
