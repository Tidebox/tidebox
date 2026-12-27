<?php

namespace App\Services\Import;

use App\Models\Import;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Support\BulkUpdate;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Makes sense of an export of iCloud Photos. Its lists (ICloudPhotos) are
 * written down as they are read, a row for each photo they name; then the
 * photos are found by their names.
 *
 * Names are all there is, and they are not unique: a phone begins again at
 * IMG_0001. A list is about the photos in its own folder of its own archive,
 * where a name mostly is; what the export itself shows to be otherwise is
 * looked at across all of it. When several photos may be meant, a photo gets
 * what is the same for all of them, which often is nothing: one with the
 * date of another is worse than one without.
 *
 * Photos end up in a folder for each year; what no list speaks of stays
 * where it is in the export, and so does every list that was not made full
 * use of.
 */
final class ICloudLibrary extends ExportLibrary
{
    /** Rows of lists have positions in their archive after those of all its entries. */
    public const ROWS = 1_000_000_000;

    /**
     * Rows of all lists together. A small archive can hold a lot of text,
     * so there may be some for each photo in the export (it is in several
     * albums), and as many as the lists of a large library have when only
     * one of its parts is here.
     */
    private const ROWS_MAX = 2_000_000;

    private const ROWS_ANYWAY = 200_000;

    private const ROWS_EACH = 20;

    /** Rows of a list read between two commits. */
    private const AT_ONCE = 1000;

    /** Entries that are looked at together. */
    private const TOGETHER = 5000;

    /** What the facts of a photo look like that is hidden, or may be. */
    private const HIDDEN = '%"archived"%';

    private const TRASHED = '%"trashed"%';

    /** What a photo gets that may be a hidden one, and of which nothing else is known. */
    private const MAYBE_HIDDEN = ['info_id' => null, 'inherited' => false, 'mark' => ImportEntry::ARCHIVED];

    private const PHOTO = ['id', 'archive_id', 'folder_id', 'name', 'crc32', 'size', 'info_key', 'info_id', 'mark', 'state'];

    private ?int $rows = null;

    private ?int $rowsMax = null;

    /** Whether lists with details are about photos elsewhere, once it was found out. */
    private ?bool $across = null;

    public function __construct(private readonly AlbumNames $names) {}

    public function of(Import $import, Closure $commit, Closure $beat): static
    {
        $this->rows = $this->rowsMax = $this->across = null;

        return parent::of($import, $commit, $beat);
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /**
     * Write down what a list says, a part at a time: nobody can stop the
     * import, or work on another, while a long one is written in one go.
     * False when $enough said so before the end; how far it came is kept
     * with the entry, and the next call goes on from there.
     *
     * @param  resource  $stream
     * @param  array{type: string, delimiter: string, columns: array<string, int>, width: int, more: bool, rest: int}  $list  from ICloudPhotos::open()
     * @param  Closure(Closure(): void, bool): void  $commit  the second argument: whether that is the end of the list
     * @param  Closure(): bool  $enough
     *
     * @throws ArchiveException when it is more than any library; see forget()
     */
    public function keep(ImportEntry $file, $stream, array $list, Closure $commit, Closure $enough): bool
    {
        if ($list['type'] === ICloudPhotos::MEMORY) {
            $commit(fn () => $file->update(['state' => ImportEntry::USED, 'mark' => ImportEntry::MEMORY]), true);

            return true;
        }

        $this->rows ??= $this->information()->where('position', '>', self::ROWS)->count();
        $this->rowsMax ??= min(self::ROWS_MAX, self::ROWS_ANYWAY + self::ROWS_EACH * $this->files()->where('media', true)->count());
        $position = max(self::ROWS, (int) ImportEntry::query()->where('archive_id', $file->archive_id)->max('position'));
        $details = $list['type'] === ICloudPhotos::DETAILS;
        $folder = $details ? $file->folder_id : null;
        $at = (int) ($file->facts['at'] ?? $list['rest']);
        $read = (int) ($file->facts['read'] ?? 0);
        $rows = [];

        $write = function (bool $end) use ($commit, $file, $list, $details, &$folder, &$at, &$read, &$rows): void {
            $commit(function () use ($end, $file, $list, $details, &$folder, $at, $read, $rows): void {
                $folder ??= $details ? null : $this->albumFolder($file);

                foreach (array_chunk($rows, 100) as $some) {
                    ImportEntry::query()->insert(array_map(static fn (array $row): array => [...$row, 'folder_id' => $folder], $some));
                }

                $file->update($end
                    ? ['state' => ImportEntry::READ, 'mark' => $list['more'] ? ImportEntry::UNSURE : null, 'facts' => null]
                    : ['facts' => ['at' => $at, 'read' => $read]]);
            }, $end);
            $rows = [];
        };

        foreach (ICloudPhotos::rows($stream, ['rest' => $at] + $list) as $at => $said) {
            // Those that say nothing count too: a small archive can hold millions of them.
            if (++$read > self::ROWS_MAX || ($said !== null && ++$this->rows > $this->rowsMax)) {
                throw new ArchiveException(ArchiveException::TOO_MANY, 'The lists have more rows than any library.');
            }

            if ($said !== null) {
                $rows[] = [
                    'import_id' => $this->import->id, 'archive_id' => $file->archive_id, 'position' => ++$position, 'kind' => ImportEntry::INFO,
                    'path' => $file->path, 'name' => mb_substr($said['name'], 0, 255), 'info_key' => ICloudPhotos::key($said['name']),
                    'header_offset' => 0, 'method' => 0, 'packed_size' => 0, 'size' => 0, 'crc32' => 0,
                    'state' => ImportEntry::READ,
                    'facts' => $details ? json_encode($said['facts'], JSON_THROW_ON_ERROR) : null,
                    'mark' => $said['unclear'] ? ImportEntry::UNSURE : null,
                ];
            }

            if ($read % self::AT_ONCE === 0) {
                $write(false);

                if ($enough()) {
                    return false;
                }
            }
        }

        $write(true);

        return true;
    }

    /** Take back what was written of a list that is not made use of, inside the caller's transaction. */
    public function forget(ImportEntry $file): void
    {
        ImportEntry::query()->where('archive_id', $file->archive_id)->where('position', '>', self::ROWS)->where('path', $file->path)->delete();
        $this->rows = null;
    }

    /**
     * Drop the rows of all lists, inside the caller's transaction, once the
     * photos have what they say or nobody will ask any more. A photo without
     * a date then has no information, as in the other exports.
     */
    public static function clear(Import $import): void
    {
        self::undated($import->entries()->getQuery()->where('kind', ImportEntry::FILE)->whereNotNull('info_id'))->update(['info_id' => null]);
        self::rowsOfLists()->where('import_id', $import->id)->delete();
    }

    /** @return Builder<ImportEntry> what lists said, of any import */
    public static function rowsOfLists(): Builder
    {
        return ImportEntry::query()->where('position', '>', self::ROWS);
    }

    /** The parts of an export may each have a list for the same album. */
    private function albumFolder(ImportEntry $file): int
    {
        $hash = sha1($file->path);
        ImportFolder::query()->insertOrIgnore([
            'import_id' => $this->import->id, 'path' => $file->path, 'path_hash' => $hash,
            'kind' => ImportFolder::ALBUM, 'title' => (string) preg_replace('/\.csv\z/i', '', $file->name),
        ]);

        return (int) ImportFolder::query()->where('import_id', $this->import->id)->where('path_hash', $hash)->value('id');
    }

    // ── Arranging ───────────────────────────────────────────────────────────

    public function giveUp(): void
    {
        ($this->commit)(function (): void {
            $this->information()->where('position', '>', self::ROWS)->delete();
            $this->information()->update(['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING, 'mark' => null]);
            $this->entries()->whereNotNull('folder_id')->update(['folder_id' => null, 'info_key' => null]);
            ImportFolder::query()->where('import_id', $this->import->id)->delete();
        });
    }

    protected function steps(): array
    {
        return [
            $this->nameFolders(...),
            $this->match(...),
            $this->matchOthers(...),
            $this->place(...),
            $this->fillAlbums(...),
            $this->conclude(...),
        ];
    }

    private function nameFolders(): void
    {
        ($this->commit)(function (): void {
            $folders = ImportFolder::query()->where('import_id', $this->import->id);
            (clone $folders)->whereNull('kind')->update(['kind' => ImportFolder::PLAIN]);
            BulkUpdate::rows('import_folders', $this->names->for((clone $folders)->where('kind', ImportFolder::ALBUM)->get(['id', 'path', 'title'])));
        });
    }

    /** Find the photos that the lists with details are about. */
    private function match(): void
    {
        $listed = $this->listedPlaces();
        $trash = $this->trash();
        $across = $this->detailsAreAcross($listed, $trash);

        foreach ($this->namesIn($this->details()) as $keys) {
            ($this->beat)();

            // So many namesakes tell nothing, but that one of them is hidden.
            if (count($keys) === 1 && $this->details()->whereIn('info_key', $keys)->count() > self::TOGETHER) {
                ($this->commit)(function () use ($keys): void {
                    if ($this->details()->whereIn('info_key', $keys)->where('facts', 'like', self::HIDDEN)->exists()) {
                        $this->photos()->whereIn('info_key', $keys)->update(['mark' => ImportEntry::ARCHIVED]);
                    }

                    $this->details()->whereIn('info_key', $keys)->update(['state' => ImportEntry::USED, 'mark' => ImportEntry::UNSURE]);
                });

                continue;
            }

            $rows = self::known($this->details()->whereIn('info_key', $keys))->groupBy('info_key');
            $photos = $this->photos()->whereIn('info_key', $keys)->orderBy('id')->select(self::PHOTO)->toBase()->get()->groupBy('info_key');
            $pairs = $read = [];

            foreach ($rows as $key => $its) {
                [$about, $kept, $deleted, $others] = [[], [], [], false];

                foreach ($photos[$key] ?? [] as $photo) {
                    if (isset($trash[$photo->folder_id])) {
                        $deleted[$photo->archive_id] = true;
                    } else {
                        $kept[self::placeOf($photo)][] = $photo;
                        $others = $others || ! isset($listed[self::placeOf($photo)]);
                    }
                }

                foreach ($its as $row) {
                    // What is said of a photo in the folder of the deleted ones is not about the one that was kept.
                    if (isset($trash[$row->folder_id]) || (($across ? $deleted !== [] : isset($deleted[$row->archive_id])) && isset($row->known['trashed']))) {
                        $read[$row->id] = self::used($row, ImportEntry::TRASHED);
                    } else {
                        $about[self::placeOf($row)][] = $row;
                    }
                }

                if ($across && $others) {
                    $this->tell(array_merge(...array_values($about)), array_merge(...array_values($kept)), $pairs, $read);
                } else {
                    foreach ($about as $place => $rowsHere) {
                        $this->tellByName($rowsHere, $kept[$place] ?? [], $pairs, $read);
                    }
                }
            }

            $this->write($pairs, $read);
        }
    }

    /**
     * Names in one folder that differ in capital letters only are different
     * photos. A list may write them otherwise than the archive, though.
     *
     * @param  list<stdClass>  $rows
     * @param  list<stdClass>  $photos
     * @param  array<int, array<string, mixed>>  $pairs
     * @param  array<int, array<string, mixed>>  $read
     */
    private function tellByName(array $rows, array $photos, array &$pairs, array &$read): void
    {
        $photosBy = $rowsBy = [];

        foreach ($photos as $photo) {
            $photosBy[$photo->name][] = $photo;
        }

        foreach ($rows as $row) {
            $rowsBy[isset($photosBy[$row->name]) ? $row->name : ''][] = $row;
        }

        foreach ($photosBy as $name => $its) {
            if (isset($rowsBy[$name])) {
                $this->tell($rowsBy[$name], $its, $pairs, $read);
                unset($photosBy[$name]);
            }
        }

        $this->tell($rowsBy[''] ?? [], array_merge(...array_values($photosBy)), $pairs, $read);
    }

    /**
     * Give photos what these rows say, one of which is about each of them.
     * When only some say that it is hidden, each may be.
     *
     * @param  list<stdClass>  $rows
     * @param  list<stdClass>  $photos
     * @param  array<int, array<string, mixed>>  $pairs  photo => what it gets
     * @param  array<int, array<string, mixed>>  $read  row => what becomes of it
     * @param  array<int, true>  $held  rows that photos have already: they keep what they say
     */
    private function tell(array $rows, array $photos, array &$pairs, array &$read, array &$held = []): void
    {
        if ($rows === [] || $photos === []) {
            return;
        }

        $facts = $rows[0]->known;
        $clear = true;
        $hidden = false;

        foreach ($rows as $row) {
            $clear = $clear && self::same($row->known, $rows[0]->known);
            $hidden = $hidden || isset($row->known['archived']);
            $facts = array_intersect_assoc($facts, $row->known);
        }

        if ($hidden) {
            $facts['archived'] ??= ICloudPhotos::MAYBE;
        }

        // Fewer rows than photos: one has none, and nobody knows which.
        $enough = count(array_unique(array_map(self::content(...), $photos))) <= count($rows);
        $teller = $enough
            ? Arr::first($rows, static fn (stdClass $row): bool => self::same($row->known, $facts)) ?? Arr::first($rows, static fn (stdClass $row): bool => ! isset($held[$row->id]))
            : null;

        // Each of the rows is about another photo.
        if ($enough && $teller === null) {
            return;
        }

        foreach ($rows as $row) {
            $read[$row->id] = self::used($row, $clear && $enough ? null : ImportEntry::UNSURE);
        }

        if ($teller !== null) {
            $teller->known = $facts;
            $teller->facts = $read[$teller->id]['facts'] = json_encode($facts, JSON_THROW_ON_ERROR);
            $held[$teller->id] = true;
        }

        foreach ($teller !== null || $hidden ? $photos : [] as $photo) {
            $pairs[$photo->id] = ['info_id' => $teller?->id, 'inherited' => false, 'mark' => $teller === null ? ImportEntry::ARCHIVED : null];
        }
    }

    /** Photos that no list names, but one they were made from. */
    private function matchOthers(): void
    {
        $listed = $this->listedPlaces();
        $across = $this->detailsAreAcross($listed, $this->trash());

        $this->photos()->whereNull('info_id')->whereNull('mark')->select(self::PHOTO)->toBase()->chunkById(200, function (Collection $photos) use ($listed, $across): void {
            ($this->beat)();
            $numbered = $photos->filter(static fn (stdClass $photo): bool => ICloudPhotos::withoutNumber($photo->name) !== null);

            // No list next to it: then those that are elsewhere may be about it, as in match().
            foreach ($numbered->partition(static fn (stdClass $photo): bool => ! $across || isset($listed[self::placeOf($photo)])) as $elsewhere => $some) {
                $this->matchNumbered($some->all(), $elsewhere === 1);
            }
        });

        $this->photos()->whereNull('info_id')->whereNull('mark')->select(self::PHOTO)->toBase()->chunkById(200, function (Collection $photos): void {
            ($this->beat)();
            $this->matchMade($photos->all());
        });
    }

    /**
     * Those that got a number because their name was taken: the list has it
     * more than once.
     *
     * @param  array<stdClass>  $photos
     * @param  bool  $elsewhere  whether the lists are anywhere, and not next to them
     */
    private function matchNumbered(array $photos, bool $elsewhere): void
    {
        $by = [];

        foreach ($photos as $photo) {
            $by[ICloudPhotos::key((string) ICloudPhotos::withoutNumber($photo->name))][] = $photo;
        }

        $rows = fn (array $keys): Builder => $this->details()->whereIn('info_key', $keys)
            ->when(! $elsewhere, fn (Builder $query) => $query->whereIn('archive_id', array_unique(array_column($photos, 'archive_id'))))
            ->where(fn (Builder $query) => $query->whereNull('mark')->orWhere('mark', '!=', ImportEntry::TRASHED));

        foreach (self::together(self::counted($rows(array_keys($by)))) as [$keys, $many]) {
            $pairs = $read = [];

            if ($many) {
                // As in match().
                if ($rows($keys)->where('facts', 'like', self::HIDDEN)->exists()) {
                    $pairs = array_fill_keys(array_column($by[$keys[0]], 'id'), self::MAYBE_HIDDEN);
                }
            } else {
                $this->tellNumbered(self::known($rows($keys)), array_intersect_key($by, array_flip($keys)), $elsewhere, $pairs, $read);
            }

            $this->write($pairs, $read);
        }
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @param  array<string, list<stdClass>>  $photos  by the key of the name without the number
     * @param  array<int, array<string, mixed>>  $pairs
     * @param  array<int, array<string, mixed>>  $read
     */
    private function tellNumbered(Collection $rows, array $photos, bool $elsewhere, array &$pairs, array &$read): void
    {
        $held = [];

        foreach ($rows->pluck('id')->chunk(self::PAGE) as $ids) {
            $held += $this->informed($ids)->distinct()->pluck('info_id', 'info_id')->map(static fn (): bool => true)->all();
        }

        $of = $rows->groupBy(static fn (stdClass $row): string => ($elsewhere ? '' : self::placeOf($row)).'/'.$row->info_key);

        foreach ($photos as $key => $its) {
            foreach ($its as $photo) {
                $rowsHere = ($of[($elsewhere ? '' : self::placeOf($photo)).'/'.$key] ?? collect())->values();
                $exact = $rowsHere->where('name', ICloudPhotos::withoutNumber($photo->name))->values();
                $rowsHere = ($exact->isEmpty() ? $rowsHere : $exact)->all();

                if (count($rowsHere) > 1) {
                    $this->tell($rowsHere, [$photo], $pairs, $read, $held);
                } elseif ($rowsHere !== [] && ! isset($held[$rowsHere[0]->id]) && isset($rowsHere[0]->known['archived'])) {
                    // Nothing has the name itself: it may be this one.
                    $pairs[$photo->id] = self::MAYBE_HIDDEN;
                }
            }
        }
    }

    /**
     * The video of a live photo, the original of an edited one: they get
     * what is known about the picture next to them. It may be in another
     * part of the export. There the name may be that of any other, so all
     * that counts is whether it is hidden.
     *
     * @param  list<stdClass>  $photos
     */
    private function matchMade(array $photos): void
    {
        $keys = $of = $elsewhere = $pairs = [];

        foreach ($photos as $photo) {
            $keys[$photo->id] = array_map(ICloudPhotos::key(...), ICloudPhotos::madeFrom($photo->name));
        }

        foreach (array_chunk(array_values(array_unique(array_merge(...array_values($keys)))), self::PAGE) as $some) {
            // Only those a list spoke of: what became of the others here would depend on which came first.
            $pictures = fn (): Builder => $this->photos()->whereIn('info_key', $some)->where('inherited', false)
                ->where(fn (Builder $query) => $query->whereNotNull('info_id')->orWhere('mark', ImportEntry::ARCHIVED));
            $here = $pictures()->whereIn('archive_id', array_unique(array_column($photos, 'archive_id')))->select(self::PHOTO)->toBase()->get();
            $facts = $this->factsOf($here);

            foreach ($here as $picture) {
                $its = $facts[(int) $picture->info_id] ?? null;
                $of[self::placeOf($picture).'/'.$picture->info_key][] = [$picture->info_id, $its, isset($its['archived']) || $picture->mark === ImportEntry::ARCHIVED];
            }

            $elsewhere += array_fill_keys($pictures()->where(fn (Builder $query) => $query->where('mark', ImportEntry::ARCHIVED)
                ->orWhereExists(fn (QueryBuilder $known) => self::factsLike($known, self::HIDDEN)))->distinct()->pluck('info_key')->all(), true);
        }

        foreach ($photos as $photo) {
            $its = array_merge(...array_map(static fn (string $key): array => $of[self::placeOf($photo).'/'.$key] ?? [], $keys[$photo->id]));
            [$information, $facts] = $its[0] ?? [null, null];

            if ($information !== null && count(array_unique(array_map(static fn (array $picture): string => (string) json_encode($picture[1]), $its))) === 1) {
                $pairs[$photo->id] = ['info_id' => $information, 'inherited' => true, 'mark' => null];
            } elseif ($its === [] ? array_intersect_key($elsewhere, array_flip($keys[$photo->id])) !== [] : in_array(true, array_column($its, 2), true)) {
                $pairs[$photo->id] = ['inherited' => true] + self::MAYBE_HIDDEN;
            }
        }

        $this->write($pairs, []);
    }

    /** Give every photo its place in the folders of the years, its date, and say which were hidden or deleted. */
    private function place(): void
    {
        $listed = $this->listedPlaces();
        $trash = $this->trash();
        $paths = ImportFolder::query()->where('import_id', $this->import->id)->where('kind', ImportFolder::PLAIN)->pluck('path', 'id');

        $this->files()->whereNotNull('info_key')->select([...self::PHOTO, 'path', 'media'])->toBase()
            ->chunkById(self::PAGE, function (Collection $photos) use ($listed, $trash, $paths): void {
                ($this->beat)();
                $facts = $this->factsOf($photos);
                $dated = $undated = [];

                foreach ($photos as $photo) {
                    $its = $facts[(int) $photo->info_id] ?? [];
                    $taken = $its['taken'] ?? null;
                    $path = $photo->path;

                    if ($photo->info_id !== null || ($photo->media && isset($listed[self::placeOf($photo)]))) {
                        $year = $taken === null ? '' : Carbon::createFromTimestamp($taken, (string) config('tidebox.media_timezone'))->format('Y').'/';
                        $path = ICloudPhotos::root($paths[$photo->folder_id].'/').'/'.$year.$photo->name;
                    }

                    $values = ['path' => $path, 'mark' => match (true) {
                        isset($its['trashed']) || ($photo->media && isset($trash[$photo->folder_id])) => ImportEntry::TRASHED,
                        // One without information was marked when it was looked for.
                        isset($its['archived']) || ($photo->info_id === null && $photo->mark === ImportEntry::ARCHIVED) => ImportEntry::ARCHIVED,
                        default => null,
                    }];

                    // The archive has the date of the export, not of the photo.
                    $date = self::fileDate($taken);

                    if ($date === null) {
                        $undated[$photo->id] = $values;
                    } else {
                        $dated[$photo->id] = [...$values, 'modified_at' => $date];
                    }
                }

                ($this->commit)(function () use ($dated, $undated): void {
                    BulkUpdate::rows('import_entries', $dated);
                    BulkUpdate::rows('import_entries', $undated);
                });
            });
    }

    /** Point every row of an album to its photo. */
    private function fillAlbums(): void
    {
        $across = $this->albumsAreAcross();

        foreach ($this->namesIn($this->inAlbums()) as $keys) {
            ($this->beat)();
            $photos = $this->photos()->whereIn('info_key', $keys)->orderBy('id')->select(self::PHOTO)->toBase()->get();
            $numbered = $this->numbered($photos);
            $photos = $photos->groupBy('info_key');
            $chosen = [];

            // A name may be in any number of albums.
            $this->inAlbums()->whereIn('info_key', $keys)->select(['id', 'archive_id', 'name', 'info_key'])->toBase()
                ->chunkById(self::PAGE, function (Collection $rows) use ($across, $photos, $numbered, &$chosen): void {
                    ($this->beat)();
                    $values = [];

                    foreach ($rows as $row) {
                        $id = $chosen[($across ? '' : $row->archive_id)."/{$row->name}/{$row->info_key}"]
                            ??= self::meant($row, ($photos[$row->info_key] ?? collect())->all(), $across, $numbered) ?? 0;
                        $values[$row->id] = ['info_id' => $id ?: null, 'state' => ImportEntry::USED, 'mark' => $id ? null : ImportEntry::UNSURE];
                    }

                    ($this->commit)(fn () => BulkUpdate::rows('import_entries', $values));
                });
        }
    }

    /**
     * The photo that a name in an album means, or null when it may be one of
     * several. Of the same photo in two places the one that is imported.
     *
     * @param  array<stdClass>  $photos  with the name
     * @param  array<int, array<string, array<string, true>>>  $numbered
     */
    private static function meant(stdClass $row, array $photos, bool $across, array $numbered): ?int
    {
        // Where each part has its own lists, a namesake in another part is another photo.
        if (! $across) {
            $photos = array_filter($photos, static fn (stdClass $photo): bool => $photo->archive_id === $row->archive_id);
        }

        foreach ([
            static fn (stdClass $photo): bool => $photo->mark !== ImportEntry::TRASHED,
            static fn (stdClass $photo): bool => $photo->name === $row->name,
        ] as $likely) {
            $photos = array_filter($photos, $likely) ?: $photos;
        }

        $contents = array_fill_keys(array_map(self::content(...), $photos), true);

        foreach ($photos as $photo) {
            $contents += $numbered[(int) $photo->info_id][mb_strtolower($row->name)] ?? [];
        }

        if (count($contents) !== 1) {
            return null;
        }

        usort($photos, static fn (stdClass $a, stdClass $b): int => [$a->state === ImportEntry::FAILED, self::hidden($a->mark), $a->id]
            <=> [$b->state === ImportEntry::FAILED, self::hidden($b->mark), $b->id]);

        return $photos[0]->id;
    }

    /**
     * What else has the name of these photos in the lists: the ones that got
     * a number in the archive, because the name was taken.
     *
     * @param  Collection<int, stdClass>  $photos
     * @return array<int, array<string, array<string, true>>> their contents, by info_id and name
     */
    private function numbered(Collection $photos): array
    {
        $numbered = [];

        foreach ($photos->pluck('info_id')->filter()->unique()->chunk(self::PAGE) as $ids) {
            foreach ($this->informed($ids)->where('inherited', false)->select(self::PHOTO)->toBase()->get() as $photo) {
                $name = ICloudPhotos::withoutNumber($photo->name);

                if ($name !== null) {
                    $numbered[$photo->info_id][mb_strtolower($name)][self::content($photo)] = true;
                }
            }
        }

        return $numbered;
    }

    private function conclude(): void
    {
        // What is known about photos that are nowhere. Nobody misses the deleted ones.
        $this->details()->where('state', ImportEntry::READ)->select(['id', 'facts', 'mark'])->toBase()->chunkById(self::PAGE, function (Collection $rows): void {
            ($this->beat)();
            $read = [];

            foreach ($rows as $row) {
                $read[$row->id] = self::used($row, isset(json_decode($row->facts, true)['trashed']) ? null : ImportEntry::LONE);
            }

            $this->write([], $read);
        });

        ($this->commit)(function (): void {
            $this->files()->where('mark', ImportEntry::TRASHED)->update(['state' => ImportEntry::SKIPPED, 'error_code' => ImportEntry::TRASHED]);

            // A list that was not made full use of is kept as the file it is.
            $open = $this->information()->where('position', '>', self::ROWS)->whereIn('mark', [ImportEntry::LONE, ImportEntry::UNSURE])
                ->distinct()->toBase()->get(['archive_id', 'path'])->mapWithKeys(static fn (stdClass $row): array => [$row->archive_id."\0".$row->path => true]);
            $lists = $this->information()->where('position', '<', self::ROWS)->where('state', ImportEntry::READ)->toBase()->get(['id', 'archive_id', 'path', 'mark'])
                ->partition(static fn (stdClass $list): bool => $list->mark === ImportEntry::UNSURE || isset($open[$list->archive_id."\0".$list->path]));

            foreach ([['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING, 'mark' => null], ['state' => ImportEntry::USED]] as $index => $values) {
                foreach ($lists[$index]->pluck('id')->chunk(self::PAGE) as $ids) {
                    ImportEntry::query()->whereIn('id', $ids->values()->all())->update($values);
                }
            }

            // Folders come with what is stored in them. Those of iCloud Drive stay, also when they are empty.
            $archives = $this->entries()->whereNotNull('folder_id')->distinct()->pluck('archive_id')->all();
            $this->entries()->where('kind', ImportEntry::FOLDER)->where('state', ImportEntry::WAITING)->whereIn('archive_id', $archives)
                ->whereRaw("lower(substr(replace(replace(path, '_', ' '), '-', ' '), 1, 12)) != 'icloud drive'")
                ->update(['state' => ImportEntry::USED]);
        });
    }

    protected function found(): array
    {
        ($this->beat)();
        $waiting = fn (): Builder => $this->files()->whereNotNull('info_key')->where('media', true);
        $hidden = fn (): Builder => $this->files()->whereNotNull('info_key')->where('mark', ImportEntry::ARCHIVED);

        return [
            'photos' => self::countOnce($waiting()),
            'without_information' => self::countOnce(self::undated($waiting())),
            'other_files' => $this->files()->count() - $waiting()->count(),
            'albums' => $this->inAlbums()->whereIn('info_id', $waiting()->select('id'))->distinct()->count('folder_id'),
            'archived' => self::countOnce($hidden()),
            'maybe_hidden' => self::countOnce($hidden()->whereNotExists(fn (QueryBuilder $known) => self::factsLike($known, '%"archived":true%'))),
            'trashed' => self::countOnce($this->photos(ImportEntry::SKIPPED)->where('mark', ImportEntry::TRASHED)),
            'lone_information' => $this->details()->where('mark', ImportEntry::LONE)->count(),
            'unreadable_information' => $this->damagedLists()->count(),
            'unsure_in_albums' => $this->inAlbums()->where('mark', ImportEntry::UNSURE)->count(),
            'memories' => $this->entries()->where('mark', ImportEntry::MEMORY)->count(),
        ];
    }

    /**
     * Those of these photos that got no date from the lists.
     *
     * @param  Builder<ImportEntry>  $photos
     * @return Builder<ImportEntry>
     */
    public static function undated(Builder $photos): Builder
    {
        return $photos->whereNotExists(fn (QueryBuilder $known) => self::factsLike($known, '%"taken"%'));
    }

    /** What is known about the photo of the outer query, when it is like this. */
    private static function factsLike(QueryBuilder $known, string $facts): QueryBuilder
    {
        return $known->selectRaw('1')->from('import_entries as known')
            ->whereColumn('known.id', 'import_entries.info_id')->where('known.facts', 'like', $facts);
    }

    // ── What the lists are about ────────────────────────────────────────────

    /**
     * Whether lists with details are also about photos in folders that have
     * no such list: then most names of photos there are in one, next to
     * which there is no photo with the name. (A deleted photo need not be
     * anywhere: that one is missing says nothing about other archives.)
     *
     * @param  array<string, true>  $listed
     * @param  array<int, true>  $trash
     */
    private function detailsAreAcross(array $listed, array $trash): bool
    {
        if ($this->across !== null) {
            return $this->across;
        }

        [$named, $all] = [0, 0];

        foreach ($this->namesIn($this->photos()) as $keys) {
            ($this->beat)();
            $here = $lists = [];

            foreach ($this->tally($this->photos(), $keys) as $photos) {
                $here[$photos->info_key][self::placeOf($photos)] = isset($trash[$photos->folder_id]) ? 0 : $photos->entries;
            }

            foreach (['not like' => false, 'like' => true] as $like => $deleted) {
                foreach ($this->tally($this->details()->where('facts', $like, self::TRASHED), $keys) as $rows) {
                    if (! isset($here[$rows->info_key][self::placeOf($rows)])) {
                        $lists[$rows->info_key][$deleted ? $rows->archive_id : 0] = true;
                    }
                }
            }

            foreach ($here as $key => $places) {
                foreach (array_diff_key($places, $listed) as $place => $photos) {
                    $all += $photos;
                    $named += isset($lists[$key][0]) || isset($lists[$key][(int) $place]) ? $photos : 0;
                }
            }
        }

        return $this->across = $named > 0 && 2 * $named >= $all;
    }

    /**
     * Whether the lists of the albums are about all archives, and not only
     * about the one they are in: then some of the names in them are only in
     * another. (A few may be anyway: a photo that is missing, and another
     * with its name.)
     */
    private function albumsAreAcross(): bool
    {
        [$here, $elsewhere] = [0, 0];

        foreach ($this->namesIn($this->inAlbums()) as $keys) {
            ($this->beat)();
            $archives = [];

            foreach ($this->tally($this->photos(), $keys) as $photos) {
                $archives[$photos->info_key][$photos->archive_id] = true;
            }

            foreach ($this->tally($this->inAlbums(), $keys) as $rows) {
                if (isset($archives[$rows->info_key][$rows->archive_id])) {
                    $here += $rows->entries;
                } elseif (isset($archives[$rows->info_key])) {
                    $elsewhere += $rows->entries;
                }
            }
        }

        return 50 * $elsewhere > $here;
    }

    /**
     * How many of these entries with a name are in each place.
     *
     * @param  Builder<ImportEntry>  $entries
     * @param  list<string>  $keys
     * @return iterable<object{info_key: string, archive_id: int, folder_id: int, entries: int}>
     */
    private function tally(Builder $entries, array $keys): iterable
    {
        return $entries->whereIn('info_key', $keys)->groupBy('info_key', 'archive_id', 'folder_id')
            ->selectRaw('info_key, archive_id, folder_id, count(*) as entries')->toBase()->get();
    }

    /** @return array<string, true> the folders (of an archive) with a list of details, also with one that is damaged */
    private function listedPlaces(): array
    {
        return $this->details()->distinct()->toBase()->get(['archive_id', 'folder_id'])->concat($this->damagedLists())
            ->mapWithKeys(static fn (object $place): array => [self::placeOf($place) => true])->all();
    }

    /** @return Collection<int, stdClass> lists with details that cannot be read, going by their names */
    private function damagedLists(): Collection
    {
        return $this->entries()->where('kind', ImportEntry::FILE)->whereNotNull('folder_id')
            ->where(fn (Builder $query) => $query->where('mark', ImportEntry::BROKEN)->orWhere('state', ImportEntry::FAILED))
            ->whereRaw("lower(name) like 'photo%details%.csv'")->toBase()->get(['archive_id', 'folder_id', 'name'])
            ->filter(static fn (stdClass $list): bool => ICloudPhotos::isNamedDetails($list->name))->values();
    }

    /** @return array<int, true> the folders of deleted photos whose names are known */
    private function trash(): array
    {
        return ImportFolder::query()->where('import_id', $this->import->id)->where('kind', ImportFolder::PLAIN)->pluck('path', 'id')
            ->filter(static fn (string $path): bool => ICloudPhotos::isTrash($path))->map(static fn (): bool => true)->all();
    }

    private static function placeOf(stdClass $entry): string
    {
        return $entry->archive_id.'/'.$entry->folder_id;
    }

    private static function content(stdClass $photo): string
    {
        return $photo->crc32.'/'.$photo->size;
    }

    // ── Queries ─────────────────────────────────────────────────────────────

    /**
     * These rows of lists, with what they say in "known".
     *
     * @param  Builder<ImportEntry>  $rows
     * @return Collection<int, stdClass>
     */
    private static function known(Builder $rows): Collection
    {
        return $rows->orderBy('id')->select(['id', 'archive_id', 'folder_id', 'name', 'facts', 'mark', 'info_key'])->toBase()->get()->each(static function (stdClass $row): void {
            $row->known = json_decode($row->facts, true);
        });
    }

    /**
     * @param  array<string, int|true|string>  $a
     * @param  array<string, int|true|string>  $b
     */
    private static function same(array $a, array $b): bool
    {
        return count($a) === count($b) && array_diff_assoc($a, $b) === [];
    }

    /**
     * What a row of a list becomes once its photo was looked for. A mark it
     * has already stays: it says that something is wrong with it. Nobody
     * minds in one of a deleted photo.
     *
     * @return array{state: string, mark: ?string, facts: string}
     */
    private static function used(stdClass $row, ?string $mark = null): array
    {
        return ['state' => ImportEntry::USED, 'mark' => $mark ?? $row->mark, 'facts' => $row->facts];
    }

    /**
     * @param  array<int, array{info_id: ?int, inherited: bool, mark: ?string}>  $pairs  photo => what it gets
     * @param  array<int, array<string, mixed>>  $read  row => what becomes of it
     */
    private function write(array $pairs, array $read): void
    {
        ($this->commit)(function () use ($pairs, $read): void {
            BulkUpdate::rows('import_entries', $pairs);
            BulkUpdate::rows('import_entries', $read);
        });
    }

    /**
     * What is known about these photos.
     *
     * @param  Collection<int, stdClass>  $photos
     * @return array<int, array<string, mixed>> by info_id
     */
    private function factsOf(Collection $photos): array
    {
        $facts = [];

        foreach ($photos->pluck('info_id')->filter()->unique()->chunk(self::PAGE) as $ids) {
            foreach (ImportEntry::query()->whereIn('id', $ids->values()->all())->toBase()->pluck('facts', 'id') as $id => $its) {
                $facts[$id] = json_decode($its, true);
            }
        }

        return $facts;
    }

    /**
     * The names these entries have (their keys), some at a time: as many as
     * have no more than TOGETHER entries in the import. One name may have
     * more.
     *
     * @param  Builder<ImportEntry>  $entries
     * @return Generator<int, list<string>>
     */
    private function namesIn(Builder $entries): Generator
    {
        $last = '';

        while (($keys = (clone $entries)->where('info_key', '>', $last)->distinct()->orderBy('info_key')->limit(self::PAGE)->pluck('info_key')->all()) !== []) {
            foreach (self::together(self::counted($this->entries()->whereIn('info_key', $keys))) as [$some]) {
                yield $some;
            }

            $last = end($keys);
        }
    }

    /**
     * @param  Builder<ImportEntry>  $entries
     * @return array<string, int> how many have each name
     */
    private static function counted(Builder $entries): array
    {
        return $entries->groupBy('info_key')->orderBy('info_key')->selectRaw('info_key, count(*) as entries')->toBase()->pluck('entries', 'info_key')->all();
    }

    /**
     * Names some at a time, so that they have no more than TOGETHER entries.
     * One alone may have more, which is said with them.
     *
     * @param  array<string, int>  $counts
     * @return Generator<int, array{0: list<string>, 1: bool}>
     */
    private static function together(array $counts): Generator
    {
        [$some, $sum] = [[], 0];

        foreach ($counts as $key => $entries) {
            if ($some !== [] && $sum + $entries > self::TOGETHER) {
                yield [$some, $sum > self::TOGETHER];
                [$some, $sum] = [[], 0];
            }

            $some[] = (string) $key;
            $sum += $entries;
        }

        if ($some !== []) {
            yield [$some, $sum > self::TOGETHER];
        }
    }

    /**
     * Files that got what these rows say. By the row alone, which is of this
     * import: with more to choose from sqlite would read all of its files.
     *
     * @param  Collection<int, int>  $rows
     * @return Builder<ImportEntry>
     */
    private function informed(Collection $rows): Builder
    {
        return ImportEntry::query()->whereIn('info_id', $rows->values()->all())->where('kind', ImportEntry::FILE)
            ->whereIn('state', [ImportEntry::WAITING, ImportEntry::FAILED]);
    }

    /** @return Builder<ImportEntry> rows of the lists with details */
    private function details(): Builder
    {
        return $this->information()->whereNotNull('info_key')->whereNotNull('facts');
    }

    /** @return Builder<ImportEntry> rows of the lists of albums */
    private function inAlbums(): Builder
    {
        return $this->information()->whereNotNull('info_key')->whereNull('facts');
    }

    /** @return Builder<ImportEntry> the files a list may name, also those that turned out to be damaged */
    private function photos(string ...$states): Builder
    {
        return $this->entries()->where('kind', ImportEntry::FILE)->whereNotNull('info_key')
            ->whereIn('state', $states === [] ? [ImportEntry::WAITING, ImportEntry::FAILED] : $states);
    }
}
