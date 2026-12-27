<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesAccount;
use App\Exceptions\Files\InvalidFileName;
use App\Models\Import;
use App\Models\ImportArchive;
use App\Models\ImportEntry;
use App\Services\BlobStore;
use App\Services\Import\AnotherAtWork;
use App\Services\Import\ArchiveLayout;
use App\Services\Import\ImportRefused;
use App\Services\Import\Imports;
use App\Services\Import\StopImport;
use App\Services\ThumbnailGenerator;
use App\Services\TreeImporter;
use App\Support\QuotaGuard;
use App\Support\TerminalText;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Imports ZIP archives that are on this server (exports of other clouds)
 * with the engine of App\Services\Import: the archives are read first, then
 * what they hold is stored. tidebox:import hands over to it when it is
 * given a ZIP or --from.
 *
 * Interrupted (Ctrl+C, a restart, a crash), the same command goes on where
 * it was. Run again after the end, it stores only what is missing.
 */
class ImportArchives extends Command
{
    use ResolvesAccount;

    protected $signature = 'tidebox:import-archives
        {source* : A ZIP, or the parts of one export: several ZIPs, or the directory they are in}
        {--user= : Account that receives the files (e-mail or id); may be left out when there is only one}
        {--from= : What made the archives: zip (any program or service; the default), google (Takeout) or icloud}
        {--into= : Tidebox folder to import into (default: a folder in "Imported")}
        {--skip-known-photos : Do not store photos and videos whose content the account already has (always so for google and icloud)}
        {--skip-archived : Do not import what is in the archive of Google Photos (what is in its trash never is)}
        {--with-hidden : Also import the photos that are hidden in iCloud, which here are seen among the others}
        {--dry-run : Only read the archives and say what they hold}
        {--restart : Forget an interrupted import of these archives instead of going on with it}
        {--ignore-quota : Do not apply the storage quota to this import}';

    protected $description = 'Import ZIP archives of this server into an account (goes on where it was when interrupted)';

    private const STEP_SECONDS = 10.0;

    private const FAILED_LISTED = 50;

    private bool $stopSignal = false;

    public function handle(Imports $imports, BlobStore $blobs): int
    {
        $source = strtolower(trim((string) ($this->option('from') ?? Import::ZIP)));

        if (! in_array($source, Import::SOURCES, true)) {
            $this->error('--from must be zip, google or icloud.');

            return self::FAILURE;
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->error('Do not run the import as root: the blobs would belong to root and the application could not read or remove them.');

            return self::FAILURE;
        }

        $user = $this->resolveAccount();

        if ($user === null) {
            return self::FAILURE;
        }

        $target = null;

        if ((string) $this->option('into') !== '') {
            try {
                $segments = TreeImporter::intoSegments((string) $this->option('into'));
            } catch (InvalidFileName $e) {
                $this->error('--into is not a valid Tidebox path: '.self::shown($e->getMessage()));

                return self::FAILURE;
            }

            $target = '/'.implode('/', $segments);
        }

        $paths = [];

        foreach ((array) $this->argument('source') as $argument) {
            $found = self::archives($argument);

            if ($found === []) {
                $this->error(match (true) {
                    ! file_exists($argument) => 'There is nothing at '.self::shown($argument).'.',
                    ! is_readable($argument) => self::shown($argument).' cannot be read by this user.',
                    default => 'There is no ZIP archive in '.self::shown($argument).'.',
                });

                return self::FAILURE;
            }

            array_push($paths, ...$found);
        }

        // The same order whichever way they are given: an interrupted import is found by it.
        sort($paths);
        natcasesort($paths);
        $paths = array_values(array_unique($paths));

        if (($closed = Arr::first($paths, static fn (string $path): bool => ! is_readable($path))) !== null) {
            $this->error(self::shown($closed).' cannot be read by this user.');

            return self::FAILURE;
        }

        // In Docker the log goes to this very terminal, which is told the same below.
        if (config('logging.default') === 'stderr') {
            config(['logging.channels.stderr.level' => 'error']);
            Log::forgetChannel('stderr');
        }

        $service = $this->option('from') === null ? ArchiveLayout::madeBy(array_map(basename(...), $paths)) : null;

        if ($service !== null) {
            $this->error($service === Import::GOOGLE ? 'These look like an export of Google (Takeout).' : 'These look like an export of iCloud.');
            $this->line("Give --from={$service} to keep the dates and the albums of the photos, or --from=zip to import the files just as they are in the archives.");

            return self::FAILURE;
        }

        try {
            $blobs->assertAvailable();
        } catch (Throwable $e) {
            $this->error('The blob store is not available (is the volume mounted?): '.self::shown($e->getMessage()));

            return self::FAILURE;
        }

        if ($this->option('ignore-quota')) {
            // For this process only: every quota check goes through QuotaGuard.
            QuotaGuard::ignore();
        }

        $this->trapSignals();

        try {
            // Thumbnails are left to the nightly run, as in tidebox:import.
            return ThumbnailGenerator::withoutJobs(fn (): int => $this->import($imports, (int) $user->getKey(), $source, $paths, $target));
        } catch (ImportRefused $e) {
            $this->error(self::shown($e->getMessage()));

            return self::FAILURE;
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function import(Imports $imports, int $userId, string $source, array $paths, ?string $target): int
    {
        $dry = (bool) $this->option('dry-run');
        $import = $dry ? null : $this->interrupted($imports, $userId, $source, $paths, $target);

        $import ??= $imports->create(
            $userId,
            $source,
            $paths,
            [
                ...($this->option('skip-known-photos') ? ['skip_known_media' => true] : []),
                'archived_photos' => $this->takesHidden($source),
            ],
            $target,
            Import::CONSOLE,
        );

        // $import is null once somebody ends the work.
        $made = $import;

        try {
            if ($import->status === Import::CHECKING) {
                $this->line('Reading the archives…');
                $import = $this->work($imports, $import);

                if ($import === null) {
                    return self::FAILURE;
                }
            }

            if ($import->checked_at !== null || $import->status === Import::FAILED) {
                $this->describe($import, $imports);
            }

            if ($dry && $import->status === Import::STOPPED) {
                $this->error('The archives could not be read: '.self::shown(trim($import->error_code.'. '.$import->error)));

                return self::FAILURE;
            }

            if ($dry || $import->status === Import::FAILED) {
                return $this->reportFailed($import) || $import->status === Import::FAILED ? self::FAILURE : self::SUCCESS;
            }

            if ($import->status === Import::READY) {
                $import = $imports->start($import);
            }

            if ($import->status === Import::RUNNING) {
                $this->line('Storing into '.self::shown($import->target).'. Ctrl+C stops; the same command goes on.');
                $import = $this->work($imports, $import);
            }

            return $import === null ? self::FAILURE : $this->report($import);
        } finally {
            if ($dry) {
                $imports->remove($made);
            }
        }
    }

    /** Work step by step until the import needs nothing more from us; null after saying why it ended early. */
    private function work(Imports $imports, Import $import): ?Import
    {
        $status = $import->status;
        $waits = false;

        while ($import->status === $status) {
            try {
                $next = $this->stopSignal ? $import : $imports->step($import, self::STEP_SECONDS, fn (): bool => $this->stopSignal);
            } catch (AnotherAtWork) {
                if (! $waits) {
                    $this->line('Another import of this account is at work: this one waits for its turn.');
                }

                $waits = true;
                sleep(2);

                continue;
            }

            if ($next === null) {
                $this->error('The import was stopped or taken over by another process.');

                return null;
            }

            $import = $next;
            $this->progress($import);

            if ($this->stopSignal && ($import->isActive() || $import->error_code === StopImport::INTERRUPTED)) {
                if ($import->isActive()) {
                    $imports->stop($import);
                }

                $this->warn($this->option('dry-run') ? 'Interrupted.' : 'Interrupted. Run the same command again to continue.');

                return null;
            }
        }

        return $import;
    }

    private function progress(Import $import): void
    {
        if ($import->checked_at === null && isset($import->found['information'])) {
            $this->line(sprintf(
                '<comment>[%s]</comment> %s of %s information files read',
                date('H:i:s'),
                Number::format($import->found['information_read']),
                Number::format($import->found['information']),
            ));

            return;
        }

        $this->line($import->checked_at === null
            ? sprintf('<comment>[%s]</comment> %s files found', date('H:i:s'), Number::format($import->files_total))
            : sprintf(
                '<comment>[%s]</comment> %s of %s files, %s of %s; %s stored, %s already there, %s not imported',
                date('H:i:s'),
                Number::format($import->files_stored + $import->files_known + $import->files_failed),
                Number::format($import->files_total),
                Number::fileSize($import->bytes_done, 1),
                Number::fileSize($import->bytes_total, 1),
                Number::format($import->files_stored),
                Number::format($import->files_known),
                Number::format($import->files_failed),
            ));
    }

    private function describe(Import $import, Imports $imports): void
    {
        $archives = $import->archives()->get();

        foreach ($archives as $archive) {
            $this->components->twoColumnDetail(
                self::shown($archive->name),
                $archive->status === ImportArchive::FAILED
                    ? '<error>'.self::shown((string) $archive->error_code).'</error>'
                    : Number::format($archive->entries).' entries, '.Number::fileSize($archive->bytes, 1),
            );
        }

        foreach (ArchiveLayout::missingParts($archives->pluck('name')) as $name) {
            $this->warn('Missing? '.self::shown($name));
        }

        if ($import->status === Import::FAILED) {
            $this->error('None of the archives can be read.');

            return;
        }

        $room = $imports->room($import);

        foreach ([
            'Into' => $import->target,
            'Files' => Number::format($import->files_total).' ('.Number::fileSize($import->bytes_total, 1).')',
            'Seem to be there already' => Number::format($import->files_likely).' ('.Number::fileSize($import->bytes_likely, 1).')',
            'Left out (system files, links)' => Number::format($import->files_ignored),
            'Cannot be imported' => Number::format($import->files_failed),
            'Space needed' => Number::fileSize($room['needed'], 1),
            'Space left' => $room['quota'] === null && $room['disk'] === null
                ? '-'
                : Number::fileSize(min(array_filter([$room['quota'], $room['disk']], fn ($bytes) => $bytes !== null)), 1),
        ] as $label => $value) {
            $this->components->twoColumnDetail($label, self::shown($value));
        }

        $this->describePhotos($import);
    }

    /** Whether to import what the service keeps out of sight. */
    private function takesHidden(string $source): bool
    {
        return $source === Import::ICLOUD ? (bool) $this->option('with-hidden') : ! $this->option('skip-archived');
    }

    /** What was found out about a photo library. */
    private function describePhotos(Import $import): void
    {
        $found = $import->found ?? [];
        $icloud = $import->source === Import::ICLOUD;

        if (($found['unreadable_information'] ?? 0) > 0) {
            $this->warn(Number::format($found['unreadable_information']).($icloud
                ? ' list(s) of photos cannot be read. The photos in them come without date, star and album, and hidden ones are not told from the others. Download that part again.'
                : ' information file(s) are damaged. The photos they are about come without date, place and album. Download that part again.'));
        }

        if (($found['photos'] ?? 0) + ($found['trashed'] ?? 0) + ($found['lone_information'] ?? 0) === 0) {
            return;
        }

        foreach ([
            'Photos and videos, each counted once' => $found['photos'],
            $icloud ? 'Without a date in the lists' : 'Without information (date, place)' => $found['without_information'],
            'Albums' => $found['albums'],
            ($icloud ? 'Hidden' : 'In the archive of the service').($import->takesArchived() ? '' : ' (not imported)') => $found['archived'],
            'In its trash (not imported)' => $found['trashed'],
            ...($icloud ? ['Memories (not imported)' => $found['memories']] : []),
        ] as $label => $value) {
            $this->components->twoColumnDetail($label, Number::format($value));
        }

        if (($found['maybe_hidden'] ?? 0) > 0) {
            $this->warn(Number::format($found['maybe_hidden']).' photo(s) may be hidden ones: they have the same name as one, or a list is not clear about it. They are counted, and treated, as hidden.');
        }

        if (($found['unsure_in_albums'] ?? 0) > 0) {
            $this->warn(Number::format($found['unsure_in_albums']).' photo(s) of albums were not found, or several have the same name. The lists of those albums are imported as ordinary files.');
        }

        if ($icloud && $found['lone_information'] > 0) {
            $this->warn(Number::format($found['lone_information']).' photo(s) in the lists were not found in these archives. A part may be missing. Those lists are imported as ordinary files.');
        } elseif ($found['lone_information'] > 0) {
            $this->warn(Number::format($found['lone_information']).' information file(s) are about photos that were not found in these archives. A part may be missing. They are imported as ordinary files.');
        }
    }

    private function report(Import $import): int
    {
        $this->newLine();

        foreach ([
            'Stored' => Number::format($import->files_stored).' ('.Number::fileSize($import->bytes_stored, 1).')',
            'Already there' => Number::format($import->files_known),
            'Not imported' => Number::format($import->files_failed),
        ] as $label => $value) {
            $this->components->twoColumnDetail($label, $value);
        }

        $failed = $this->reportFailed($import);

        if ($import->status !== Import::DONE) {
            $this->error('The import stopped: '.self::shown(trim($import->error_code.'. '.$import->error)).' Run the same command again to continue once that is solved.');

            return self::FAILURE;
        }

        $this->info('Import finished.');

        if ($import->files_stored > 0) {
            $run = config('tidebox.ml.docker') ? 'docker compose run --rm --no-deps app php artisan' : 'php artisan';
            $this->line("Thumbnails are made by the nightly tidebox:thumbs (now: {$run} tidebox:thumbs), places and camera details by tidebox:media-scan.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** List what was not imported; whether there was anything. */
    private function reportFailed(Import $import): bool
    {
        $archives = $import->archives()->where('status', ImportArchive::FAILED)->get();

        foreach ($archives as $archive) {
            $this->error('Not imported, the whole archive ('.self::shown((string) $archive->error_code).'): '.self::shown($archive->name));
        }

        $failed = ImportEntry::query()->where('import_id', $import->id)->where('state', ImportEntry::FAILED)->orderBy('id')->limit(self::FAILED_LISTED)->get();

        foreach ($failed as $entry) {
            $this->line('<comment>'.self::shown((string) $entry->error_code).'</comment> '.self::shown($entry->path));
        }

        if ($import->files_failed > $failed->count()) {
            $this->line('… and '.Number::format($import->files_failed - $failed->count()).' more.');
        }

        return $archives->isNotEmpty() || $import->files_failed > 0;
    }

    /**
     * An import of the same archives that this command left unfinished,
     * ready to go on.
     *
     * @param  list<string>  $paths
     */
    private function interrupted(Imports $imports, int $userId, string $source, array $paths, ?string $target): ?Import
    {
        $candidates = Import::query()
            ->where('user_id', $userId)
            ->where('runner', Import::CONSOLE)
            ->where('source', $source)
            ->whereIn('status', [Import::CHECKING, Import::READY, Import::RUNNING, Import::STOPPED])
            ->when($target !== null, fn ($query) => $query->where('target', $target))
            ->latest()
            ->get();

        foreach ($candidates as $import) {
            $same = $import->archives()->pluck('path')->all() === $paths
                && $import->archives()->get()->every(fn (ImportArchive $archive): bool => @filesize((string) $archive->path) === $archive->size && @filemtime((string) $archive->path) === $archive->mtime);

            if (! $same) {
                continue;
            }

            if ($this->option('restart')) {
                $imports->remove($import);

                continue;
            }

            if ($import->isActive() && $import->heartbeat_at?->gt(now()->subMinute()) && $import->step_started_at !== null
                && ! $this->confirm('Another process seems to be working on this import. Take over?', false)) {
                throw new ImportRefused(ImportRefused::BUSY, 'Another process seems to be working on this import. If it was killed, run the same command again after '
                    .$import->heartbeat_at->addMinute()->setTimezone(config('tidebox.media_timezone'))->format('H:i').'.');
            }

            $this->line('Going on with the import of '.$import->created_at->toDateTimeString().'.');

            if ($this->option('skip-known-photos') && ! $import->skipsKnownMedia()) {
                $import->update(['options' => [...$import->options, 'skip_known_media' => true]]);
            }

            if ($import->started_at === null) {
                $import->update(['options' => [...$import->options, 'archived_photos' => $this->takesHidden($source)]]);
            } elseif (($this->option('skip-archived') || $this->option('with-hidden')) && $import->takesArchived() !== $this->takesHidden($source)) {
                $this->warn('--skip-archived and --with-hidden have no effect on an import that has begun. Give --restart to begin again.');
            }

            return $import->status === Import::STOPPED ? $imports->resume($import) : $import;
        }

        return null;
    }

    /**
     * The archive an argument names, or those in the directory it names.
     *
     * @return list<string>
     */
    private static function archives(string $argument): array
    {
        $path = realpath($argument);

        if ($path === false) {
            return [];
        }

        if (is_file($path)) {
            return [$path];
        }

        $found = [];

        foreach (@scandir($path) ?: [] as $name) {
            if (preg_match('/\.zip\z/i', $name) === 1 && ! str_starts_with($name, '.') && is_file($path.DIRECTORY_SEPARATOR.$name)) {
                $found[] = (string) realpath($path.DIRECTORY_SEPARATOR.$name);
            }
        }

        return $found;
    }

    /** Text from an archive, as it can be printed. */
    private static function shown(string $text): string
    {
        return OutputFormatter::escape(TerminalText::safe($text));
    }

    private function trapSignals(): void
    {
        if (! defined('SIGINT') || ! defined('SIGTERM')) {
            return;
        }

        $this->trap([SIGINT, SIGTERM], function (): void {
            $this->stopSignal = true;
            $this->line('Stopping…');
        });
    }
}
