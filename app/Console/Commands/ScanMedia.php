<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\MediaFacts;
use App\Models\MediaMeta;
use App\Services\Geo\ReverseGeocoder;
use App\Services\MediaInspection;
use App\Services\MediaMetadata;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fills files.taken_at for photos and videos that do not have one yet:
 * rows written before capture dates existed, or by a path that bypassed
 * the model events. Run it once after deployment and once after an import.
 *
 * With --force every photo and video is read again, and rows that are not
 * media but still carry a date are cleared, so the column ends up exactly
 * as App\Listeners\SetTakenAt would have written it.
 *
 * Only taken_at is written (no updated_at, no model events): reading a date
 * changes nothing the owner sees as an edit.
 *
 * Then the details (media_metadata: size, camera, exposure, position,
 * place, media kind; docs/photo-metadata.md) of every photo and video that
 * has no row yet, or whose content changed since its row was written. The
 * run can stop at any point (Ctrl-C, --limit) and goes on from there next
 * time. --places only works the places out again from the stored
 * positions (after the GeoNames data changed), without reading any file.
 */
class ScanMedia extends Command
{
    protected $signature = 'tidebox:media-scan
        {--force : Read the date of every photo and video again, not only of those without one}
        {--chunk=500 : Rows read per database query}
        {--limit=0 : Inspect at most this many files for details in this run (0: all)}
        {--skip-details : Only the capture dates, not the details}
        {--places : Only work the places out again from the stored positions}';

    protected $description = 'Work out the capture date and the details (EXIF / ffprobe, place) of photos and videos';

    public function handle(MediaMetadata $metadata, MediaInspection $inspection): int
    {
        if ($this->option('places')) {
            return $this->places($inspection);
        }

        $datesResult = $this->dates($metadata);

        if ($this->option('skip-details')) {
            return $datesResult;
        }

        $detailsResult = $this->details($inspection);

        return $datesResult === self::SUCCESS && $detailsResult === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }

    private function dates(MediaMetadata $metadata): int
    {
        $force = (bool) $this->option('force');
        $chunk = max(1, min(10000, (int) $this->option('chunk')));

        $query = File::query()
            ->media()
            ->when(! $force, fn (Builder $q) => $q->whereNull('taken_at'));

        $total = (clone $query)->count();

        $fromContent = 0;
        $fallback = 0;
        $written = 0;
        $unchanged = 0;
        $failed = 0;

        if ($total === 0) {
            $this->info($force ? 'There are no photos or videos.' : 'Every photo and video already has a capture date.');
        } else {
            $this->info("Reading the capture date of {$total} photo(s) and video(s)…");

            $bar = $this->output->createProgressBar($total);
            $bar->start();

            $query->select(['id', 'type', 'mime_type', 'disk_path', 'modified_at', 'created_at', 'taken_at'])
                ->chunkById($chunk, function (Collection $files) use ($metadata, $bar, &$fromContent, &$fallback, &$written, &$unchanged, &$failed) {
                    $facts = MediaFacts::query()->whereIn('file_id', $files->modelKeys())->get()->groupBy('file_id');

                    foreach ($files as $file) {
                        /** @var File $file */
                        try {
                            $date = $metadata->knownDate($file, $facts->has($file->id) ? MediaFacts::choose($facts[$file->id], $file->disk_path) : null);

                            if ($date !== null) {
                                $fromContent++;
                            } else {
                                $date = $metadata->fallbackDate($file);
                                $fallback++;
                            }

                            if ($file->taken_at !== null && $file->taken_at->equalTo($date)) {
                                $unchanged++;
                            } else {
                                File::query()->whereKey($file->getKey())->toBase()->update(['taken_at' => $date]);
                                $written++;
                            }
                        } catch (Throwable $e) {
                            report($e);
                            $failed++;
                            $this->newLine();
                            $this->error("Could not date {$file->id}: {$e->getMessage()}");
                        }

                        $bar->advance();
                    }
                }, 'id');

            $bar->finish();
            $this->newLine(2);
        }

        $cleared = 0;

        if ($force) {
            // Rows that are not (or no longer) media must not carry a date.
            $cleared = File::query()
                ->whereNotNull('taken_at')
                ->whereNotIn('id', File::query()->media()->select('id'))
                ->toBase()
                ->update(['taken_at' => null]);
        }

        $this->table(['Result', 'Rows'], [
            ['Checked', $total],
            ['Date read from the file (EXIF / ffprobe), or that came with it', $fromContent],
            ['No date in the file: modification date used', $fallback],
            ['Date written', $written],
            ['Date already correct', $unchanged],
            ['Failed', $failed],
            ...($force ? [['Dates cleared on non-media rows', $cleared]] : []),
        ]);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Rows of media_metadata for the photos and videos that have none, or
     * whose content changed since theirs was written (--force: all).
     */
    private function details(MediaInspection $inspection): int
    {
        $force = (bool) $this->option('force');
        $chunk = max(1, min(2000, (int) $this->option('chunk')));
        $limit = max(0, (int) $this->option('limit'));

        $query = File::query()
            ->media()
            ->whereNotNull('files.disk_path')
            ->when(! $force, fn (Builder $q) => $q->where(function (Builder $pending): void {
                $pending->whereNotExists(fn (QueryBuilder $row) => $row->select(DB::raw(1))
                    ->from('media_metadata')
                    ->whereColumn('media_metadata.file_id', 'files.id'))
                    ->orWhereExists(fn (QueryBuilder $row) => $row->select(DB::raw(1))
                        ->from('media_metadata')
                        ->whereColumn('media_metadata.file_id', 'files.id')
                        ->whereColumn('media_metadata.source_path', '<>', 'files.disk_path'));
            }));

        $pending = (clone $query)->count();
        $total = $limit > 0 ? min($limit, $pending) : $pending;

        if ($total === 0) {
            $this->info('Every photo and video already has its details.');

            return self::SUCCESS;
        }

        if (! app(ReverseGeocoder::class)->available()) {
            $this->warn('The GeoNames data (resources/geo) is missing: no places will be set.');
        }

        $this->info("Reading the details of {$total} photo(s) and video(s)".($total < $pending ? " ({$pending} pending)" : '').'…');

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $done = 0;
        $skipped = 0;
        $failed = 0;
        $placed = 0;

        $query->select(['files.id', 'files.type', 'files.mime_type', 'files.disk_path', 'files.name', 'files.parent_id'])
            ->chunkById($chunk, function (Collection $files) use ($inspection, $bar, $total, &$done, &$skipped, &$failed, &$placed) {
                $parents = File::query()
                    ->whereIn('id', $files->pluck('parent_id')->filter()->unique()->values()->all())
                    ->pluck('name', 'id');

                foreach ($files as $file) {
                    /** @var File $file */
                    if ($done + $skipped + $failed >= $total) {
                        return false;
                    }

                    try {
                        $row = $inspection->inspect($file, $file->parent_id ? ($parents[$file->parent_id] ?? null) : null);

                        if ($row === null) {
                            $skipped++;
                        } else {
                            $done++;
                            $placed += $row->place_id !== null ? 1 : 0;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $failed++;
                        $this->newLine();
                        $this->error("Could not inspect {$file->id}: {$e->getMessage()}");
                    }

                    $bar->advance();
                }

                return true;
            }, 'files.id', 'id');

        $bar->finish();
        $this->newLine(2);

        $this->table(['Details', 'Rows'], [
            ['Inspected', $done],
            ['With a place', $placed],
            ['Content not on this machine', $skipped],
            ['Failed', $failed],
            ['Still pending', max(0, $pending - $done - $failed - $skipped)],
        ]);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Work the places out again from the stored positions. */
    private function places(MediaInspection $inspection): int
    {
        $total = MediaMeta::query()->whereNotNull('gps_lat')->whereNotNull('gps_lng')->count();
        $changed = 0;

        $this->info("Placing {$total} geotagged photo(s) and video(s)…");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        MediaMeta::query()
            ->whereNotNull('gps_lat')
            ->whereNotNull('gps_lng')
            ->select(['file_id', 'gps_lat', 'gps_lng', 'place_id'])
            ->chunkById(1000, function (Collection $rows) use ($inspection, $bar, &$changed) {
                foreach ($rows as $row) {
                    /** @var MediaMeta $row */
                    $place = $inspection->place($row->gps_lat, $row->gps_lng);
                    MediaMeta::query()->whereKey($row->file_id)->toBase()->update($place);
                    $changed += $place['place_id'] !== $row->place_id ? 1 : 0;
                    $bar->advance();
                }
            }, 'file_id');

        $bar->finish();
        $this->newLine(2);
        $this->info("{$changed} place(s) changed.");

        return self::SUCCESS;
    }
}
