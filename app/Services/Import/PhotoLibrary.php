<?php

namespace App\Services\Import;

use App\Models\Import;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Support\BulkUpdate;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Makes sense of the photo library in an export of Google, once every
 * archive and every information file in them was read (a photo and its
 * information may be in different archives): which information belongs to
 * which photo, which folders are albums, which files are the same photo in
 * its year and in an album, what was in the trash.
 *
 * Works on import_entries and import_folders only. Every part may be done
 * again after an interruption: it comes to the same result.
 */
final class PhotoLibrary extends ExportLibrary
{
    /** What copies of a photo have in common. */
    private const SHARED = ['info_id', 'inherited', 'mark', 'modified_at'];

    /** Folders of services in one export that are looked at for photos: there is one. */
    private const ROOTS_MAX = 20;

    /** @var list<list<int>>|null archives by export */
    private ?array $exports = null;

    public function __construct(private readonly AlbumNames $names) {}

    public function of(Import $import, Closure $commit, Closure $beat): static
    {
        $this->exports = null;

        return parent::of($import, $commit, $beat);
    }

    public function giveUp(): void
    {
        ($this->commit)(function (): void {
            $this->information()->update(['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING]);
            $this->entries()->whereNotNull('folder_id')->update(['folder_id' => null, 'info_id' => null, 'inherited' => false, 'mark' => null]);
            ImportFolder::query()->where('import_id', $this->import->id)->delete();
        });
    }

    /** Find out which information belongs to which file of a folder. */
    public function pair(ImportFolder $folder): void
    {
        // Two exports have the same folders, and perhaps other photos with
        // the same names.
        $exports = $this->exports ??= ArchiveLayout::exports($this->import->archives()->pluck('name', 'id'));

        foreach ($exports as $archives) {
            $this->pairIn(fn (string $kind): Builder => ImportEntry::query()->where('folder_id', $folder->id)->where('kind', $kind)
                ->when(count($exports) > 1, fn (Builder $query) => $query->whereIn('archive_id', $archives)));
        }

        ($this->commit)(fn () => $folder->update(['paired' => true]));
    }

    /** @param  Closure(string): Builder<ImportEntry>  $entries  those of a kind */
    private function pairIn(Closure $entries): void
    {
        $matcher = new SidecarMatcher;
        $again = $twins = $left = [];

        foreach ($entries(ImportEntry::FILE)->select(['id', 'name'])->toBase()->lazyById(2000) as $file) {
            $first = $matcher->add($file->id, $file->name);

            if ($first !== null) {
                $again[$file->id] = $first;
            }
        }

        // The same path in two archives: the same photo, or nobody knows
        // which one the information is about.
        foreach (array_chunk($again, self::PAGE, true) as $chunk) {
            ($this->beat)();
            $files = ImportEntry::query()->whereIn('id', [...array_keys($chunk), ...array_values($chunk)])->get(['id', 'name', 'crc32', 'size'])->keyBy('id');

            foreach ($chunk as $id => $first) {
                if ($files[$id]->only(['crc32', 'size']) === $files[$first]->only(['crc32', 'size'])) {
                    $twins[$id] = $first;
                } else {
                    $matcher->forget($files[$id]->name);
                }
            }
        }

        ($this->beat)();

        foreach ($entries(ImportEntry::INFO)->whereNotNull('info_key')->select(['id', 'name'])->toBase()->lazyById(2000) as $information) {
            if (! $matcher->match($information->id, $information->name)) {
                $left[] = $information->id;
            }
        }

        foreach ([
            static fn (ImportEntry $information, ?string $title) => $matcher->note($information->name, $title),
            static fn (ImportEntry $information, ?string $title) => $matcher->matchLoosely($information->id, $information->name, $title),
        ] as $look) {
            foreach (array_chunk($left, self::PAGE) as $ids) {
                ($this->beat)();

                foreach (ImportEntry::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'name', 'facts']) as $information) {
                    $look($information, $information->facts['title'] ?? null);
                }
            }
        }

        $matcher->settle();

        foreach ([$matcher->pairs(), $matcher->inherited()] as $inherited => $pairs) {
            foreach ($twins as $twin => $first) {
                if (isset($pairs[$first])) {
                    $pairs[$twin] = $pairs[$first];
                }
            }

            foreach (array_chunk($pairs, self::PAGE, true) as $chunk) {
                ($this->commit)(fn () => $this->give($chunk, $inherited === 1));
            }
        }
    }

    protected function steps(): array
    {
        return [
            $this->nameFolders(...),
            $this->findPhotosOfAlbums(...),
            $this->informOriginals(...),
            $this->followOriginals(...),
            $this->conclude(...),
        ];
    }

    private function conclude(): void
    {
        ($this->commit)(function (): void {
            // What was in the trash of the service is not imported.
            $this->files()->where('mark', ImportEntry::TRASHED)->update(['state' => ImportEntry::SKIPPED, 'error_code' => ImportEntry::TRASHED]);

            // Information whose photo is nowhere, or that is about
            // something else, is kept as the file it is.
            $this->information()->where('state', ImportEntry::READ)->whereNull('info_key')
                ->whereIn('folder_id', $this->folders(ImportFolder::YEAR, ImportFolder::ALBUM))->update(['state' => ImportEntry::USED]);
            $this->information()->where('state', ImportEntry::READ)
                ->update(['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING, 'mark' => ImportEntry::LONE]);

            // Folders come with the photos stored in them; an album has none.
            $library = ImportFolder::query()->where('import_id', $this->import->id)->where('kind', '!=', ImportFolder::OTHER)->get(['path']);

            foreach ($library->map->root()->unique() as $root) {
                $this->entries()->where('kind', ImportEntry::FOLDER)->where('state', ImportEntry::WAITING)
                    ->where(fn (Builder $query) => $query->where('path', $root)->orWhereRaw('substr(path, 1, ?) = ?', [mb_strlen($root) + 1, $root.'/']))
                    ->update(['state' => ImportEntry::USED]);
            }
        });
    }

    // ── Folders ─────────────────────────────────────────────────────────────

    /**
     * What each folder is. The names of the years are translated: one is
     * told by a name known to be that of a year or, when there is none, by
     * the name that most folders have but for the year. A folder with album
     * information is an album, whatever its name.
     */
    private function nameFolders(): void
    {
        $folders = ImportFolder::query()->where('import_id', $this->import->id)->orderBy('path_hash')->get(['id', 'path', 'has_info', 'title']);
        $roots = $this->roots($folders);
        $library = $folders->filter(fn (ImportFolder $folder): bool => isset($roots[$folder->root()]));
        $inside = $library->filter(fn (ImportFolder $folder): bool => str_contains($folder->path, '/'));

        $plain = $inside->where('has_info', false);
        $known = $plain->contains(fn (ImportFolder $folder): bool => GooglePhotos::isYear($folder->name()));
        $pattern = $known ? null : $plain->countBy(fn (ImportFolder $folder): string => GooglePhotos::yearPattern($folder->name()) ?? '')
            ->forget('')->filter(fn (int $count): bool => $count > 1)->sortDesc()->keys()->first();

        // Old exports give each day a folder, with information like an album's.
        $isDay = fn (ImportFolder $folder): bool => $folder->has_info && $folder->title === $folder->name() && GooglePhotos::isDay($folder->name());
        $days = ! $known && $pattern === null && $inside->filter($isDay)->count() > 1;

        foreach ($folders as $folder) {
            $folder->kind = ImportFolder::OTHER;
        }

        foreach ($library as $folder) {
            $folder->kind = ImportFolder::PLAIN;
        }

        foreach ($inside as $folder) {
            $year = $folder->has_info
                ? $days && $isDay($folder)
                : GooglePhotos::isYear($folder->name()) || ($pattern !== null && GooglePhotos::yearPattern($folder->name()) === $pattern);
            $folder->kind = $year ? ImportFolder::YEAR : ImportFolder::ALBUM;
        }

        ($this->commit)(function () use ($folders): void {
            foreach ($folders->groupBy('kind') as $kind => $same) {
                foreach ($same->pluck('id')->chunk(self::PAGE) as $ids) {
                    ImportFolder::query()->whereIn('id', $ids->all())->update(['kind' => $kind]);
                }
            }
        });

        $this->findTrash($folders);
        ($this->commit)(fn () => BulkUpdate::rows('import_folders', $this->names->for($folders->where('kind', ImportFolder::ALBUM))));
    }

    /**
     * The folders of the services that hold photos with information
     * ("Google Photos", however it is translated).
     *
     * @param  Collection<int, ImportFolder>  $folders
     * @return array<string, true>
     */
    private function roots(Collection $folders): array
    {
        $with = $this->entries()->whereNotNull('folder_id')->whereNotNull('info_key')->distinct()->pluck('folder_id')->flip();
        $roots = [];

        foreach ($folders as $folder) {
            if ($with->has($folder->id) && count($roots) < self::ROOTS_MAX) {
                $roots[$folder->root()] = true;
            }
        }

        return $roots;
    }

    /**
     * The folders of the service's trash and archive have translated names
     * too: they are the ones where all the information says so. They are no
     * albums, and what has no information there is of the same kind, unless
     * that is most of it.
     *
     * @param  Collection<int, ImportFolder>  $folders
     */
    private function findTrash(Collection $folders): void
    {
        $marks = [];

        $counts = $this->files()->where('media', true)
            ->whereIn('folder_id', fn (QueryBuilder $query) => $this->folders(ImportFolder::ALBUM)($query)->where('has_info', false))
            ->groupBy('folder_id', 'mark')
            ->selectRaw('folder_id, mark, count(info_id) as informed, count(*) as files')
            ->toBase()->get();

        foreach ($counts as $count) {
            $marks[$count->folder_id][] = $count;
        }

        ($this->commit)(function () use ($folders, $marks): void {
            foreach ($folders as $folder) {
                $informed = array_values(array_filter($marks[$folder->id] ?? [], static fn (object $count): bool => $count->informed > 0));
                $mark = count($informed) === 1 ? $informed[0]->mark : null;

                if ($mark !== ImportEntry::TRASHED && $mark !== ImportEntry::ARCHIVED) {
                    continue;
                }

                ImportFolder::query()->whereKey($folder->id)->update(['kind' => ImportFolder::PLAIN]);
                $folder->kind = ImportFolder::PLAIN;

                if (2 * $informed[0]->informed >= array_sum(array_column($marks[$folder->id], 'files'))) {
                    $this->files()->where('folder_id', $folder->id)->whereNull('info_id')->update(['mark' => $mark]);
                }
            }
        });
    }

    // ── Photos ──────────────────────────────────────────────────────────────

    /**
     * Write down which information each file has, and what follows from it.
     *
     * @param  array<int, int>  $pairs  file => information
     */
    private function give(array $pairs, bool $inherited): void
    {
        $facts = ImportEntry::query()->whereIn('id', array_unique($pairs))->get(['id', 'facts'])->pluck('facts', 'id');
        $dated = $undated = [];

        foreach ($pairs as $file => $information) {
            // The archive has the date of the export, not of the photo.
            $date = self::fileDate($facts[$information]['taken'] ?? null);
            $values = [
                'info_id' => $information,
                'inherited' => $inherited,
                'mark' => match (true) {
                    ($facts[$information]['trashed'] ?? false) => ImportEntry::TRASHED,
                    ($facts[$information]['archived'] ?? false) => ImportEntry::ARCHIVED,
                    default => null,
                },
            ];

            if ($date === null) {
                $undated[$file] = $values;
            } else {
                $dated[$file] = [...$values, 'modified_at' => $date];
            }
        }

        BulkUpdate::rows('import_entries', $dated);
        BulkUpdate::rows('import_entries', $undated);
        ImportEntry::query()->whereIn('id', array_unique($pairs))->update(['state' => ImportEntry::USED]);
    }

    /**
     * An album may hold only the information of a photo that is in its
     * year: point it to the information next to the photo. When that could
     * be one of several photos, it stays without.
     */
    private function findPhotosOfAlbums(): void
    {
        $this->information()->where('state', ImportEntry::READ)->whereNotNull('info_key')->select(['id', 'info_key'])->toBase()
            ->chunkById(self::PAGE, function ($lone): void {
                ($this->beat)();
                $with = $this->photosAbout($lone->pluck('info_key')->unique()->all());
                $values = [];

                foreach ($lone as $information) {
                    if (array_key_exists($information->info_key, $with)) {
                        $values[$information->id] = ['info_id' => $with[$information->info_key], 'state' => ImportEntry::USED];
                    }
                }

                ($this->commit)(fn () => BulkUpdate::rows('import_entries', $values));
            });
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, ?int> the information next to the photo; null when the photo is in the trash
     */
    private function photosAbout(array $keys): array
    {
        $trashed = "case when photos.mark = 'trashed' then 1 else 0 end";
        $rows = DB::table('import_entries as information')
            ->join('import_folders as folders', 'folders.id', '=', 'information.folder_id')
            ->join('import_entries as photos', 'photos.info_id', '=', 'information.id')
            ->where('information.import_id', $this->import->id)
            ->whereIn('information.info_key', $keys)
            ->where('information.kind', ImportEntry::INFO)
            ->whereNull('information.info_id')
            ->where('photos.kind', ImportEntry::FILE)
            ->where('photos.inherited', false)
            ->groupByRaw("information.info_key, folders.kind, {$trashed}")
            ->selectRaw("information.info_key, folders.kind, {$trashed} as trashed, min(information.id) as id, min(photos.crc32 || '/' || photos.size) as first, max(photos.crc32 || '/' || photos.size) as last")
            ->get()->groupBy('info_key');

        $with = [];

        foreach ($rows as $key => $places) {
            $kept = $places->where('trashed', 0);
            // The one in its year, else the only one there is, perhaps in several albums.
            $kept = $kept->where('kind', ImportFolder::YEAR)->whenEmpty(fn () => $kept);

            if ($kept->isEmpty()) {
                $with[$key] = null;
            } elseif ($kept->pluck('first')->merge($kept->pluck('last'))->unique()->count() === 1) {
                $with[$key] = (int) $kept->min('id');
            }
        }

        return $with;
    }

    /** What a photo has no information for in its year, one of its copies in albums may have. */
    private function informOriginals(): void
    {
        $this->files()->whereIn('folder_id', $this->folders(ImportFolder::YEAR))
            ->where(fn (Builder $query) => $query->whereNull('info_id')->orWhere('inherited', true))
            ->select(['id', 'crc32', 'size', 'info_id'])->toBase()
            ->chunkById(self::PAGE, function ($originals): void {
                ($this->beat)();
                $copies = $this->firstWith($originals, ImportFolder::ALBUM, informed: true);
                $values = [];

                foreach ($originals as $original) {
                    $copy = $copies[$original->crc32.'/'.$original->size] ?? null;

                    if ($copy !== null && ($original->info_id === null || ! $copy->inherited)) {
                        $values[$original->id] = array_intersect_key($copy->getAttributes(), array_flip(self::SHARED));
                    }
                }

                ($this->commit)(fn () => BulkUpdate::rows('import_entries', $values));
            });
    }

    /** The same photo in its year and in albums is stored once, in the year, as what it is there. */
    private function followOriginals(): void
    {
        $this->files()->whereIn('folder_id', $this->folders(ImportFolder::ALBUM))
            ->select(['id', 'crc32', 'size', 'info_id', 'inherited', 'mark'])
            ->chunkById(self::PAGE, function ($copies): void {
                ($this->beat)();
                $originals = $this->firstWith($copies, ImportFolder::YEAR);
                $values = [];

                foreach ($copies as $copy) {
                    $original = $originals[$copy->crc32.'/'.$copy->size] ?? null;
                    $informed = $copy->info_id !== null && ! $copy->inherited;

                    // The twin of one in the trash is not in the trash.
                    if ($original !== null && ! ($informed && self::hidden($copy->mark) < self::hidden($original->mark))) {
                        $values[$copy->id] = array_intersect_key($original->getAttributes(), array_flip(['path', 'name', ...self::SHARED]));
                    }
                }

                ($this->commit)(fn () => BulkUpdate::rows('import_entries', $values));
            });
    }

    /**
     * The first file with the content of each of these in folders of a
     * kind, one that is hidden or in the trash last; with $informed only
     * those with information, their own first.
     *
     * @param  iterable<object>  $files
     * @return array<string, ImportEntry> by crc32/size
     */
    private function firstWith(iterable $files, string $kind, bool $informed = false): array
    {
        $ids = $this->files()->whereIn('folder_id', $this->folders($kind))
            ->whereIn('crc32', collect($files)->pluck('crc32')->unique()->all())
            ->when($informed, fn (Builder $query) => $query->whereNotNull('info_id'))
            ->groupBy('crc32', 'size', 'inherited', 'mark')
            ->selectRaw('min(id) as id')
            ->toBase()->pluck('id');
        $first = [];

        foreach ($ids->chunk(self::PAGE) as $chunk) {
            foreach (ImportEntry::query()->whereIn('id', $chunk->all())->get(['id', 'crc32', 'size', 'path', 'name', ...self::SHARED]) as $file) {
                $rank = static fn (ImportEntry $file): array => [$informed && $file->inherited, self::hidden($file->mark), $file->id];
                $content = $file->crc32.'/'.$file->size;

                if (! isset($first[$content]) || $rank($file) < $rank($first[$content])) {
                    $first[$content] = $file;
                }
            }
        }

        return $first;
    }

    /** @return array<string, int> */
    protected function found(): array
    {
        ($this->beat)();

        // Each photo once, however many albums it is in.
        $photos = fn (): Builder => $this->entries()->where('kind', ImportEntry::FILE)->where('media', true)
            ->whereIn('folder_id', $this->folders(ImportFolder::YEAR, ImportFolder::ALBUM, ImportFolder::PLAIN))
            ->whereIn('state', [ImportEntry::WAITING, ImportEntry::SKIPPED]);
        $waiting = fn (): Builder => $photos()->where('state', ImportEntry::WAITING);

        $filled = $waiting()->distinct()->pluck('folder_id')
            ->merge($this->information()->whereNotNull('info_id')->distinct()->pluck('folder_id'))->flip();

        return [
            'photos' => self::countOnce($waiting()),
            'without_information' => self::countOnce($waiting()->whereNull('info_id')),
            'other_files' => $this->files()->count() - $waiting()->count(),
            'albums' => ImportFolder::query()->where('import_id', $this->import->id)->where('kind', ImportFolder::ALBUM)->pluck('id')
                ->filter(fn (int $folder): bool => $filled->has($folder))->count(),
            'archived' => self::countOnce($waiting()->where('mark', ImportEntry::ARCHIVED)),
            'trashed' => self::countOnce($photos()->where('mark', ImportEntry::TRASHED)),
            'lone_information' => $this->entries()->where('mark', ImportEntry::LONE)->whereNotNull('info_key')->count(),
            'unreadable_information' => $this->entries()->where('mark', ImportEntry::BROKEN)->count(),
        ];
    }
}
