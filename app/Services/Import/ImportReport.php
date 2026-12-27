<?php

namespace App\Services\Import;

use App\Models\File;
use App\Models\Import;
use App\Models\ImportArchive;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Services\FileTree;
use App\Support\FilePaths;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What Settings > Import shows: an import as it stands, the space it needs,
 * the lists behind its numbers, and the archives there are to choose from.
 * Reads only. Imports of the console are not shown: their command has them.
 */
final class ImportReport
{
    /** Entries of a list in one answer. */
    public const LISTED = 100;

    /** ZIP files offered to choose from, the newest first; a search finds the others. */
    private const ARCHIVES_LISTED = 200;

    /** Imports listed as earlier ones. */
    private const PAST_LISTED = 5;

    /** Seconds in the queue after which the page says that the import waits for its turn. */
    private const WAITS_AFTER = 45;

    public const FAILED = 'failed';

    public const WITHOUT_INFORMATION = 'without_information';

    public const LISTS = [self::FAILED, self::WITHOUT_INFORMATION];

    public function __construct(private readonly Imports $imports, private readonly FileTree $tree) {}

    /**
     * The import the page is about: the one that is not over, else the last
     * one for a day after its end.
     */
    public function current(int $userId): ?Import
    {
        return $this->of($userId)->whereNotIn('status', [Import::DONE, Import::FAILED])->latest()->first()
            ?? $this->of($userId)->where('finished_at', '>', now()->subDay())->latest('finished_at')->first();
    }

    /**
     * Earlier imports, the last one first.
     *
     * @return list<array<string, mixed>>
     */
    public function past(int $userId): array
    {
        return $this->of($userId)
            ->whereIn('status', [Import::DONE, Import::FAILED])
            ->latest('finished_at')
            ->limit(self::PAST_LISTED)
            ->get()
            ->map(static fn (Import $import): array => [
                'id' => $import->id,
                'source' => $import->source,
                'status' => $import->status,
                'finished_at' => $import->finished_at?->toIso8601String(),
                'stored' => $import->files_stored,
                'failed' => $import->files_failed,
            ])
            ->values()
            ->all();
    }

    /** @return Builder<Import> */
    public function of(int $userId): Builder
    {
        return Import::query()->where('user_id', $userId)->where('runner', Import::QUEUE);
    }

    /** @return array<string, mixed> */
    public function describe(Import $import): array
    {
        $archives = $import->archives()->get();
        $found = $import->found ?? [];

        return [
            'id' => $import->id,
            'source' => $import->source,
            'status' => $import->status,
            'options' => [
                'albums' => $import->takesAlbums(),
                'favourites' => $import->takesFavourites(),
                'archived_photos' => $import->takesArchived(),
                'delete_archives' => $import->deletesArchives(),
            ],
            'target' => $import->target,
            // Only once there is something to look at.
            'target_id' => $import->files_stored > 0 && ! $import->isActive() ? $this->folderAt($import->user_id, $import->target) : null,
            'checked' => $import->checked_at !== null,
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
            'waits' => $this->waitsFor($import),
            'current' => $import->current,
            'files' => [
                'total' => $import->files_total,
                'stored' => $import->files_stored,
                'known' => $import->files_known,
                'failed' => $import->files_failed,
                'ignored' => $import->files_ignored,
            ],
            'bytes' => [
                'total' => $import->bytes_total,
                'done' => min($import->bytes_total, $import->bytes_done + $import->bytes_current),
                'stored' => $import->bytes_stored,
            ],
            // While the information files are read, how far that is.
            'information' => isset($found['information']) ? ['read' => $found['information_read'], 'total' => $found['information']] : null,
            'photos' => isset($found['photos']) ? $found : null,
            'came' => $found['came'] ?? null,
            'summary' => $import->status === Import::READY ? $this->summary($import) : null,
            'error' => $import->error_code,
            'archives' => $archives->map(static fn (ImportArchive $archive): array => [
                'id' => $archive->id,
                'file' => $archive->file_id,
                'name' => $archive->name,
                'size' => $archive->size,
                'status' => $archive->status,
                'error' => $archive->error_code,
            ])->all(),
            'missing' => $import->checked_at === null && $import->status !== Import::FAILED ? [] : ArchiveLayout::missingParts($archives->pluck('name')),
            'incomplete' => $import->checked_at !== null && $import->seemsIncomplete(),
        ];
    }

    /** What keeps an import from going on: another of the account ("import", of a command), or a busy worker ("worker"). */
    private function waitsFor(Import $import): ?string
    {
        if (! $import->isActive() || $import->step_started_at !== null) {
            return null;
        }

        if (Import::query()->atWork()->where('user_id', $import->user_id)->whereKeyNot($import->id)->exists()) {
            return 'import';
        }

        return ($import->queued_at ?? $import->created_at)?->lt(now()->subSeconds(self::WAITS_AFTER)) ? 'worker' : null;
    }

    /**
     * What is in the archives, each photo counted once, and how much of it
     * seems to be in the account already.
     *
     * @return array{photos: int, albums: int, other: int, known_photos: int, known_other: int}
     */
    private function summary(Import $import): array
    {
        $files = fn (bool $media): Builder => $this->entries($import)->where('kind', ImportEntry::FILE)->where('state', ImportEntry::WAITING)->where('media', $media);
        $once = $import->skipsKnownMedia();
        $count = fn (Builder $query): int => $once
            ? DB::query()->fromSub($query->select(['crc32', 'size'])->distinct(), 'photos')->count()
            : $query->count();

        return [
            'photos' => $import->found['photos'] ?? $count($files(true)),
            'albums' => $import->found['albums'] ?? 0,
            'other' => $import->found['other_files'] ?? $files(false)->count(),
            'known_photos' => $count($files(true)->where('likely', true)),
            'known_other' => $files(false)->where('likely', true)->count(),
        ];
    }

    /**
     * The space a checked import needs, for each choice that changes it, and
     * the space there is (null: nothing limits it).
     *
     * @return array{free: ?int, limit: ?string, needed: array<string, int>}
     */
    public function room(Import $import): array
    {
        $options = $import->options;
        $needed = [];

        try {
            foreach (['all' => true, 'visible' => false] as $photos => $archived) {
                foreach (['keep' => false, 'delete' => true] as $archives => $delete) {
                    // Without photos in the archive of the service that choice changes nothing.
                    if (! $archived && ($import->found['archived'] ?? 0) === 0) {
                        $needed["{$photos}_{$archives}"] = $needed["all_{$archives}"];

                        continue;
                    }

                    $import->options = [...$options, 'archived_photos' => $archived, 'delete_archives' => $delete];
                    $room = $this->imports->room($import);
                    $needed["{$photos}_{$archives}"] = $room['needed'];
                }
            }
        } finally {
            $import->options = $options;
        }

        $limit = match (true) {
            $room['quota'] === null && $room['disk'] === null => null,
            $room['disk'] === null || ($room['quota'] !== null && $room['quota'] <= $room['disk']) => 'quota',
            default => 'disk',
        };

        return ['free' => $limit === null ? null : $room[$limit], 'limit' => $limit, 'needed' => $needed];
    }

    /**
     * The files behind a number: those that were not imported and why, or
     * the photos that came without information.
     *
     * @return array{items: list<array{id: int, path: string, archive: string, code: ?string}>, more: bool}
     */
    public function entriesOf(Import $import, string $list, int $offset): array
    {
        $entries = match ($list) {
            self::FAILED => $this->entries($import)->where('state', ImportEntry::FAILED)->where('kind', '!=', ImportEntry::FOLDER),
            // Each photo once, as they are counted (ExportLibrary::found()).
            self::WITHOUT_INFORMATION => ImportEntry::query()->whereIn('id', $this->entries($import)
                ->where('kind', ImportEntry::FILE)->where('media', true)->where('state', '!=', ImportEntry::SKIPPED)
                ->tap(fn (Builder $photos) => $import->source === Import::ICLOUD && $import->finished_at === null
                    ? ICloudLibrary::undated($photos)->where('state', '!=', ImportEntry::FAILED) : $photos->whereNull('info_id'))
                ->whereIn('folder_id', ImportFolder::query()->where('import_id', $import->id)->where('kind', '!=', ImportFolder::OTHER)->select('id'))
                ->groupBy('crc32', 'size')->selectRaw('min(id)')),
        };

        $rows = $entries->with('archive:id,name')->orderBy('id')->offset($offset)->limit(self::LISTED + 1)->get(['id', 'archive_id', 'path', 'error_code']);

        return [
            'items' => $rows->take(self::LISTED)->map(static fn (ImportEntry $entry): array => [
                'id' => $entry->id,
                'path' => $entry->path,
                'archive' => (string) $entry->archive?->name,
                'code' => $entry->error_code,
            ])->values()->all(),
            'more' => $rows->count() > self::LISTED,
        ];
    }

    /**
     * Archives in the folder they are uploaded to that no import has had yet.
     *
     * @return list<array<string, mixed>>
     */
    public function waitingArchives(int $userId): array
    {
        $folder = Imports::archivesFolder($userId);

        return $folder === null ? [] : $this->listed(
            $this->zips($userId)
                ->where('parent_id', $folder->id)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('import_archives')
                    ->join('imports', 'imports.id', '=', 'import_archives.import_id')
                    ->whereColumn('import_archives.file_id', 'files.id')
                    ->whereColumn('import_archives.disk_path', 'files.disk_path')
                    ->whereIn('imports.status', [Import::DONE, Import::FAILED])),
            // All that one import takes: one that is missing here is a part that stays out.
            Imports::MAX_ARCHIVES,
        );
    }

    /**
     * ZIP files anywhere in the account, by a part of their name.
     *
     * @return list<array<string, mixed>>
     */
    public function archives(int $userId, string $search = ''): array
    {
        return $this->listed($this->zips($userId)->when($search !== '', fn (Builder $query) => $query
            ->whereRaw("lower(name) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%'])));
    }

    /** @return Builder<File> */
    private function zips(int $userId): Builder
    {
        return File::query()->where('user_id', $userId)->where('type', 'file')->notTrashed()->whereRaw("lower(name) like '%.zip'");
    }

    /**
     * @param  Builder<File>  $query
     * @return list<array<string, mixed>>
     */
    private function listed(Builder $query, int $limit = self::ARCHIVES_LISTED): array
    {
        $files = $query->latest('modified_at')->orderBy('id')->limit($limit)->get(['id', 'parent_id', 'name', 'size', 'modified_at', 'created_at']);

        return FilePaths::for($files)->map(static fn (File $file): array => [
            'id' => (string) $file->id,
            'name' => $file->name,
            'size' => (int) $file->size,
            'folder' => (string) $file->getAttribute('parent_path'),
            'modified_at' => ($file->modified_at ?? $file->created_at)?->toIso8601String(),
        ])->values()->all();
    }

    private function folderAt(int $userId, string $path): ?string
    {
        $id = null;

        foreach (explode('/', trim($path, '/')) as $name) {
            $folder = $this->tree->liveChild($userId, $id, $name);

            if ($folder === null || ! $folder->isFolder()) {
                return null;
            }

            $id = (string) $folder->id;
        }

        return $id;
    }

    /** @return Builder<ImportEntry> */
    private function entries(Import $import): Builder
    {
        return ImportEntry::query()->where('import_id', $import->id);
    }
}
