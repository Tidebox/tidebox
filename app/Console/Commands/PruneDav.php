<?php

namespace App\Console\Commands;

use App\Dav\LockBackend;
use App\Dav\TempFilePlugin;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SplFileInfo;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Removes what WebDAV clients leave behind:
 *
 *  - lock rows whose 30 minutes ran out (sabre already ignores them; this
 *    only keeps the table small) and rows without a time, which no query
 *    can match;
 *  - metadata files kept out of the tree (._*, .DS_Store, Office owner
 *    files, LibreOffice lock files; see App\Dav\TempFilePlugin) that
 *    nobody wrote for --hours hours (24 by default; --days counts in
 *    days instead), and part files of interrupted writes older than a
 *    day. The short age keeps the per-account allowance of temp files
 *    (TempFilePlugin's 200 MB / 1000 files) from filling up for good.
 *
 * Only files named the way TempFilePlugin names its own are ever deleted,
 * so a temp path that points at a shared directory loses nothing else.
 * Symbolic links are not followed.
 *
 * Runs daily (routes/schedule/dav.php).
 */
class PruneDav extends Command
{
    protected $signature = 'tidebox:prune-dav
        {--hours=24 : Age in hours after which a metadata file is removed}
        {--days= : Age in days instead of --hours}
        {--dry-run : Only report what would be removed}';

    protected $description = 'Remove expired WebDAV locks and old WebDAV metadata files';

    /** Part files of a write that died are stale after this many hours. */
    private const PART_HOURS = 24;

    private bool $dryRun = false;

    /** @var array<string, int> */
    private array $counts = [
        'expired locks' => 0,
        'metadata files' => 0,
        'part files' => 0,
        'errors' => 0,
    ];

    private int $freedBytes = 0;

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');
        $days = $this->option('days');
        $hours = $this->option('hours');

        if ($days !== null && $days !== '') {
            if (! self::wholeNumber($days)) {
                $this->error('--days must be a whole number of days, at least 1.');

                return self::FAILURE;
            }

            $hours = (int) $days * 24;
        } elseif (! self::wholeNumber($hours)) {
            $this->error('--hours must be a whole number of hours, at least 1.');

            return self::FAILURE;
        }

        $hours = (int) $hours;

        if ($this->dryRun) {
            $this->warn('Dry run: nothing is deleted.');
        }

        $this->expiredLocks();

        $now = CarbonImmutable::now();
        $this->tempFiles(
            TempFilePlugin::baseDirectory(),
            $now->subHours($hours)->getTimestamp(),
            $now->subHours(self::PART_HOURS)->getTimestamp(),
        );

        $this->table(
            ['', $this->dryRun ? 'would remove' : 'removed'],
            collect($this->counts)->map(fn (int $n, string $label) => [$label, $n])->values()->all(),
        );

        $this->line(($this->dryRun ? 'Would free ' : 'Freed ').number_format($this->freedBytes).' bytes of metadata files.');

        return $this->counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private static function wholeNumber(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\s*[1-9]\d{0,5}\s*\z/', $value) === 1;
    }

    private function expiredLocks(): void
    {
        $query = DB::table(LockBackend::TABLE)->where(function ($query): void {
            $query->whereNull('created')
                ->orWhereNull('timeout')
                // The same test sabre applies, negated: a lock is alive
                // while created > now - timeout.
                ->orWhereRaw('created + timeout <= ?', [time()]);
        });

        try {
            $this->counts['expired locks'] = $this->dryRun ? $query->count() : $query->delete();
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->error('Locks: '.OutputFormatter::escape($e->getMessage()));
        }
    }

    /**
     * The base directory holds one directory per account ("u<id>"); files
     * directly in it are looked at too (nothing writes there today).
     */
    private function tempFiles(string $base, int $fileCutoff, int $partCutoff): void
    {
        if (! is_dir($base)) {
            return;
        }

        $this->sweep($base, $fileCutoff, $partCutoff);

        try {
            foreach (new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var SplFileInfo $entry */
                if ($entry->isDir() && ! $entry->isLink() && preg_match('/^u\d+$/', $entry->getFilename()) === 1) {
                    $this->sweep($entry->getPathname(), $fileCutoff, $partCutoff);
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->error('Metadata files: '.OutputFormatter::escape($e->getMessage()));
        }
    }

    private function sweep(string $directory, int $fileCutoff, int $partCutoff): void
    {
        try {
            $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);

            foreach ($entries as $entry) {
                /** @var SplFileInfo $entry */
                $name = $entry->getFilename();

                if ($entry->isLink() || ! $entry->isFile() || preg_match(TempFilePlugin::FILE_PATTERN, $name, $match) !== 1) {
                    continue;
                }

                $isPart = isset($match[1]) && $match[1] !== '';
                $cutoff = $isPart ? $partCutoff : $fileCutoff;
                $mtime = @filemtime($entry->getPathname());

                if ($mtime === false || $mtime >= $cutoff) {
                    continue;
                }

                $size = (int) @filesize($entry->getPathname());

                if (! $this->dryRun && ! @unlink($entry->getPathname()) && file_exists($entry->getPathname())) {
                    $this->counts['errors']++;
                    $this->error('Could not remove '.OutputFormatter::escape($entry->getPathname()).'.');

                    continue;
                }

                $this->counts[$isPart ? 'part files' : 'metadata files']++;
                $this->freedBytes += $size;
            }
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->error('Metadata files in '.OutputFormatter::escape($directory).': '.OutputFormatter::escape($e->getMessage()));
        }
    }
}
