<?php

namespace App\Services\Ml;

use App\Models\File;
use App\Models\MlFace;
use App\Models\MlPerson;
use App\Models\MlSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Faces of the ML task "faces" and the people they are grouped into
 * (docs/ml.md, People in the Photos page).
 *
 * Grouping happens as photos are analysed, one face at a time: a face
 * joins the person whose average face (the direction of the sum of its
 * vectors) is closest, when the cosine reaches JOIN_SIMILARITY, else it
 * starts a new person. Vectors are SFace's 128 numbers, L2-normalised.
 * People with fewer than MIN_PHOTOS photos and no name are not listed
 * (strangers in the background of one photo).
 *
 * The owner corrects the result: names, merges two people, moves faces
 * to another person or to a new one (split), hides a person. A face
 * placed by the owner is "manual": grouping never moves it again. Hidden
 * people keep their faces, so the same stranger does not come back as a
 * new person.
 */
class MlFaces
{
    /**
     * Cosine between a face and a person's average face for the face to
     * join that person. SFace's own threshold for "same person" between
     * two single faces is 0.363; an average of several faces is closer to
     * every face of that person than another single face is, so the
     * threshold is higher here to keep look-alikes apart. 0.5 was picked
     * on a real library: lower values mixed different people in one group,
     * which is harder to undo (face by face) than one person split in two
     * groups (a single merge).
     */
    public const JOIN_SIMILARITY = 0.5;

    /** Faces blurrier than this (variance of the Laplacian) are kept but not grouped. */
    public const MIN_SHARPNESS = 25.0;

    /** Faces smaller than this (shorter side, pixels of the picture analysed) are not grouped. */
    public const MIN_SIZE = 48;

    /** People without a name are listed from this many photos. */
    public const MIN_PHOTOS = 3;

    /** The Faces tab of a person shows at most this many faces. */
    public const FACES_LIMIT = 600;

    public const NAME_MAX = 120;

    private const VERSION_KEY = 'cloudspace:ml:people:version:';

    /**
     * Average faces of each user's people, for grouping during a scan:
     * [userId => ['version' => int, 'people' => [personId => unit vector]]].
     *
     * @var array<int, array{version: int, people: array<int, list<float>>}>
     */
    private array $centroids = [];

    /**
     * Whether the People pages are shown: the owner has the task switched
     * on. Switched off, the faces and people stay but are not shown, so
     * switching it on again needs no new analysis.
     */
    public function shown(int $userId): bool
    {
        $chosen = MlSetting::query()->where('user_id', $userId)->first()?->tasks;

        return in_array(MlTasks::FACES, MlTasks::enabled($chosen), true);
    }

    /**
     * Keeps the faces the service found in a photo, replacing the ones of
     * its previous content, and groups them.
     *
     * @param  array<string, mixed>  $result  the "faces" result: {model, faces: [{box, score, sharpness, vector, crop}]}
     */
    public function store(File $file, array $result, int $width, int $height): void
    {
        $userId = (int) $file->user_id;
        $model = mb_substr((string) ($result['model'] ?? ''), 0, 128);

        DB::transaction(function () use ($file, $result, $width, $height, $userId, $model): void {
            $this->dropFaces(MlFace::query()->where('file_id', $file->id)->get());

            foreach ((array) ($result['faces'] ?? []) as $found) {
                if (! is_array($found)) {
                    continue;
                }

                $box = array_map('intval', array_slice(array_values((array) ($found['box'] ?? [])), 0, 4));
                $vector = array_map('floatval', array_values((array) ($found['vector'] ?? [])));

                if (count($box) !== 4 || $vector === []) {
                    continue;
                }

                $crop = is_string($found['crop'] ?? null) && base64_decode($found['crop'], true) !== false ? $found['crop'] : null;

                $face = MlFace::query()->create([
                    'file_id' => $file->id,
                    'user_id' => $userId,
                    'person_id' => null,
                    'manual' => false,
                    'box_x' => max(0, $box[0]),
                    'box_y' => max(0, $box[1]),
                    'box_w' => max(0, $box[2]),
                    'box_h' => max(0, $box[3]),
                    'picture_w' => max(0, $width),
                    'picture_h' => max(0, $height),
                    'score' => (float) ($found['score'] ?? 0),
                    'sharpness' => (float) ($found['sharpness'] ?? 0),
                    'model' => $model,
                    'vector' => self::pack($vector),
                    'crop' => $crop,
                    'created_at' => now(),
                ]);

                if (self::groupable($face)) {
                    $this->group($face, self::normalise($vector));
                }
            }

            $this->tidy($userId);
        });
    }

    /**
     * Forgets every face (task "analyse again"). People without a name
     * and not hidden go with them; named and hidden people stay, with
     * their average face, so the new faces find them again.
     */
    public function forget(int $userId): int
    {
        return DB::transaction(function () use ($userId): int {
            $count = MlFace::query()->where('user_id', $userId)->delete();
            MlPerson::query()->where('user_id', $userId)->whereNull('name')->where('hidden', false)->delete();
            MlPerson::query()->where('user_id', $userId)->update(['cover_face_id' => null]);
            $this->changed($userId);

            return $count;
        });
    }

    /**
     * The people of a user, for the People page: id, name, hidden, photos,
     * faces, the face that shows them. Named people first, then by photos.
     *
     * @return list<array{id: int, name: ?string, hidden: bool, photos: int, faces: int, cover_face_id: ?int}>
     */
    public function people(int $userId): array
    {
        $stats = [];

        foreach ($this->liveFaces($userId)->whereNotNull('ml_faces.person_id')
            ->select(['ml_faces.id', 'ml_faces.person_id', 'ml_faces.file_id', 'ml_faces.score', 'ml_faces.box_w', 'ml_faces.box_h', 'ml_faces.sharpness'])
            ->cursor() as $row) {
            $id = (int) $row->person_id;
            $stats[$id] ??= ['faces' => 0, 'files' => [], 'best' => null, 'best_quality' => -1.0, 'ids' => []];
            $stats[$id]['faces']++;
            $stats[$id]['files'][(string) $row->file_id] = true;
            $stats[$id]['ids'][(int) $row->id] = true;
            $quality = self::quality((float) $row->score, (int) $row->box_w, (int) $row->box_h, (float) $row->sharpness);

            if ($quality > $stats[$id]['best_quality']) {
                $stats[$id]['best_quality'] = $quality;
                $stats[$id]['best'] = (int) $row->id;
            }
        }

        if ($stats === []) {
            return [];
        }

        $people = [];

        foreach (MlPerson::query()->where('user_id', $userId)->whereIn('id', array_keys($stats))->get(['id', 'name', 'hidden', 'cover_face_id']) as $person) {
            $s = $stats[$person->id];
            $photos = count($s['files']);

            if ($person->name === null && $photos < self::MIN_PHOTOS) {
                continue;
            }

            $people[] = [
                'id' => (int) $person->id,
                'name' => $person->name,
                'hidden' => (bool) $person->hidden,
                'photos' => $photos,
                'faces' => $s['faces'],
                'cover_face_id' => $person->cover_face_id !== null && isset($s['ids'][(int) $person->cover_face_id])
                    ? (int) $person->cover_face_id
                    : $s['best'],
            ];
        }

        usort($people, fn (array $a, array $b): int => [$a['name'] === null, -$a['photos'], $a['id']] <=> [$b['name'] === null, -$b['photos'], $b['id']]);

        return $people;
    }

    /**
     * One person with its counts and cover, or null when it is not the
     * user's or has no face left.
     *
     * @return array{id: int, name: ?string, hidden: bool, photos: int, faces: int, cover_face_id: ?int, from: ?string, to: ?string}|null
     */
    public function person(int $userId, int $personId): ?array
    {
        $person = MlPerson::query()->where('user_id', $userId)->find($personId);

        if ($person === null) {
            return null;
        }

        $faces = $this->liveFaces($userId)->where('ml_faces.person_id', $personId)
            ->get(['ml_faces.id', 'ml_faces.file_id', 'ml_faces.score', 'ml_faces.box_w', 'ml_faces.box_h', 'ml_faces.sharpness', 'files.taken_at']);

        if ($faces->isEmpty()) {
            return null;
        }

        $best = $faces->sortByDesc(fn (object $f): float => self::quality((float) $f->score, (int) $f->box_w, (int) $f->box_h, (float) $f->sharpness))->first();
        $dates = $faces->pluck('taken_at')->filter()->map(fn ($d): string => substr((string) $d, 0, 10))->sort()->values();

        return [
            'id' => (int) $person->id,
            'name' => $person->name,
            'hidden' => (bool) $person->hidden,
            'photos' => $faces->pluck('file_id')->unique()->count(),
            'faces' => $faces->count(),
            'cover_face_id' => $person->cover_face_id !== null && $faces->contains('id', (int) $person->cover_face_id)
                ? (int) $person->cover_face_id
                : (int) $best->id,
            'from' => $dates->first(),
            'to' => $dates->last(),
        ];
    }

    /**
     * The faces of a person, best first, for its Faces tab.
     *
     * @return list<array{id: int, file_id: string}>
     */
    public function faces(int $userId, int $personId): array
    {
        return $this->liveFaces($userId)->where('ml_faces.person_id', $personId)
            ->orderByDesc('ml_faces.score')
            ->orderBy('ml_faces.id')
            ->limit(self::FACES_LIMIT)
            ->get(['ml_faces.id', 'ml_faces.file_id'])
            ->map(fn (object $f): array => ['id' => (int) $f->id, 'file_id' => strtolower((string) $f->file_id)])
            ->all();
    }

    /**
     * The photos of a person (a gallery query, ordered by the caller).
     *
     * @return Builder<File>
     */
    public function photos(int $userId, int $personId): Builder
    {
        return File::query()
            ->where('files.user_id', $userId)
            ->where('files.type', 'file')
            ->notTrashed()
            ->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('ml_faces')
                ->whereColumn('ml_faces.file_id', 'files.id')
                ->where('ml_faces.person_id', $personId));
    }

    /** The small picture of a face (WebP bytes), when it is the user's. */
    public function crop(int $userId, int $faceId): ?string
    {
        $crop = MlFace::query()->where('user_id', $userId)->whereKey($faceId)->value('crop');
        $bytes = is_string($crop) ? base64_decode($crop, true) : false;

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /** A valid name, or null to remove it; false when it is too long. */
    public static function validName(mixed $name): string|false|null
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        if ($name === '') {
            return null;
        }

        return mb_strlen($name) > self::NAME_MAX ? false : $name;
    }

    public function rename(MlPerson $person, ?string $name): void
    {
        $person->forceFill(['name' => $name])->save();
    }

    public function hide(MlPerson $person, bool $hidden): void
    {
        $person->forceFill(['hidden' => $hidden])->save();
    }

    /**
     * Hides or shows several people of a user at once; returns how many.
     *
     * @param  list<int>  $people
     */
    public function hideMany(int $userId, array $people, bool $hidden): int
    {
        return MlPerson::query()->where('user_id', $userId)
            ->whereIn('id', $people)
            ->update(['hidden' => $hidden]);
    }

    /** Sets the face that shows the person; false when it is not one of its faces. */
    public function setCover(MlPerson $person, int $faceId): bool
    {
        if (! MlFace::query()->whereKey($faceId)->where('person_id', $person->id)->exists()) {
            return false;
        }

        $person->forceFill(['cover_face_id' => $faceId])->save();

        return true;
    }

    /**
     * Merges people into one: their faces join $target. The target keeps
     * its name, or takes the first name among the others when it has
     * none. Returns the target.
     *
     * @param  list<int>  $others
     */
    public function merge(int $userId, int $target, array $others): MlPerson
    {
        return DB::transaction(function () use ($userId, $target, $others): MlPerson {
            $into = MlPerson::query()->where('user_id', $userId)->lockForUpdate()->findOrFail($target);
            $sources = MlPerson::query()->where('user_id', $userId)
                ->whereIn('id', array_values(array_diff($others, [$target])))
                ->lockForUpdate()
                ->get();

            $sum = self::unpack((string) $into->vector_sum);

            foreach ($sources as $source) {
                $sum = self::add($sum, self::unpack((string) $source->vector_sum));
                $into->name ??= $source->name;
            }

            MlFace::query()->whereIn('person_id', $sources->pluck('id'))->update(['person_id' => $into->id]);
            MlPerson::query()->whereIn('id', $sources->pluck('id'))->delete();
            $into->vector_sum = $sum === [] ? null : self::pack($sum);
            $into->save();
            $this->changed($userId);

            return $into;
        });
    }

    /**
     * Moves faces to a person, or to a new person when $target is null
     * (a split: "this is not her"). The faces become manual: grouping
     * leaves them there. People left without faces and without a name go.
     * Returns the person the faces went to.
     *
     * @param  list<int>  $faceIds
     */
    public function move(int $userId, array $faceIds, ?int $target): ?MlPerson
    {
        return DB::transaction(function () use ($userId, $faceIds, $target): ?MlPerson {
            $faces = MlFace::query()->where('user_id', $userId)->whereIn('id', $faceIds)->get();

            if ($faces->isEmpty()) {
                return null;
            }

            $into = $target === null
                ? MlPerson::query()->create(['user_id' => $userId])
                : MlPerson::query()->where('user_id', $userId)->lockForUpdate()->findOrFail($target);

            $this->dropFromPeople($faces->where('person_id', '!==', null)->where('person_id', '!=', $into->id));
            $sum = self::unpack((string) $into->vector_sum);

            foreach ($faces as $face) {
                if ($face->person_id !== $into->id) {
                    $sum = self::add($sum, self::unpack($face->vector));
                }
            }

            MlFace::query()->whereIn('id', $faces->pluck('id'))->update(['person_id' => $into->id, 'manual' => true]);
            $into->vector_sum = $sum === [] ? null : self::pack($sum);
            $into->save();
            $this->tidy($userId);
            $this->changed($userId);

            return $into;
        });
    }

    /** The user's faces on live photos (not trashed). */
    private function liveFaces(int $userId): QueryBuilder
    {
        return DB::table('ml_faces')
            ->join('files', 'files.id', '=', 'ml_faces.file_id')
            ->where('ml_faces.user_id', $userId)
            ->where('files.user_id', $userId)
            ->where('files.is_trashed', false);
    }

    private static function groupable(MlFace $face): bool
    {
        return min($face->box_w, $face->box_h) >= self::MIN_SIZE && $face->sharpness >= self::MIN_SHARPNESS;
    }

    /** How good a face is as the picture of a person: large, sure and sharp first. */
    private static function quality(float $score, int $width, int $height, float $sharpness): float
    {
        return $score * min($width, $height) * min(1.0, $sharpness / 200);
    }

    /** Puts a new face with the closest person, or starts a new one. */
    private function group(MlFace $face, array $unit): void
    {
        $userId = (int) $face->user_id;
        $people = $this->centroids($userId);
        $best = null;
        $bestScore = -1.0;

        foreach ($people as $personId => $centroid) {
            $score = MlEmbeddings::dot($unit, $centroid);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $personId;
            }
        }

        $person = $best !== null && $bestScore >= self::JOIN_SIMILARITY
            ? MlPerson::query()->where('user_id', $userId)->find($best)
            : null;

        if ($person === null) {
            $person = MlPerson::query()->create(['user_id' => $userId]);
        }

        $sum = self::add(self::unpack((string) $person->vector_sum), $unit);
        $person->vector_sum = self::pack($sum);
        $person->save();
        $face->forceFill(['person_id' => $person->id])->save();
        $this->centroids[$userId]['people'][(int) $person->id] = self::normalise($sum);
    }

    /**
     * Average faces of a user's people, reloaded when the owner changed
     * them (merge, move) since they were read.
     *
     * @return array<int, list<float>>
     */
    private function centroids(int $userId): array
    {
        $version = (int) Cache::get(self::VERSION_KEY.$userId, 0);

        if (($this->centroids[$userId]['version'] ?? null) !== $version) {
            $people = [];

            foreach (MlPerson::query()->where('user_id', $userId)->whereNotNull('vector_sum')->select(['id', 'vector_sum'])->cursor() as $person) {
                $sum = self::unpack((string) $person->vector_sum);

                if ($sum !== []) {
                    $people[(int) $person->id] = self::normalise($sum);
                }
            }

            $this->centroids[$userId] = ['version' => $version, 'people' => $people];
        }

        return $this->centroids[$userId]['people'];
    }

    /** The owner changed people: scans reload their average faces. */
    private function changed(int $userId): void
    {
        $key = self::VERSION_KEY.$userId;
        Cache::forever($key, (int) Cache::get($key, 0) + 1);
        unset($this->centroids[$userId]);
    }

    /**
     * Deletes faces (the photo's content changed), taking them out of
     * their people's average faces first.
     *
     * @param  Collection<int, MlFace>  $faces
     */
    private function dropFaces($faces): void
    {
        if ($faces->isEmpty()) {
            return;
        }

        $this->dropFromPeople($faces->whereNotNull('person_id'));
        MlFace::query()->whereIn('id', $faces->pluck('id'))->delete();
    }

    /**
     * Takes faces out of the average face of the people they belong to.
     *
     * @param  Collection<int, MlFace>  $faces
     */
    private function dropFromPeople($faces): void
    {
        foreach ($faces->groupBy('person_id') as $personId => $group) {
            $person = MlPerson::query()->lockForUpdate()->find((int) $personId);

            if ($person === null) {
                continue;
            }

            $sum = self::unpack((string) $person->vector_sum);

            foreach ($group as $face) {
                $sum = self::add($sum, self::unpack($face->vector), -1.0);
            }

            $person->vector_sum = $sum === [] ? null : self::pack($sum);
            $person->save();

            if (isset($this->centroids[(int) $person->user_id]['people'][(int) $person->id])) {
                $this->centroids[(int) $person->user_id]['people'][(int) $person->id] = self::normalise($sum);
            }
        }
    }

    /** People with no face, no name and not hidden are gone; covers that left are reset. */
    private function tidy(int $userId): void
    {
        $empty = MlPerson::query()->where('user_id', $userId)
            ->whereNull('name')
            ->where('hidden', false)
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('ml_faces')->whereColumn('ml_faces.person_id', 'ml_people.id'))
            ->pluck('id');

        if ($empty->isNotEmpty()) {
            MlPerson::query()->whereIn('id', $empty)->delete();

            foreach ($empty as $id) {
                unset($this->centroids[$userId]['people'][(int) $id]);
            }
        }

        MlPerson::query()->where('user_id', $userId)
            ->whereNotNull('cover_face_id')
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('ml_faces')
                ->whereColumn('ml_faces.id', 'ml_people.cover_face_id')
                ->whereColumn('ml_faces.person_id', 'ml_people.id'))
            ->update(['cover_face_id' => null]);
    }

    /** @param  list<float>  $vector */
    private static function pack(array $vector): string
    {
        return base64_encode(pack('g*', ...$vector));
    }

    /** @return list<float> */
    private static function unpack(string $encoded): array
    {
        return $encoded === '' ? [] : MlEmbeddings::unpack($encoded);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float>
     */
    private static function add(array $a, array $b, float $sign = 1.0): array
    {
        if ($a === []) {
            return array_map(fn (float $x): float => $sign * $x, $b);
        }

        $n = max(count($a), count($b));
        $out = [];

        for ($i = 0; $i < $n; $i++) {
            $out[] = ($a[$i] ?? 0.0) + $sign * ($b[$i] ?? 0.0);
        }

        return $out;
    }

    /**
     * @param  list<float>  $vector
     * @return list<float>
     */
    private static function normalise(array $vector): array
    {
        $norm = sqrt(array_sum(array_map(fn (float $x): float => $x * $x, $vector)));

        return $norm > 0 ? array_map(fn (float $x): float => $x / $norm, $vector) : $vector;
    }
}
