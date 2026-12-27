<?php

namespace App\Services\Import;

use App\Exceptions\Files\StoreUnavailable;
use App\Jobs\InspectMedia;
use App\Models\Album;
use App\Models\File;
use App\Models\Import;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Models\MediaFacts;
use App\Models\MediaMeta;
use App\Services\Albums;
use App\Services\MediaMetadata;
use App\Services\ThumbnailGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * Gives the photos of an import what their service knew about them: date,
 * place, description (media_facts), star, albums. Also to photos that were
 * in the account before: those only gain what they did not have.
 */
final class PhotoInformation
{
    private Import $import;

    /** @var array<int, array<string, mixed>> what the information says, by its entry */
    private array $facts = [];

    /** @var array<int, ?Album> by import_folders.id; null for what is no album */
    private array $albumsOf = [];

    public function __construct(private readonly Albums $albums, private readonly MediaMetadata $metadata) {}

    public function begin(Import $import): void
    {
        $this->import = $import;
        $this->facts = $this->albumsOf = [];
    }

    /**
     * Have the information for these entries at hand.
     *
     * @param  iterable<ImportEntry>  $entries
     */
    public function load(iterable $entries): void
    {
        $ids = collect($entries)->pluck('info_id')->filter()->unique()->values();

        $this->facts = $ids->isEmpty() ? [] : ImportEntry::query()->whereIn('id', $ids->all())->whereNotNull('facts')->get(['id', 'facts'])
            ->mapWithKeys(fn (ImportEntry $information): array => [$information->id => $information->facts])->all();
    }

    /** When the service says the photo was taken. */
    public function takenAt(ImportEntry $entry): ?CarbonImmutable
    {
        $taken = $this->facts[$entry->info_id]['taken'] ?? null;

        return $taken === null ? null : CarbonImmutable::createFromTimestampUTC($taken);
    }

    /**
     * The date a photo that was in the account already gets, or null when
     * it keeps its own. Reads the content, so not to be called under locks.
     */
    public function dateForKnown(ImportEntry $entry, string $fileId): ?CarbonImmutable
    {
        $known = $this->takenAt($entry);
        $file = $known === null ? null : File::query()->find($fileId);

        if ($file === null || ! MediaMetadata::isMedia($file->type, $file->mime_type)) {
            return null;
        }

        $its = MediaFacts::query()->where('file_id', $fileId)->where('source_path', $file->disk_path)->first();

        // Something was known about it already, and better.
        if ($its !== null && ($its->loose ? $entry->inherited && $its->taken_at !== null : $entry->inherited || $its->taken_at !== null)) {
            return null;
        }

        try {
            $date = MediaMetadata::preferred($this->metadata->takenAtOfFile($file), $known, ! $entry->inherited);
        } catch (StoreUnavailable) {
            return null;
        }

        return $file->taken_at !== null && $date->equalTo($file->taken_at) ? null : $date;
    }

    /**
     * Write down what is known about the files, inside the caller's
     * transaction.
     *
     * @param  list<array{file: string, entry: int, info: ?int, inherited: bool, folder: ?int, taken: ?CarbonImmutable}>  $items
     */
    public function give(array $items): void
    {
        // Own facts, and those of the photo it was made from.
        $known = $dates = [[], []];

        // The same photo may come more than once, each time with something else.
        foreach ($items as ['file' => $file, 'info' => $information, 'inherited' => $inherited, 'taken' => $taken]) {
            $its = $this->facts[$information] ?? null;
            $kind = (int) $inherited;

            if ($its === null) {
                continue;
            }

            if ($inherited) {
                // The date and the place are the same; what was said about
                // the photo is not said about its edited copy.
                $its = array_intersect_key($its, ['taken' => 1, 'lat' => 1, 'lng' => 1, 'alt' => 1]);
            }

            if (isset($its['taken']) && ! isset($known[$kind][$file]['taken'])) {
                $dates[$kind][$file] = $taken;
            }

            $known[$kind][$file] = self::merge($known[$kind][$file] ?? [], $its);
        }

        $known[1] = array_diff_key($known[1], $known[0]);

        foreach ($known as $kind => $facts) {
            if ($facts !== []) {
                $this->giveFacts($facts, $kind === 1, array_filter(array_intersect_key($dates[$kind], $facts)));
            }
        }

        if ($this->import->takesAlbums()) {
            $this->fillAlbums($items);
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function merge(array $facts, array $more): array
    {
        // A place is one thing.
        return $facts + (isset($facts['lat']) ? array_diff_key($more, ['lat' => 1, 'lng' => 1, 'alt' => 1]) : $more);
    }

    /**
     * @param  array<string, array<string, mixed>>  $facts  by file
     * @param  bool  $inherited  they are those of the photos the files were made from
     * @param  array<string, CarbonImmutable>  $dates  of files that were there before
     */
    private function giveFacts(array $facts, bool $inherited, array $dates): void
    {
        $files = File::query()->whereIn('id', array_keys($facts))->media()->get(['id', 'type', 'mime_type', 'disk_path', 'is_starred'])->keyBy('id');
        $there = MediaFacts::query()->whereIn('file_id', $files->keys()->all())->get()->groupBy('file_id');
        [$rows, $placed, $starred] = [[], [], []];

        foreach ($files as $id => $file) {
            $its = $facts[$id];
            $row = [
                'taken_at' => isset($its['taken']) ? Carbon::createFromTimestamp($its['taken'], config('app.timezone')) : null,
                'gps_lat' => $its['lat'] ?? null,
                'gps_lng' => $its['lng'] ?? null,
                'gps_alt' => $its['alt'] ?? null,
                'description' => $this->import->takesFavourites() ? $its['description'] ?? null : null,
            ];

            if (isset($its['favourite']) && ! $file->is_starred && $this->import->takesFavourites()) {
                $starred[] = $id;
            }

            if (array_filter($row, static fn (mixed $value): bool => $value !== null) === []) {
                continue;
            }

            $old = $there->get($id)?->firstWhere('source_path', $file->disk_path);

            if ($inherited && $old !== null && ! $old->loose) {
                continue;
            }

            if ($old === null) {
                $rows[] = ['file_id' => $id, 'source' => $this->import->source, 'source_path' => (string) $file->disk_path, 'loose' => $inherited, ...$row, 'created_at' => now()];
            } else {
                // What it has stays, unless that only filled gaps. A place is one thing.
                $better = $old->loose && ! $inherited;
                $place = ['gps_lat' => $row['gps_lat'], 'gps_lng' => $row['gps_lng'], 'gps_alt' => $row['gps_alt']];
                $old->fill([
                    'loose' => $inherited,
                    'taken_at' => $better ? $row['taken_at'] ?? $old->taken_at : $old->taken_at ?? $row['taken_at'],
                    'description' => $better ? $row['description'] ?? $old->description : $old->description ?? $row['description'],
                    ...($better ? $row['gps_lat'] === null : $old->hasPlace()) ? [] : $place,
                ])->save();
            }

            if ($row['gps_lat'] !== null) {
                $placed[] = $id;
            }
        }

        MediaFacts::query()->insertOrIgnore($rows);

        if ($starred !== []) {
            File::query()->whereIn('id', $starred)->update(['is_starred' => true]);
        }

        foreach (array_intersect_key($dates, $files->all()) as $id => $date) {
            File::query()->whereKey($id)->toBase()->update(['taken_at' => $date]);
        }

        // Details read before without a place are read again, now with it.
        $again = $placed === [] ? [] : MediaMeta::query()->whereIn('file_id', $placed)->whereNull('gps_lat')->pluck('file_id')->all();

        if ($again !== []) {
            MediaMeta::query()->whereIn('file_id', $again)->update(['source_path' => '']);

            foreach (ThumbnailGenerator::jobsSuppressed() ? [] : $again as $id) {
                InspectMedia::dispatch($id, (string) $files[$id]->disk_path)->afterCommit();
            }
        }
    }

    /**
     * @param  list<array{file: string, entry: int, info: ?int, inherited: bool, folder: ?int, taken: ?CarbonImmutable}>  $items
     */
    private function fillAlbums(array $items): void
    {
        $about = array_values(array_unique(array_filter([...array_column($items, 'info'), ...array_column($items, 'entry')])));

        // Albums that hold only the information of a photo, or its name.
        $elsewhere = $folders = [];

        foreach ($about === [] ? [] : ImportEntry::query()->whereIn('info_id', $about)->where('kind', ImportEntry::INFO)
            ->distinct()->select(['folder_id', 'info_id'])->toBase()->cursor() as $information) {
            $elsewhere[$information->info_id][] = $information->folder_id;
        }

        foreach ($items as $item) {
            // An edited copy is in the albums that hold it, not in those of its photo.
            foreach ([$item['folder'], ...($item['inherited'] ? [] : $elsewhere[$item['info']] ?? []), ...$elsewhere[$item['entry']] ?? []] as $folder) {
                if ($folder !== null) {
                    $folders[$folder][$item['file']] = true;
                }
            }
        }

        // Always in the same order, for the locks.
        ksort($folders);

        foreach ($folders as $id => $files) {
            $album = $this->album($id);

            if ($album === null) {
                continue;
            }

            try {
                $this->albums->attach($album, array_map(strval(...), array_keys($files)));
            } catch (ModelNotFoundException) {
                $this->albumsOf[$id] = null;
            }
        }
    }

    /** The album a folder of the export becomes, made with its first photo. */
    private function album(int $folderId): ?Album
    {
        if (array_key_exists($folderId, $this->albumsOf) && ($this->albumsOf[$folderId] === null || $this->albumsOf[$folderId]->fresh() !== null)) {
            return $this->albumsOf[$folderId];
        }

        $folder = ImportFolder::query()->whereKey($folderId)->first();

        if ($folder === null || $folder->kind !== ImportFolder::ALBUM || $folder->album_name === null) {
            return $this->albumsOf[$folderId] = null;
        }

        if ($folder->album_id !== null) {
            // Deleted while the import works: nobody wants it back.
            return $this->albumsOf[$folderId] = Album::query()->ownedBy($this->import->user_id)->find($folder->album_id);
        }

        $album = $this->albums->named($this->import->user_id, $folder->album_name);
        $folder->update(['album_id' => $album->id]);

        return $this->albumsOf[$folderId] = $album;
    }
}
