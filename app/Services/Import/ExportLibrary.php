<?php

namespace App\Services\Import;

use App\Models\Import;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Makes sense of the photo library in an export, once every archive and
 * every information file in them was read: a photo and what is known about
 * it may be in different archives. One class for each service.
 *
 * Works on import_entries and import_folders only. Every part may be done
 * again after an interruption: it comes to the same result.
 */
abstract class ExportLibrary
{
    protected const PAGE = 500;

    /** Dates before it cannot be written into a ZIP or on some disks. */
    private const EARLIEST_FILE_DATE = 315532800;

    private const FOLDERS_MAX = 20000;

    protected Import $import;

    /** @var Closure(Closure): void runs its argument in a transaction that commits while the import is ours */
    protected Closure $commit;

    /** @var Closure(): void says that the import is being worked on */
    protected Closure $beat;

    /**
     * @param  Closure(Closure): void  $commit
     * @param  Closure(): void  $beat
     */
    public function of(Import $import, Closure $commit, Closure $beat): static
    {
        [$this->import, $this->commit, $this->beat] = [$import, $commit, $beat];

        return $this;
    }

    /** An export with more folders than that is no photo library, or not one of a person. */
    public function isTooLarge(): bool
    {
        return ImportFolder::query()->where('import_id', $this->import->id)->count() > self::FOLDERS_MAX;
    }

    /** Take everything as the files they are. */
    abstract public function giveUp(): void;

    /**
     * Everything that takes the whole library. Returns the counts for
     * imports.found.
     *
     * Each step decides by what the ones before it wrote, and changes what
     * they went by: once it is done it is not done again after an
     * interruption (imports.arranged). One that was interrupted itself is,
     * and comes to the same result.
     *
     * @return array<string, int>
     */
    public function arrange(): array
    {
        foreach ($this->steps() as $done => $step) {
            if ($this->import->arranged > $done) {
                continue;
            }

            ($this->beat)();
            $step();
            ($this->commit)(fn () => Import::query()->whereKey($this->import->id)->update(['arranged' => $done + 1]));
            $this->import->forceFill(['arranged' => $done + 1])->syncOriginalAttribute('arranged');
        }

        return $this->found();
    }

    /** @return list<Closure(): void> */
    abstract protected function steps(): array;

    /** @return array<string, int> */
    abstract protected function found(): array;

    /** The date the file of a photo gets when it was taken then. */
    protected static function fileDate(?int $taken): ?Carbon
    {
        return $taken === null || $taken < self::EARLIEST_FILE_DATE ? null : Carbon::createFromTimestamp($taken, config('app.timezone'));
    }

    protected static function hidden(?string $mark): int
    {
        return match ($mark) {
            ImportEntry::TRASHED => 2,
            ImportEntry::ARCHIVED => 1,
            default => 0,
        };
    }

    /**
     * Each photo once, however often it is in the export.
     *
     * @param  Builder<ImportEntry>  $photos
     */
    protected static function countOnce(Builder $photos): int
    {
        return DB::query()->fromSub($photos->select(['crc32', 'size'])->distinct(), 'photos')->count();
    }

    /** @return Closure(QueryBuilder): QueryBuilder a subquery with the ids of the folders of these kinds */
    protected function folders(string ...$kinds): Closure
    {
        return fn (QueryBuilder $query): QueryBuilder => $query->select('id')->from('import_folders')
            ->where('import_id', $this->import->id)->whereIn('kind', $kinds);
    }

    /** @return Builder<ImportEntry> */
    protected function entries(): Builder
    {
        return ImportEntry::query()->where('import_id', $this->import->id);
    }

    /** @return Builder<ImportEntry> the files that are to be stored */
    protected function files(): Builder
    {
        return $this->entries()->where('kind', ImportEntry::FILE)->where('state', ImportEntry::WAITING);
    }

    /** @return Builder<ImportEntry> */
    protected function information(): Builder
    {
        return $this->entries()->where('kind', ImportEntry::INFO);
    }
}
