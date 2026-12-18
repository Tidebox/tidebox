<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Services\Duplicates\Fingerprinter;
use App\Services\Duplicates\PhotoQuality;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Computes what the duplicate finder needs besides checksums:
 *
 *  - fingerprints, to find copies that are not byte-identical
 *    (App\Services\Duplicates\Fingerprinter): photos once they have a
 *    thumbnail, videos once their length is known, PDF and DOCX documents;
 *  - the quality of each photo (App\Services\Duplicates\PhotoQuality:
 *    sharpness, exposure), to suggest the copy to keep and the best shot
 *    of a burst.
 *
 * Goes on from where the last run stopped; a file is done again only when
 * its content changes (or with --retry-failed). Fingerprints come first,
 * the quality gets the time that is left.
 */
class Fingerprints extends Command
{
    protected $signature = 'tidebox:fingerprints
        {--limit=0 : Analyse at most this many files per kind of work (0: all)}
        {--seconds=0 : Start no new file after this many seconds (0: no limit)}
        {--retry-failed : Also try again the files that could not be read}
        {--no-quality : Compute the fingerprints only, not the photo quality}
        {--chunk=200 : Rows read per database query}';

    protected $description = 'Fingerprint photos, videos and documents and measure photo quality for the duplicate finder';

    public function handle(Fingerprinter $fingerprinter, PhotoQuality $quality): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $seconds = max(0, (int) $this->option('seconds'));
        $chunk = max(1, min(2000, (int) $this->option('chunk')));
        $retry = (bool) $this->option('retry-failed');
        $started = microtime(true);

        [$done, $failed] = $this->work(
            fn () => $fingerprinter->pendingQuery(null, $retry),
            fn (File $file) => $fingerprinter->compute($file)?->error,
            $limit, $seconds, $chunk, $started,
        );

        $this->info("Fingerprinted {$done} file(s), {$failed} could not be read.");

        if ($this->option('no-quality')) {
            return self::SUCCESS;
        }

        if (! $quality->available()) {
            $this->warn('Photo quality skipped: ffmpeg is not installed.');

            return self::SUCCESS;
        }

        [$done, $failed] = $this->work(
            fn () => $quality->pendingQuery(null, $retry),
            fn (File $file) => $quality->compute($file)?->error,
            $limit, $seconds, $chunk, $started,
        );

        $this->info("Measured the quality of {$done} photo(s), {$failed} could not be read.");

        return self::SUCCESS;
    }

    /**
     * Runs $compute on every pending file, in id order, within the limits.
     *
     * @param  Closure(): Builder<File>  $pending
     * @param  Closure(File): ?string  $compute  returns the error, if any
     * @return array{0: int, 1: int} done, failed
     */
    private function work(Closure $pending, Closure $compute, int $limit, int $seconds, int $chunk, float $started): array
    {
        $done = 0;
        $failed = 0;
        $after = null;

        while (true) {
            $rows = $pending()
                ->when($after !== null, fn ($q) => $q->where('files.id', '>', $after))
                ->orderBy('files.id')
                ->limit($chunk)
                ->get(['files.id', 'files.user_id', 'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path']);

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $file) {
                /** @var File $file */
                $after = (string) $file->id;

                if (($limit > 0 && $done >= $limit) || ($seconds > 0 && microtime(true) - $started > $seconds)) {
                    break 2;
                }

                $error = $compute($file);
                $done++;

                if ($error !== null) {
                    $failed++;
                    $this->line("  {$file->id}: {$error}", verbosity: 'v');
                }
            }
        }

        return [$done, $failed];
    }
}
