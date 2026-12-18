<?php

namespace App\Services\Duplicates;

use App\Models\FileFingerprint;
use App\Services\Ml\MlEmbeddings;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Groups of a user's live files that hold the same thing without being
 * byte-identical, from their fingerprints (App\Services\Duplicates\Fingerprinter):
 *
 *  - photos: dHash at most IMAGE_DHASH_MAX bits apart and pHash at most
 *    IMAGE_PHASH_MAX bits apart (a resize, a recompression, another format),
 *    confirmed on the 32x32 pictures block by block (IMAGE_BLOCK_MAX), as
 *    photos that differ only in a caption or a detail hash alike;
 *  - videos: lengths within VIDEO_LENGTH_TOLERANCE and nearly every one of
 *    the five frames alike (a re-encode);
 *  - documents: the same normalised text;
 *  - similar: different shots of the same scene (a burst, a retake),
 *    taken within SIMILAR_WINDOW_SECONDS of each other with picture
 *    vectors of the ML task "clip" at least SIMILAR_MIN_COSINE alike. Only
 *    with the optional ML service (docs/ml.md);
 *  - bursts: shots taken in quick succession (each at most
 *    BURST_GAP_SECONDS after the one before, by the same camera when both
 *    say which) that look alike: dHash at most BURST_DHASH_MAX bits apart,
 *    or, when the subject moved, picture vectors of the ML task "clip" at
 *    least BURST_MIN_COSINE alike. Needs no ML service; with it, bursts
 *    with movement are found too.
 *
 * A group lists every member, byte-identical copies included, but a group
 * whose members are all byte-identical is left to the "identical" tier.
 * Groups are cached per user and rebuilt when fingerprints or files change.
 */
class SimilarFinder
{
    public const TIER_IDENTICAL = 'identical';

    public const TIER_PHOTOS = 'photos';

    public const TIER_VIDEOS = 'videos';

    public const TIER_DOCUMENTS = 'documents';

    public const TIER_SIMILAR = 'similar';

    public const TIER_BURSTS = 'bursts';

    public const TIERS = [self::TIER_IDENTICAL, self::TIER_PHOTOS, self::TIER_BURSTS, self::TIER_SIMILAR, self::TIER_VIDEOS, self::TIER_DOCUMENTS];

    /** Tiers of different shots of one scene rather than copies of one picture. */
    public const SHOT_TIERS = [self::TIER_BURSTS, self::TIER_SIMILAR];

    /** A shot more than this after the one before starts a new burst. */
    public const BURST_GAP_SECONDS = 4;

    /** Shots of a burst whose dHash is at most this many bits apart look alike. */
    public const BURST_DHASH_MAX = 20;

    /** Or whose picture vectors are at least this alike (cosine). */
    public const BURST_MIN_COSINE = 0.85;

    /** Each shot is compared with at most this many that follow it. */
    private const BURST_NEIGHBOURS = 3;

    /** Shots further apart in time than this are never "similar shots". */
    public const SIMILAR_WINDOW_SECONDS = 600;

    /** Picture vectors at least this alike (cosine) are the same scene. */
    public const SIMILAR_MIN_COSINE = 0.92;

    /** Each shot is compared with at most this many that follow it. */
    private const SIMILAR_NEIGHBOURS = 30;

    public const IMAGE_DHASH_MAX = 6;

    public const IMAGE_PHASH_MAX = 8;

    public const IMAGE_BLOCK_MAX = 0.15;

    public const VIDEO_FRAME_MAX = 6;

    /** Lengths differ by at most this fraction (and at least 1 s is allowed). */
    public const VIDEO_LENGTH_TOLERANCE = 0.02;

    /**
     * Index buckets with more photos than this are skipped: hashes that many
     * photos share are not telling (a scanned page, a plain background).
     */
    private const BUCKET_MAX = 400;

    /** Index bands of the dHash: four of 16 bits. */
    private const BANDS = 4;

    private const CACHE_SECONDS = 86400;

    public function __construct(
        private readonly MlEmbeddings $embeddings,
        private readonly Dismissals $dismissals,
    ) {}

    /**
     * The groups of a tier, the most space first.
     *
     * bytes: all the members; largest: the largest member; unique: what
     * keeping only the largest frees beyond the byte-identical extra copies
     * (those are counted by the identical tier).
     *
     * @return list<array{ids: list<string>, bytes: int, largest: int, unique: int}>
     */
    public function groups(int $userId, string $tier): array
    {
        if (! in_array($tier, [self::TIER_PHOTOS, self::TIER_BURSTS, self::TIER_SIMILAR, self::TIER_VIDEOS, self::TIER_DOCUMENTS], true)) {
            return [];
        }

        $key = 'cloudspace:duplicates:'.$tier.':'.$userId.':'.$this->stamp($userId);
        $groups = Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($userId, $tier));

        // Shots the owner chose to keep as they are stay out of sight.
        if (in_array($tier, self::SHOT_TIERS, true)) {
            $dismissed = $this->dismissals->signatures($userId, $tier);

            if ($dismissed !== []) {
                $groups = array_values(array_filter(
                    $groups,
                    fn (array $group): bool => ! isset($dismissed[Dismissals::signature($group['ids'])]),
                ));
            }
        }

        return $groups;
    }

    /**
     * Which group of the tier each file is in.
     *
     * @return array<string, int> file id => group index
     */
    public function membership(int $userId, string $tier): array
    {
        $map = [];

        foreach ($this->groups($userId, $tier) as $index => $group) {
            foreach ($group['ids'] as $id) {
                $map[strtolower($id)] = $index;
            }
        }

        return $map;
    }

    /**
     * Changes whenever a fingerprint or one of the user's files changes,
     * so cached groups are never older than the data.
     */
    private function stamp(int $userId): string
    {
        $prints = DB::table('file_fingerprints')
            ->where('user_id', $userId)
            ->selectRaw('count(*) as n, max(computed_at) as last')
            ->first();

        $files = DB::table('files')
            ->where('user_id', $userId)
            ->selectRaw('count(*) as n, max(updated_at) as last')
            ->first();

        $vectors = DB::table('ml_embeddings')
            ->where('user_id', $userId)
            ->selectRaw('count(*) as n, max(created_at) as last')
            ->first();

        return md5(implode('|', [
            $prints->n ?? 0, $prints->last ?? '', $files->n ?? 0, $files->last ?? '',
            $vectors->n ?? 0, $vectors->last ?? '',
        ]));
    }

    /** @return list<array{ids: list<string>, bytes: int, largest: int, unique: int}> */
    private function build(int $userId, string $tier): array
    {
        $kind = match ($tier) {
            self::TIER_PHOTOS => FileFingerprint::KIND_IMAGE,
            self::TIER_VIDEOS => FileFingerprint::KIND_VIDEO,
            default => FileFingerprint::KIND_DOCUMENT,
        };

        $rows = match ($tier) {
            self::TIER_SIMILAR => $this->shotRows($userId),
            self::TIER_BURSTS => $this->burstRows($userId),
            default => $this->rows($userId, $kind)->get()->all(),
        };

        $clusters = match ($tier) {
            self::TIER_PHOTOS => $this->photoClusters($rows),
            self::TIER_SIMILAR => $this->shotClusters($rows),
            self::TIER_BURSTS => $this->burstClusters($userId, $rows),
            self::TIER_VIDEOS => $this->videoClusters($rows),
            default => $this->documentClusters($rows),
        };

        $groups = [];

        foreach ($clusters as $members) {
            $hashes = [];
            $bytes = 0;
            $largest = 0;

            foreach ($members as $row) {
                // A file without a checksum counts as different content.
                $hashes[$row->sha256 !== null ? strtolower((string) $row->sha256).':'.$row->size : 'id:'.$row->file_id] = (int) $row->size;
                $bytes += (int) $row->size;
                $largest = max($largest, (int) $row->size);
            }

            if (count($members) < 2 || count($hashes) < 2) {
                continue;
            }

            $ids = array_map(fn (object $row): string => (string) $row->file_id, $members);
            sort($ids);

            $groups[] = ['ids' => $ids, 'bytes' => $bytes, 'largest' => $largest, 'unique' => array_sum($hashes) - $largest];
        }

        usort($groups, fn (array $a, array $b): int => [$b['bytes'] - $b['largest'], $a['ids'][0]] <=> [$a['bytes'] - $a['largest'], $b['ids'][0]]);

        return $groups;
    }

    /** Fresh fingerprints of the user's live files of one kind. */
    private function rows(int $userId, string $kind): QueryBuilder
    {
        $query = DB::table('file_fingerprints')
            ->join('files', 'files.id', '=', 'file_fingerprints.file_id')
            ->where('file_fingerprints.user_id', $userId)
            ->where('file_fingerprints.kind', $kind)
            ->whereNull('file_fingerprints.error')
            ->whereColumn('file_fingerprints.source_path', 'files.disk_path')
            ->where('files.user_id', $userId)
            ->where('files.type', 'file')
            ->where('files.is_trashed', false)
            ->select([
                'file_fingerprints.file_id', 'file_fingerprints.dhash', 'file_fingerprints.phash',
                'file_fingerprints.frames', 'file_fingerprints.duration', 'file_fingerprints.text_hash',
                'files.sha256', 'files.size',
            ]);

        return match ($kind) {
            FileFingerprint::KIND_IMAGE => $query->whereNotNull('file_fingerprints.dhash')->whereNotNull('file_fingerprints.phash')->whereNotNull('file_fingerprints.pixels'),
            FileFingerprint::KIND_VIDEO => $query->whereNotNull('file_fingerprints.frames')->orderBy('file_fingerprints.duration'),
            default => $query->whereNotNull('file_fingerprints.text_hash'),
        };
    }

    /**
     * Photos whose hashes are within the thresholds, joined transitively.
     * Candidates come from a multi-index on the dHash: four 16-bit bands,
     * each looked up as is and with every single bit flipped, so any pair
     * up to 7 bits apart shares a probed bucket.
     *
     * @param  list<object>  $rows
     * @return list<list<object>>
     */
    private function photoClusters(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn (object $row): bool => ! PerceptualHash::isFlat((string) $row->dhash)));
        $bands = [];
        $index = [];

        foreach ($rows as $i => $row) {
            for ($b = 0; $b < self::BANDS; $b++) {
                $value = hexdec(substr((string) $row->dhash, $b * 4, 4));
                $bands[$i][$b] = $value;
                $index[$b][$value][] = $i;
            }
        }

        $parent = range(0, max(0, count($rows) - 1));
        $candidates = [];

        foreach ($rows as $i => $row) {
            $checked = [];

            for ($b = 0; $b < self::BANDS; $b++) {
                $value = $bands[$i][$b];

                for ($flip = -1; $flip < 16; $flip++) {
                    $probe = $flip < 0 ? $value : $value ^ (1 << $flip);
                    $bucket = $index[$b][$probe] ?? [];

                    if (count($bucket) > self::BUCKET_MAX) {
                        continue;
                    }

                    foreach ($bucket as $j) {
                        if ($j <= $i || isset($checked[$j])) {
                            continue;
                        }

                        $checked[$j] = true;
                        $other = $rows[$j];

                        if (
                            PerceptualHash::distance((string) $row->dhash, (string) $other->dhash) <= self::IMAGE_DHASH_MAX
                            && PerceptualHash::distance((string) $row->phash, (string) $other->phash) <= self::IMAGE_PHASH_MAX
                        ) {
                            $candidates[] = [$i, $j];
                        }
                    }
                }
            }
        }

        // The pictures are read only for the candidates: they are larger
        // than everything else in the row.
        if ($candidates === []) {
            return [];
        }

        $pixels = [];
        $ids = [];

        foreach ($candidates as [$i, $j]) {
            $ids[(string) $rows[$i]->file_id] = true;
            $ids[(string) $rows[$j]->file_id] = true;
        }

        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            foreach (DB::table('file_fingerprints')->whereIn('file_id', $chunk)->pluck('pixels', 'file_id') as $id => $value) {
                $pixels[strtolower((string) $id)] = base64_decode((string) $value, true) ?: '';
            }
        }

        foreach ($candidates as [$i, $j]) {
            $a = $pixels[strtolower((string) $rows[$i]->file_id)] ?? '';
            $b = $pixels[strtolower((string) $rows[$j]->file_id)] ?? '';

            if ($a !== '' && $b !== '' && PerceptualHash::blockDifference($a, $b) <= self::IMAGE_BLOCK_MAX) {
                $this->union($parent, $i, $j);
            }
        }

        return $this->collect($rows, $parent);
    }

    /**
     * Videos of about the same length whose frames are alike.
     *
     * @param  list<object>  $rows  ordered by length
     * @return list<list<object>>
     */
    private function videoClusters(array $rows): array
    {
        $frames = array_map(fn (object $row): array => (array) json_decode((string) $row->frames, true), $rows);
        $parent = range(0, max(0, count($rows) - 1));
        $count = count($rows);

        for ($i = 0; $i < $count; $i++) {
            $length = (float) $rows[$i]->duration;
            $tolerance = max(1.0, $length * self::VIDEO_LENGTH_TOLERANCE);

            for ($j = $i + 1; $j < $count && (float) $rows[$j]->duration - $length <= $tolerance; $j++) {
                if ($this->framesMatch($frames[$i], $frames[$j])) {
                    $this->union($parent, $i, $j);
                }
            }
        }

        return $this->collect($rows, $parent);
    }

    /**
     * @param  array<int, string|null>  $a
     * @param  array<int, string|null>  $b
     */
    private function framesMatch(array $a, array $b): bool
    {
        $compared = 0;
        $alike = 0;

        foreach ($a as $k => $hash) {
            $other = $b[$k] ?? null;

            if (! is_string($hash) || ! is_string($other) || PerceptualHash::isFlat($hash) || PerceptualHash::isFlat($other)) {
                continue;
            }

            $compared++;

            if (PerceptualHash::distance($hash, $other) <= self::VIDEO_FRAME_MAX) {
                $alike++;
            }
        }

        return $compared >= 3 && $alike >= max(3, $compared - 1);
    }

    /**
     * Photos with a current picture vector, in the order they were taken.
     *
     * @return list<object>
     */
    private function shotRows(int $userId): array
    {
        $rows = $this->embeddings->rows($userId)
            ->whereNotNull('files.taken_at')
            ->orderBy('files.taken_at')
            ->orderBy('files.id')
            ->select(['ml_embeddings.file_id', 'ml_embeddings.model', 'ml_embeddings.vector', 'files.taken_at', 'files.sha256', 'files.size'])
            ->get()
            ->all();

        foreach ($rows as $row) {
            $row->at = strtotime((string) $row->taken_at) ?: 0;
            $row->vector = MlEmbeddings::unpack((string) $row->vector);
        }

        return $rows;
    }

    /**
     * Shots close in time whose picture vectors are alike, joined
     * transitively.
     *
     * @param  list<object>  $rows  in the order they were taken
     * @return list<list<object>>
     */
    private function shotClusters(array $rows): array
    {
        $parent = range(0, max(0, count($rows) - 1));
        $count = count($rows);

        for ($i = 0; $i < $count; $i++) {
            $limit = min($count, $i + 1 + self::SIMILAR_NEIGHBOURS);

            for ($j = $i + 1; $j < $limit && $rows[$j]->at - $rows[$i]->at <= self::SIMILAR_WINDOW_SECONDS; $j++) {
                if ($rows[$i]->model === $rows[$j]->model
                    && MlEmbeddings::dot($rows[$i]->vector, $rows[$j]->vector) >= self::SIMILAR_MIN_COSINE) {
                    $this->union($parent, $i, $j);
                }
            }
        }

        return $this->collect($rows, $parent);
    }

    /**
     * Photos with a fresh fingerprint and a capture time, in the order they
     * were taken (the name breaks ties: shots of one second keep their
     * camera numbering).
     *
     * @return list<object>
     */
    private function burstRows(int $userId): array
    {
        $rows = $this->rows($userId, FileFingerprint::KIND_IMAGE)
            ->leftJoin('media_metadata', 'media_metadata.file_id', '=', 'files.id')
            ->whereNotNull('files.taken_at')
            ->reorder()
            ->orderBy('files.taken_at')
            ->orderBy('files.name')
            ->orderBy('files.id')
            ->addSelect(['files.taken_at', 'media_metadata.camera_model'])
            ->get()
            ->all();

        foreach ($rows as $row) {
            $row->at = strtotime((string) $row->taken_at) ?: 0;
        }

        return $rows;
    }

    /**
     * Shots in quick succession that look alike, joined transitively.
     *
     * @param  list<object>  $rows  in the order they were taken
     * @return list<list<object>>
     */
    private function burstClusters(int $userId, array $rows): array
    {
        $parent = range(0, max(0, count($rows) - 1));
        $count = count($rows);
        $unsure = [];

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count && $j <= $i + self::BURST_NEIGHBOURS; $j++) {
                // The chain breaks at the first long pause.
                if ($rows[$j]->at - $rows[$j - 1]->at > self::BURST_GAP_SECONDS) {
                    break;
                }

                $a = $rows[$i];
                $b = $rows[$j];

                if ($a->camera_model !== null && $b->camera_model !== null && $a->camera_model !== $b->camera_model) {
                    continue;
                }

                $flat = PerceptualHash::isFlat((string) $a->dhash) || PerceptualHash::isFlat((string) $b->dhash);

                if (! $flat && PerceptualHash::distance((string) $a->dhash, (string) $b->dhash) <= self::BURST_DHASH_MAX) {
                    $this->union($parent, $i, $j);
                } else {
                    $unsure[] = [$i, $j];
                }
            }
        }

        // The subject moved: the picture vectors, when there are any, tell.
        if ($unsure !== []) {
            $ids = [];

            foreach ($unsure as [$i, $j]) {
                $ids[(string) $rows[$i]->file_id] = true;
                $ids[(string) $rows[$j]->file_id] = true;
            }

            $vectors = [];

            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                foreach ($this->embeddings->rows($userId)->whereIn('ml_embeddings.file_id', $chunk)->get(['ml_embeddings.file_id', 'ml_embeddings.model', 'ml_embeddings.vector']) as $row) {
                    $vectors[strtolower((string) $row->file_id)] = [(string) $row->model, MlEmbeddings::unpack((string) $row->vector)];
                }
            }

            foreach ($unsure as [$i, $j]) {
                $a = $vectors[strtolower((string) $rows[$i]->file_id)] ?? null;
                $b = $vectors[strtolower((string) $rows[$j]->file_id)] ?? null;

                if ($a !== null && $b !== null && $a[0] === $b[0] && MlEmbeddings::dot($a[1], $b[1]) >= self::BURST_MIN_COSINE) {
                    $this->union($parent, $i, $j);
                }
            }
        }

        return $this->collect($rows, $parent);
    }

    /**
     * @param  list<object>  $rows
     * @return list<list<object>>
     */
    private function documentClusters(array $rows): array
    {
        $byText = [];

        foreach ($rows as $row) {
            $byText[(string) $row->text_hash][] = $row;
        }

        return array_values(array_filter($byText, fn (array $members): bool => count($members) > 1));
    }

    /** @param  array<int, int>  $parent */
    private function union(array &$parent, int $a, int $b): void
    {
        $ra = $this->find($parent, $a);
        $rb = $this->find($parent, $b);

        if ($ra !== $rb) {
            $parent[max($ra, $rb)] = min($ra, $rb);
        }
    }

    /** @param  array<int, int>  $parent */
    private function find(array &$parent, int $i): int
    {
        while ($parent[$i] !== $i) {
            $parent[$i] = $parent[$parent[$i]];
            $i = $parent[$i];
        }

        return $i;
    }

    /**
     * @param  list<object>  $rows
     * @param  array<int, int>  $parent
     * @return list<list<object>>
     */
    private function collect(array $rows, array $parent): array
    {
        $clusters = [];

        foreach ($rows as $i => $row) {
            $clusters[$this->find($parent, $i)][] = $row;
        }

        return array_values(array_filter($clusters, fn (array $members): bool => count($members) > 1));
    }
}
