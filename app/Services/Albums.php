<?php

namespace App\Services;

use App\Models\Album;
use App\Models\File;
use App\Support\FileName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Photo albums: named sets of the owner's photos and videos, taken from any
 * folder. An album only references its files; adding, removing or deleting
 * never moves, changes or deletes a file.
 *
 * Shared by the web app (AlbumsController) and the mobile API
 * (Api\V1\AlbumsController); each presents the albums and items in its
 * own shape.
 *
 * Ids that are malformed, someone else's, in the trash, folders or not a
 * photo or video are ignored (and counted), never an error: a selection
 * may mix them freely.
 */
class Albums
{
    /** Most ids one add or remove request may carry. */
    public const MAX_IDS = 5000;

    /** Ids per database statement. */
    private const CHUNK = 500;

    /**
     * Sort key of an album item: the capture date, else the modification
     * date (what the gallery would date it by), else the upload date. Never
     * null, so a keyset cursor can walk it.
     */
    public const SORT_SQL = "COALESCE(files.taken_at, files.modified_at, files.created_at, '1970-01-01 00:00:00')";

    /** Columns an album item (and a cover) is built from. */
    public const ITEM_COLUMNS = [
        'files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.type',
        'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path', 'files.sha256',
        'files.rev', 'files.is_trashed', 'files.trashed_at', 'files.updated_at',
        'files.taken_at', 'files.modified_at', 'files.created_at', 'files.is_starred',
    ];

    /**
     * A new album, with the given photos and videos in it.
     *
     * @param  list<string>  $ids  see requestedIds()
     * @return array{album: Album, added: int, already: int, ignored: int}
     */
    public function create(int $userId, string $name, array $ids): array
    {
        $album = new Album(['name' => $name]);
        $album->user_id = $userId;
        $album->save();

        $result = $ids === []
            ? ['added' => 0, 'already' => 0, 'ignored' => 0]
            : $this->attach($album, $ids);

        return ['album' => $album->refresh(), ...$result];
    }

    /** The account's album with this name, the oldest one, made when there is none. */
    public function named(int $userId, string $name): Album
    {
        return Album::query()->ownedBy($userId)->where('name', $name)->orderBy('created_at')->orderBy('id')->first()
            ?? $this->create($userId, $name, [])['album'];
    }

    /**
     * Rename and/or choose the cover (null or '' for the automatic one).
     * Returns the error code when the request cannot be applied: nothing
     * (neither was sent), invalid_name, invalid_cover; null when done.
     */
    public function update(Album $album, bool $hasName, mixed $name, bool $hasCover, mixed $cover): ?string
    {
        if (! $hasName && ! $hasCover) {
            return 'nothing';
        }

        if ($hasName) {
            $clean = $this->validName($name);

            if ($clean === null) {
                return 'invalid_name';
            }

            $album->name = $clean;
        }

        if ($hasCover) {
            if ($cover === null || $cover === '') {
                $album->cover_file_id = null;
            } elseif (! is_string($cover) || ! Str::isUuid($cover) || ! $this->showsFile($album, strtolower($cover))) {
                return 'invalid_cover';
            } else {
                $album->cover_file_id = strtolower($cover);
            }
        }

        $album->save();

        return null;
    }

    /** The album goes, its photos and videos stay where they are. */
    public function delete(Album $album): void
    {
        DB::transaction(function () use ($album): void {
            // The album first, as attach() does.
            Album::query()->whereKey($album->id)->lockForUpdate()->first();
            DB::table('album_file')->where('album_id', $album->id)->delete();
            $album->delete();
        });
    }

    /**
     * Adds the owner's live photos and videos among $ids. A pair that is
     * already there is left alone (insert-or-ignore, so the unique key is
     * never violated and a PostgreSQL transaction is never aborted).
     *
     * @param  list<string>  $ids  lower-case UUIDs, without duplicates
     * @return array{added: int, already: int, ignored: int}
     *
     * @throws ModelNotFoundException when the album was deleted meanwhile
     */
    public function attach(Album $album, array $ids): array
    {
        $added = 0;
        $eligible = 0;

        DB::transaction(function () use ($album, $ids, &$added, &$eligible): void {
            // Serialises with a concurrent delete of the album; an album
            // that is gone is reported instead of failing on the key.
            $locked = Album::query()->whereKey($album->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(Album::class, [$album->id]);
            }

            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $files = File::query()
                    ->where('files.user_id', $locked->user_id)
                    ->whereIn('files.id', $chunk)
                    ->media()
                    ->notTrashed()
                    ->pluck('files.id');

                if ($files->isEmpty()) {
                    continue;
                }

                $eligible += $files->count();
                $now = Carbon::now();

                $added += DB::table('album_file')->insertOrIgnore(
                    $files->map(fn ($id) => [
                        'album_id' => $locked->id,
                        'file_id' => (string) $id,
                        'added_at' => $now,
                    ])->all(),
                );
            }

            if ($added > 0) {
                $locked->touch();
            }
        });

        return [
            'added' => $added,
            'already' => max(0, $eligible - $added),
            'ignored' => max(0, count($ids) - $eligible),
        ];
    }

    /**
     * Take items out of the album; returns how many were in it. The files
     * themselves are not touched.
     *
     * @param  list<string>  $ids
     */
    public function detach(Album $album, array $ids): int
    {
        $removed = 0;

        DB::transaction(function () use ($album, $ids, &$removed): void {
            Album::query()->whereKey($album->id)->lockForUpdate()->first();

            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $removed += DB::table('album_file')
                    ->where('album_id', $album->id)
                    ->whereIn('file_id', $chunk)
                    ->delete();
            }

            // A cover that left the album is no cover any more.
            if ($album->cover_file_id !== null && in_array(strtolower($album->cover_file_id), $ids, true)) {
                $album->cover_file_id = null;
            }

            if ($removed > 0 || $album->isDirty()) {
                $album->updated_at = Carbon::now();
                $album->save();
            }
        });

        return $removed;
    }

    /**
     * Every album of the owner, most recently changed first, with its
     * number of items (items_count) and its cover.
     *
     * @return list<array{0: Album, 1: File|null}>
     */
    public function summaries(int $userId): array
    {
        $albums = Album::query()
            ->ownedBy($userId)
            ->withCount(['visibleFiles as items_count' => fn (Builder $q) => $q->media()])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $covers = $this->covers($albums);

        return $albums
            ->map(fn (Album $album) => [$album, $covers[$album->id] ?? null])
            ->values()
            ->all();
    }

    /**
     * One album with its count (items_count) and its cover.
     *
     * @return array{0: Album, 1: File|null}
     */
    public function summary(Album $album): array
    {
        $album->loadCount(['visibleFiles as items_count' => fn (Builder $q) => $q->media()]);

        return [$album, $this->covers(collect([$album]))[$album->id] ?? null];
    }

    /**
     * One page of an album, newest first. $after is the position of the
     * last row of the previous page ([sort key, id], see SORT_SQL); the
     * rows carry the sort key as sort_at. Returns one row more than
     * $perPage when there is a next page.
     *
     * @param  array{0: string, 1: string}|null  $after
     * @return Collection<int, File>
     */
    public function page(Album $album, ?array $after, int $perPage, array $columns = self::ITEM_COLUMNS): Collection
    {
        $query = $this->visibleItems()
            ->where('album_file.album_id', $album->id)
            ->where('files.user_id', $album->user_id)
            ->select($columns)
            ->selectRaw(self::SORT_SQL.' as sort_at');

        if ($after !== null) {
            [$date, $id] = $after;

            $query->where(function (Builder $next) use ($date, $id): void {
                $next->whereRaw(self::SORT_SQL.' < ?', [$date])
                    ->orWhere(function (Builder $same) use ($date, $id): void {
                        $same->whereRaw(self::SORT_SQL.' = ?', [$date])
                            ->where('files.id', '<', $id);
                    });
            });
        }

        return $query
            ->orderByRaw(self::SORT_SQL.' desc')
            ->orderByDesc('files.id')
            ->limit($perPage + 1)
            ->get();
    }

    /** Whether a sort key and id read back from a cursor are well formed. */
    public static function validPosition(mixed $date, mixed $id): bool
    {
        return is_string($date) && is_string($id)
            && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}(:?\d{2})?|Z)?$/', $date) === 1
            && Str::isUuid($id);
    }

    /** The trimmed name, or null when it is empty, too long or has control characters. */
    public function validName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        // Runs of white space (tabs, new lines) become one space; invalid
        // UTF-8 makes preg_replace fail and the name empty.
        $name = FileName::normalize(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));

        if ($name === '' || mb_strlen($name) > Album::NAME_MAX || preg_match('/\p{Cc}/u', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * The well-formed ids of a request, lower case and without duplicates;
     * null when $ids is not a list or too long (or empty while required).
     * Entries that are not UUIDs are dropped (they cannot name a file).
     *
     * @return list<string>|null
     */
    public function requestedIds(mixed $ids, bool $required, int $max = self::MAX_IDS): ?array
    {
        if ($ids === null && ! $required) {
            return [];
        }

        if (! is_array($ids) || ! array_is_list($ids) || ($required && $ids === []) || count($ids) > $max) {
            return null;
        }

        $valid = [];

        foreach ($ids as $id) {
            if (is_string($id) && Str::isUuid($id)) {
                $valid[strtolower($id)] = true;
            }
        }

        return array_keys($valid);
    }

    /** Whether the item is a video (otherwise a photo). */
    public static function kind(File $file): string
    {
        return str_starts_with(strtolower((string) $file->mime_type), 'video/') ? 'video' : 'image';
    }

    /**
     * The cover of each album: the chosen one while it is shown in the
     * album (not trashed), else the newest item that has a thumbnail, else
     * the newest item.
     *
     * @param  Collection<int, Album>  $albums
     * @return array<string, File>
     */
    private function covers(Collection $albums): array
    {
        if ($albums->isEmpty()) {
            return [];
        }

        $covers = [];
        $chosen = $albums
            ->filter(fn (Album $album) => $album->cover_file_id !== null)
            ->mapWithKeys(fn (Album $album) => [$album->id => (string) $album->cover_file_id]);

        if ($chosen->isNotEmpty()) {
            $files = $this->visibleItems()
                ->whereIn('album_file.album_id', $chosen->keys()->all())
                ->whereIn('files.id', $chosen->values()->unique()->all())
                ->get([...self::ITEM_COLUMNS, 'album_file.album_id as album_id']);

            foreach ($files as $file) {
                $albumId = (string) $file->getAttribute('album_id');

                if (($chosen[$albumId] ?? null) === (string) $file->id) {
                    $covers[$albumId] = $file;
                }
            }
        }

        $automatic = $albums
            ->filter(fn (Album $album) => ! isset($covers[$album->id]))
            ->pluck('id')
            ->all();

        foreach (array_chunk($automatic, self::CHUNK) as $chunk) {
            // The newest item of every album in one query (window function,
            // PostgreSQL and SQLite alike), preferring items that have a
            // thumbnail so the tile shows a picture whenever it can.
            $ranked = $this->visibleItems()
                ->whereIn('album_file.album_id', $chunk)
                ->select([...self::ITEM_COLUMNS, 'album_file.album_id as album_id'])
                ->selectRaw('row_number() over (partition by album_file.album_id order by '
                    .'case when files.thumb_path is null then 1 else 0 end, '
                    .self::SORT_SQL.' desc, files.id desc) as cover_rank');

            $newest = File::query()
                ->fromSub($ranked->toBase(), 'files')
                ->where('cover_rank', 1)
                ->get();

            foreach ($newest as $file) {
                $covers[(string) $file->getAttribute('album_id')] = $file;
            }
        }

        return $covers;
    }

    /**
     * Album rows joined to the photos and videos they show (outside the
     * trash). Owner checks are implied: only the owner's own files can be
     * added, and a file never changes owner.
     *
     * @return Builder<File>
     */
    private function visibleItems(): Builder
    {
        return File::query()
            ->join('album_file', 'album_file.file_id', '=', 'files.id')
            ->media()
            ->where('files.is_trashed', false);
    }

    /** True when the file is a photo or video the album currently shows. */
    private function showsFile(Album $album, string $fileId): bool
    {
        return $this->visibleItems()
            ->where('album_file.album_id', $album->id)
            ->where('files.id', $fileId)
            ->where('files.user_id', $album->user_id)
            ->exists();
    }
}
