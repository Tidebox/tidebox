<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesAccount;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\NameConflict;
use App\Models\File;
use App\Services\BlobStore;
use App\Services\ImportOptions;
use App\Services\TreeImporter;
use App\Support\QuotaGuard;
use App\Support\TerminalText;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Imports a directory tree of this machine (the Seafile export, an old
 * disk, any folder) into an account. See App\Services\TreeImporter for
 * how the walk, the idempotency rule and the crash-safe move work.
 *
 *   php artisan tidebox:import /mnt/export --into=/Seafile --dry-run
 *   php artisan tidebox:import /mnt/export --into=/Seafile
 *   php artisan tidebox:import /mnt/export --into=/Seafile --mode=move --prune-empty-dirs
 *
 * Before a real run the tree is measured once (what would be added) and
 * the run is refused when the disk or the quota cannot take it. One
 * import runs at a time; while it runs, tidebox:fsck does not delete
 * orphans. Ctrl+C (or SIGTERM) finishes the current file and batch and
 * stops; running the command again continues where it stopped.
 *
 * Every event goes to storage/logs/import-<time>.log; warnings and errors
 * are also printed. Exit code 1 on any error or interruption.
 *
 * To verify an import, compare the manifests:
 *
 *   deploy/manifest-fs.sh /mnt/export > before.txt     (before a move!)
 *   php artisan tidebox:manifest --path=/Seafile --out=after.txt
 *   diff before.txt after.txt
 */
class ImportTree extends Command
{
    use ResolvesAccount;

    protected $signature = 'tidebox:import
        {source* : Directory to import (for example the Seafile export), or ZIP archives}
        {--user= : Account that receives the files (e-mail or id); may be left out when there is only one}
        {--into=/ : Tidebox folder to import into, e.g. /Seafile (missing folders are created)}
        {--from= : The source is the ZIP archives another service gave: zip, google (Takeout) or icloud; see tidebox:import-archives}
        {--mode=copy : copy (the source is not touched) or move (each source file is removed once it is safely in Tidebox)}
        {--on-conflict=skip : A different file with the same name exists: skip, replace (the old content becomes a version) or rename ("name (2).ext")}
        {--exclude=* : Also leave out entries matching this pattern (repeatable; a pattern containing "/" is matched against the path relative to the source)}
        {--dry-run : Only report what would happen; nothing is written}
        {--checksum : Count a file as already imported only when its SHA-256 matches (reads every candidate) instead of comparing size and modification time}
        {--prune-empty-dirs : With --mode=move: remove the source directories that end up empty}
        {--ignore-quota : Do not apply the storage quota to this import}';

    protected $description = 'Import a directory tree into an account (keeps modification times, records checksums, safe to run again)';

    /** Warnings and errors printed on the console; the rest are only in the log. */
    private const CONSOLE_EVENTS_MAX = 200;

    private const PROGRESS_SECONDS = 15;

    /** The cache lock outlives a crashed run by at most this long. */
    private const CACHE_LOCK_SECONDS = 3600;

    private const CACHE_LOCK_REFRESH_SECONDS = 600;

    private const LOCK_FILE = '.import.lock';

    /** @var resource|null */
    private $logHandle = null;

    private string $logPath = '';

    private int $consoleEvents = 0;

    private int $hiddenEvents = 0;

    private bool $stopSignal = false;

    private float $lastProgress = 0.0;

    private float $lastLockRefresh = 0.0;

    private ?Lock $cacheLock = null;

    /** @var resource|null */
    private $fileLock = null;

    private ?TreeImporter $importer = null;

    public function handle(BlobStore $blobs, TreeImporter $importer): int
    {
        $sources = (array) $this->argument('source');

        if ($this->option('from') !== null || array_filter($sources, is_file(...)) !== []) {
            return $this->importArchives($sources);
        }

        if (count($sources) > 1) {
            $this->error('One directory at a time, please: this one was given '.count($sources).'.');

            return self::FAILURE;
        }

        $this->importer = $importer;
        $this->lastProgress = microtime(true);

        $mode = strtolower(trim((string) $this->option('mode')));
        $policy = strtolower(trim((string) $this->option('on-conflict')));

        if (! in_array($mode, ImportOptions::MODES, true)) {
            $this->error('--mode must be copy or move.');

            return self::FAILURE;
        }

        if (! in_array($policy, ImportOptions::POLICIES, true)) {
            $this->error('--on-conflict must be skip, replace or rename.');

            return self::FAILURE;
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->error('Do not run the import as root: the blobs would belong to root and the application could not read or remove them.');
            $this->line('Run it as the user the application runs as (e.g. sudo -u cloudspace php artisan tidebox:import ...).');

            return self::FAILURE;
        }

        $user = $this->resolveAccount();

        if ($user === null) {
            return self::FAILURE;
        }

        $into = (string) ($this->option('into') ?? '/');

        try {
            $segments = TreeImporter::intoSegments($into);
        } catch (InvalidFileName $e) {
            $this->error('--into is not a valid Tidebox path: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        try {
            $blobs->assertAvailable();
        } catch (Throwable $e) {
            $this->error('The blob store is not available (is the volume mounted?): '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $source = $this->resolveSource($blobs);

        if ($source === null) {
            return self::FAILURE;
        }

        $prune = (bool) $this->option('prune-empty-dirs');

        if ($prune && $mode !== ImportOptions::MOVE) {
            $this->warn('--prune-empty-dirs only applies to --mode=move; the source is not touched in copy mode.');
            $prune = false;
        }

        $excludes = array_values(array_filter(
            array_map(fn ($pattern) => trim((string) $pattern), (array) $this->option('exclude')),
            fn (string $pattern) => $pattern !== '',
        ));

        $options = new ImportOptions(
            userId: (int) $user->getKey(),
            source: $source,
            into: '/'.implode('/', $segments),
            mode: $mode,
            onConflict: $policy,
            excludes: $excludes,
            dryRun: (bool) $this->option('dry-run'),
            checksum: (bool) $this->option('checksum'),
            pruneEmptyDirs: $prune,
        );

        if (! $this->openLog($options)) {
            return self::FAILURE;
        }

        $this->trapSignals();

        try {
            $this->line(sprintf(
                '%s <info>%s</info> into <info>%s</info> of <info>%s</info> (%s mode, conflicts: %s).',
                $options->dryRun ? 'Dry run: importing' : 'Importing',
                OutputFormatter::escape($source),
                OutputFormatter::escape($options->into),
                OutputFormatter::escape((string) $user->email),
                $mode,
                $policy,
            ));
            $this->line('Log: '.OutputFormatter::escape($this->logPath));

            if (($archives = count(preg_grep('/\.zip\z/i', @scandir($source) ?: []) ?: [])) > 0) {
                $this->warn(Number::format($archives).' ZIP archive(s) in this folder are imported as they are. To import what is in them, give --from=google, --from=icloud or --from=zip.');
            }

            return $options->dryRun ? $this->dryRun($options) : $this->import($options, $blobs);
        } catch (InvalidFileName|NameConflict $e) {
            $this->writeLog('error', 'fatal', '', $e->getMessage());
            $this->error('The target folder cannot be used: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->writeLog('error', 'fatal', '', get_class($e).': '.$e->getMessage());

            throw $e;
        } finally {
            $this->closeLog();
        }
    }

    /** ZIP archives are read as they are, by another engine (App\Services\Import). */
    /** @param  list<string>  $sources */
    private function importArchives(array $sources): int
    {
        foreach (['mode', 'on-conflict', 'exclude', 'checksum', 'prune-empty-dirs'] as $option) {
            if ($this->input->hasParameterOption('--'.$option)) {
                $this->error("--{$option} does not apply to archives: they are never changed, and nothing that exists is replaced.");

                return self::FAILURE;
            }
        }

        return $this->call('tidebox:import-archives', array_filter([
            'source' => $sources,
            '--from' => $this->option('from'),
            '--user' => $this->option('user'),
            '--into' => $this->input->hasParameterOption('--into') ? $this->option('into') : null,
            '--dry-run' => (bool) $this->option('dry-run'),
            '--ignore-quota' => (bool) $this->option('ignore-quota'),
        ], static fn ($value): bool => $value !== null && $value !== false));
    }

    private function dryRun(ImportOptions $options): int
    {
        $stats = $this->importer->run($options, $this->logger(), $this->stopper());

        $this->report($stats, $options);

        return $this->exitCode($stats);
    }

    private function import(ImportOptions $options, BlobStore $blobs): int
    {
        if ($refusal = $this->acquireLocks($blobs)) {
            $this->error($refusal);
            $this->writeLog('error', 'refused', '', $refusal);

            return self::FAILURE;
        }

        try {
            if ($this->option('ignore-quota')) {
                // For this process only: every quota check goes through QuotaGuard.
                QuotaGuard::ignore();
            }

            $this->line('Measuring what the import will add…');

            // A move removes the source: keep a record of what it held, in
            // the format of tidebox:manifest (without checksums).
            $sourceManifest = [];
            $collect = $options->moves()
                ? function (string $path, int $size, int $mtime) use (&$sourceManifest): void {
                    $sourceManifest[] = $path."\t".$size."\t".$mtime;
                }
            : null;

            // Size and time only: an estimate that never under-counts.
            $plan = $this->importer->run($options->asPlan(false), null, $this->stopper(quiet: true), $collect);

            if ($plan['interrupted']) {
                $this->warn('Interrupted before anything was imported.');

                return self::FAILURE;
            }

            if ($options->moves() && ! $this->writeSourceManifest($sourceManifest)) {
                return self::FAILURE;
            }

            // The closure holds a reference: drop both to free the list.
            $collect = null;
            $sourceManifest = [];

            if ($refusal = $this->planRefusal($plan, $options, $blobs)) {
                $this->error($refusal);
                $this->writeLog('error', 'refused', '', $refusal);

                return self::FAILURE;
            }

            $this->line(sprintf(
                'About %s files (%s) to store, %s already there. Starting.',
                Number::format($plan['created'] + $plan['replaced'] + $plan['renamed']),
                Number::fileSize($plan['bytes_new'], 1),
                Number::format($plan['already']),
            ));

            $this->lastProgress = microtime(true);
            $stats = $this->importer->run($options, $this->logger(), $this->stopper());
        } finally {
            $this->releaseLocks();
        }

        $this->report($stats, $options);

        return $this->exitCode($stats);
    }

    /**
     * Why the measured import cannot run, or null.
     *
     * @param  array<string, mixed>  $plan
     */
    private function planRefusal(array $plan, ImportOptions $options, BlobStore $blobs): ?string
    {
        $needed = (int) $plan['bytes_new'];

        // A move on one filesystem adds no bytes to the disk.
        if (! $options->moves() || ! $plan['linkable']) {
            $room = $blobs->writableBytes();

            if ($room !== null && $needed > $room) {
                return sprintf(
                    'Not enough free space: the import needs about %s, the store has %s above its reserve (tidebox.min_free_disk_bytes).',
                    Number::fileSize($needed, 1),
                    Number::fileSize($room, 1),
                );
            }
        }

        $left = QuotaGuard::remaining($options->userId);

        if ($left !== null && $needed > $left) {
            return sprintf(
                'The import (about %s) does not fit in the storage quota (%s used of %s). Raise the allocation (Settings > Storage, TIDEBOX_STORAGE_QUOTA) or the account\'s quota (tidebox:user --quota), or run with --ignore-quota.',
                Number::fileSize($needed, 1),
                Number::fileSize(File::storageUsed($options->userId), 1),
                Number::fileSize(QuotaGuard::limit($options->userId), 1),
            );
        }

        return null;
    }

    /**
     * The absolute source directory, or null after saying why it cannot
     * be imported.
     */
    private function resolveSource(BlobStore $blobs): ?string
    {
        $argument = (string) ((array) $this->argument('source'))[0];
        $source = realpath($argument);

        if ($source === false || ! is_dir($source)) {
            $this->error(OutputFormatter::escape($argument).' is not a directory.');

            return null;
        }

        if (! is_readable($source) || ! is_executable($source)) {
            $this->error(OutputFormatter::escape($source).' cannot be read by this user.');

            return null;
        }

        $protected = ['the application' => base_path()];

        if ($blobs->isLocal()) {
            $protected['the blob store'] = $blobs->disk()->path('');
        }

        try {
            $protected['the scratch directory'] = $blobs->tmpRoot();
        } catch (Throwable) {
            // Not configured.
        }

        try {
            $thumbs = File::thumbStorage();

            if (method_exists($thumbs, 'path')) {
                $protected['the thumbnail store'] = $thumbs->path('');
            }
        } catch (Throwable) {
            // A remote thumbnail disk.
        }

        foreach ($protected as $label => $path) {
            $real = realpath((string) $path);

            if ($real === false) {
                continue;
            }

            if (self::contains($source, $real) || self::contains($real, $source)) {
                $this->error(sprintf(
                    'The source must be outside %s (%s) and must not contain it.',
                    $label,
                    OutputFormatter::escape($real),
                ));

                return null;
            }
        }

        return $source;
    }

    /** Whether $path is $directory or lies inside it. */
    private static function contains(string $directory, string $path): bool
    {
        $directory = rtrim($directory, '/');

        return $directory === '' || $path === $directory || str_starts_with($path, $directory.'/');
    }

    // ── Locks ───────────────────────────────────────────────────────────────

    /**
     * One import at a time (an flock the kernel drops when the process
     * dies), and the cache lock tidebox:fsck looks at before deleting
     * orphans. Returns why they cannot be had, or null.
     */
    private function acquireLocks(BlobStore $blobs): ?string
    {
        try {
            $dir = $blobs->tmpRoot();
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return "Cannot create the scratch directory {$dir}.";
        }

        $handle = @fopen($dir.'/'.self::LOCK_FILE, 'c');

        if ($handle === false) {
            return "Cannot open the import lock file in {$dir}.";
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return 'Another import is running; only one import can run at a time.';
        }

        $this->fileLock = $handle;

        $lock = Cache::lock(Fsck::IMPORT_LOCK, self::CACHE_LOCK_SECONDS);

        try {
            $lock->block(60);
        } catch (LockTimeoutException) {
            $this->releaseLocks();

            return 'The import lock is held: an orphan sweep (tidebox:fsck --delete-orphans) is running, '
                .'or an earlier import ended without releasing it (the lock then expires within an hour).';
        }

        $this->cacheLock = $lock;
        $this->lastLockRefresh = microtime(true);

        return null;
    }

    /** Keep the cache lock alive during a long run. */
    private function refreshCacheLock(): void
    {
        if ($this->cacheLock === null || microtime(true) - $this->lastLockRefresh < self::CACHE_LOCK_REFRESH_SECONDS) {
            return;
        }

        $this->lastLockRefresh = microtime(true);

        try {
            // The database store extends a lock its owner takes again;
            // other stores refuse, and the lock is taken anew.
            if (! $this->cacheLock->get() && method_exists($this->cacheLock, 'isOwnedByCurrentProcess') && $this->cacheLock->isOwnedByCurrentProcess()) {
                $this->cacheLock->release();
                $this->cacheLock->get();
            }
        } catch (Throwable $e) {
            // The shared store-mutation lock held for the whole run keeps
            // orphan sweeps out anyway.
            report($e);
        }
    }

    private function releaseLocks(): void
    {
        if ($this->cacheLock !== null) {
            try {
                $this->cacheLock->release();
            } catch (Throwable $e) {
                report($e);
            }

            $this->cacheLock = null;
        }

        if (is_resource($this->fileLock)) {
            flock($this->fileLock, LOCK_UN);
            fclose($this->fileLock);
        }

        $this->fileLock = null;
    }

    // ── Signals, progress, log ──────────────────────────────────────────────

    private function trapSignals(): void
    {
        if (! defined('SIGINT') || ! defined('SIGTERM')) {
            return;
        }

        $this->trap([SIGINT, SIGTERM], function (int $signal): void {
            if (! $this->stopSignal) {
                $this->stopSignal = true;
                $this->newLine();
                $this->warn('Stopping after the current file and batch… (the import can be run again to continue)');
                $this->writeLog('warning', 'signal', '', 'signal '.$signal.' received; stopping');
            }
        });
    }

    /** @return Closure(): bool */
    private function stopper(bool $quiet = false): Closure
    {
        return function () use ($quiet): bool {
            if (! $quiet && microtime(true) - $this->lastProgress >= self::PROGRESS_SECONDS) {
                $this->lastProgress = microtime(true);
                $stats = $this->importer?->stats() ?? [];

                $this->line(sprintf(
                    '<comment>[%s]</comment> %s files seen, %s stored (%s), %s already there, %s errors',
                    date('H:i:s'),
                    Number::format((int) ($stats['files'] ?? 0)),
                    Number::format((int) (($stats['created'] ?? 0) + ($stats['replaced'] ?? 0) + ($stats['renamed'] ?? 0))),
                    Number::fileSize((int) ($stats['bytes_new'] ?? 0), 1),
                    Number::format((int) ($stats['already'] ?? 0)),
                    Number::format((int) ($stats['errors'] ?? 0)),
                ));
            }

            $this->refreshCacheLock();

            return $this->stopSignal;
        };
    }

    /** @return Closure(string, string, string, string): void */
    private function logger(): Closure
    {
        return function (string $level, string $event, string $path, string $message): void {
            $this->writeLog($level, $event, $path, $message);

            if ($level === 'info') {
                return;
            }

            if ($this->consoleEvents >= self::CONSOLE_EVENTS_MAX) {
                $this->hiddenEvents++;

                return;
            }

            $this->consoleEvents++;
            $text = OutputFormatter::escape(($path === '' ? '' : TerminalText::safe($path).': ').TerminalText::safe($message));

            $level === 'error' ? $this->line("<error>error</error> {$text}") : $this->line("<comment>{$event}</comment> {$text}");
        };
    }

    private function openLog(ImportOptions $options): bool
    {
        $dir = storage_path('logs');

        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}.");

            return false;
        }

        $this->logPath = $dir.'/import-'.gmdate('Ymd-His').($options->dryRun ? '-dry-run' : '').'.log';
        $handle = @fopen($this->logPath, 'ab');

        if ($handle === false) {
            $this->error('Cannot write the log '.OutputFormatter::escape($this->logPath).'.');

            return false;
        }

        $this->logHandle = $handle;

        $this->writeLog('info', 'start', '', json_encode([
            'source' => $options->source,
            'user_id' => $options->userId,
            'into' => $options->into,
            'mode' => $options->mode,
            'on_conflict' => $options->onConflict,
            'excludes' => $options->excludes,
            'dry_run' => $options->dryRun,
            'checksum' => $options->checksum,
            'prune_empty_dirs' => $options->pruneEmptyDirs,
            'ignore_quota' => (bool) $this->option('ignore-quota'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');

        return true;
    }

    /**
     * Write the manifest of the source next to the log, before a move
     * starts removing it.
     *
     * @param  list<string>  $lines
     */
    private function writeSourceManifest(array $lines): bool
    {
        sort($lines, SORT_STRING);

        $path = preg_replace('/\.log\z/', '', $this->logPath).'-source.manifest';
        $handle = @fopen($path, 'xb');
        $ok = $handle !== false;

        if ($ok) {
            foreach ($lines as $line) {
                if (@fwrite($handle, $line."\n") === false) {
                    $ok = false;
                    break;
                }
            }

            $ok = fflush($handle) && $ok;
            fclose($handle);
        }

        if (! $ok) {
            $this->error('Cannot write the manifest of the source to '.OutputFormatter::escape($path).'; nothing was moved.');

            return false;
        }

        $this->line('Manifest of the source (paths as they will be stored below --into): '.OutputFormatter::escape($path));
        $this->writeLog('info', 'source_manifest', '', $path);

        return true;
    }

    private function writeLog(string $level, string $event, string $path, string $message): void
    {
        if (! is_resource($this->logHandle)) {
            return;
        }

        @fwrite($this->logHandle, implode("\t", [
            gmdate('Y-m-d\TH:i:s\Z'),
            strtoupper($level),
            $event,
            TerminalText::safe($path),
            TerminalText::safe($message),
        ])."\n");
    }

    private function closeLog(): void
    {
        if (is_resource($this->logHandle)) {
            fclose($this->logHandle);
        }

        $this->logHandle = null;
    }

    // ── Report ──────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $stats
     */
    private function report(array $stats, ImportOptions $options): void
    {
        $dry = $options->dryRun;
        $number = fn (string $key): string => Number::format((int) $stats[$key]);

        $this->newLine();
        $this->line($dry ? '<info>What the import would do</info>' : '<info>Import finished</info>');

        $rows = [
            'Directories walked' => $number('directories'),
            $dry ? 'Folders to create' : 'Folders created' => $number('folders_created'),
            'Files seen' => $number('files').' ('.Number::fileSize((int) $stats['bytes'], 1).')',
            $dry ? 'New files' : 'Files imported' => $number('created'),
            $dry ? 'Files to replace (old content kept as a version)' : 'Files replaced (old content kept as a version)' => $number('replaced'),
            $dry ? 'Files to import under a new name' : 'Files imported under a new name' => $number('renamed'),
            $dry ? 'Bytes to store' : 'Bytes stored' => Number::fileSize((int) $stats['bytes_new'], 1),
            'Already imported' => $number('already'),
            'Conflicts skipped' => $number('conflicts'),
            'File/folder clashes' => $number('type_conflicts'),
            'Excluded' => $number('excluded'),
            'Symbolic links skipped' => $number('symlinks'),
            'Sockets, pipes, devices skipped' => $number('special'),
            'Names changed (invalid UTF-8, control characters, backslashes)' => $number('names_changed'),
            'Names Windows cannot represent' => $number('windows_names'),
            'Most items in one folder' => $number('max_children').' ('.TerminalText::safe((string) $stats['max_children_path']).')',
        ];

        if (! $dry) {
            $rows['Identical content already there'] = $number('unchanged');
            $rows['Stored by hard link / by copy'] = $number('linked').' / '.$number('copied');
        }

        if ($options->moves() && ! $dry) {
            $rows['Source files removed'] = $number('sources_removed');
            $rows['Source files left in place (same name, size and time, other content)'] = $number('sources_left');

            if ($options->pruneEmptyDirs) {
                $rows['Empty source directories removed'] = $number('dirs_removed');
            }
        }

        $rows['Refused (changed during the walk, outside the source or protected)'] = Number::format((int) ($stats['refused'] ?? 0));
        $rows['Errors'] = $number('errors');

        foreach ($rows as $label => $value) {
            $this->components->twoColumnDetail(OutputFormatter::escape($label), OutputFormatter::escape($value));
        }

        $listingMax = (int) config('tidebox.listing_max');

        if ($listingMax > 0 && $stats['max_children'] > $listingMax) {
            $this->warn(sprintf(
                'A folder will hold %s items, more than tidebox.listing_max (%s): the web view lists only the first %s, and WebDAV listings of it are large.',
                Number::format((int) $stats['max_children']),
                Number::format($listingMax),
                Number::format($listingMax),
            ));
        }

        if ($stats['windows_names'] > 0) {
            $this->line('Names Windows cannot represent stay valid in Tidebox, but Windows WebDAV and sync clients cannot show those files.');
        }

        if ($options->moves() && $dry && ! $stats['linkable']) {
            $this->line('The source is not on the filesystem of the blob store: a move copies every file before removing it.');
        }

        $refused = (int) ($stats['refused'] ?? 0);

        if ($refused > 0) {
            $this->warn(sprintf(
                '%s %s left untouched because %s no longer the entry the directory listing recorded, resolved outside the source, or lay inside the Tidebox store or application. Look at the source before running again:',
                Number::format($refused),
                $refused === 1 ? 'entry was' : 'entries were',
                $refused === 1 ? 'it was' : 'they were',
            ));

            $listed = array_slice((array) ($stats['refused_paths'] ?? []), 0, 20);

            foreach ($listed as $path) {
                $this->line('  '.OutputFormatter::escape(TerminalText::safe((string) $path)));
            }

            if ($refused > count($listed)) {
                $this->line('  … and '.Number::format($refused - count($listed)).' more (see the log, event "refused").');
            }
        }

        if ($this->hiddenEvents > 0) {
            $this->line(Number::format($this->hiddenEvents).' more warnings and errors are only in the log.');
        }

        if ($stats['fatal'] !== null) {
            $this->error('The import stopped early: '.OutputFormatter::escape(TerminalText::safe((string) $stats['fatal'])));
        } elseif ($stats['interrupted']) {
            $this->warn('Interrupted. Run the same command again to continue.');
        }

        if (! $dry && ($stats['created'] + $stats['replaced'] + $stats['renamed']) > 0) {
            $run = config('tidebox.ml.docker') ? 'docker compose run --rm --no-deps app php artisan' : 'php artisan';
            $this->line("Thumbnails were not queued during the import; the nightly tidebox:thumbs run makes them (now: {$run} tidebox:thumbs).");
        }

        $this->line('Log: '.OutputFormatter::escape($this->logPath));

        $this->writeLog('info', 'summary', '', json_encode($stats, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function exitCode(array $stats): int
    {
        return $stats['errors'] > 0 || ($stats['refused'] ?? 0) > 0 || $stats['fatal'] !== null || $stats['interrupted'] ? self::FAILURE : self::SUCCESS;
    }
}
