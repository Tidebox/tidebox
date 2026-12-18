<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Services\ThumbnailGenerator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Symfony\Component\Console\Helper\ProgressBar;
use Throwable;

/**
 * Backfill of thumbnails and preview renditions, synchronously, for files
 * that have none yet: content that arrived while thumbnails were off or a
 * tool was missing, a bulk import, rows from before the job existed.
 *
 * Runs nightly with a limit (routes/schedule/thumbs.php); run it by hand
 * without one after an import. Failed files are skipped unless asked.
 */
class GenerateThumbnails extends Command
{
    protected $signature = 'tidebox:thumbs
        {--limit=0 : Stop after this many files were worked on (0 = no limit)}
        {--retry-failed : Also try files whose thumbnail or rendition failed before}
        {--file= : Only this file (id); tries again even after a failure}
        {--force : With --file: make a new thumbnail even when one exists}
        {--prune-previews : Also delete preview renditions whose content no file holds any more}';

    protected $description = 'Generate missing thumbnails (images, videos, PDFs) and preview renditions of large images';

    private const CHUNK = 200;

    /** Renditions younger than this are never pruned (a job may be writing one). */
    private const PRUNE_GRACE_SECONDS = 3600;

    /** @var array<string, int> */
    private array $counts = [
        'thumbs created' => 0,
        'thumbs failed' => 0,
        'renditions created' => 0,
        'renditions failed' => 0,
        'no rendition needed' => 0,
        'changed meanwhile' => 0,
        'errors' => 0,
    ];

    private int $worked = 0;

    public function handle(ThumbnailGenerator $generator): int
    {
        if (! ThumbnailGenerator::enabled()) {
            $this->warn('Thumbnails are switched off (TIDEBOX_THUMBNAILS=false); nothing to do.');

            return self::SUCCESS;
        }

        $limit = max(0, (int) $this->option('limit'));
        $retry = (bool) $this->option('retry-failed');

        if ($this->option('file') !== null) {
            return $this->single($generator, (string) $this->option('file'));
        }

        $kinds = array_values(array_filter(
            [ThumbnailGenerator::KIND_IMAGE, ThumbnailGenerator::KIND_VIDEO, ThumbnailGenerator::KIND_PDF],
            fn (string $kind) => $generator->available($kind),
        ));

        foreach ([ThumbnailGenerator::KIND_IMAGE => 'ffmpeg', ThumbnailGenerator::KIND_PDF => 'pdftoppm'] as $kind => $tool) {
            if (! in_array($kind, $kinds, true)) {
                $this->warn("{$tool} is not installed: ".($kind === ThumbnailGenerator::KIND_PDF ? 'PDFs' : 'images and videos').' stay without thumbnails for now.');
            }
        }

        $failed = false;

        if ($kinds !== []) {
            $done = $this->thumbnails($generator, $kinds, $limit, $retry);

            if (in_array(ThumbnailGenerator::KIND_IMAGE, $kinds, true) && ($limit === 0 || $this->worked < $limit)) {
                $this->renditions($generator, $limit, $retry, $done);
            }
        }

        if ($this->option('prune-previews')) {
            $failed = ! $this->prunePreviews();
        }

        $this->newLine();
        $this->table(['', 'files'], collect($this->counts)->map(fn (int $n, string $label) => [$label, $n])->values()->all());

        if ($limit > 0 && $this->worked >= $limit) {
            $this->line("Stopped at the limit of {$limit} file(s); run again for the rest.");
        }

        return $failed || $this->counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Files without thumbnail (and without a failure, unless retrying).
     *
     * @param  list<string>  $kinds
     * @return array<string, true> ids that were worked on
     */
    private function thumbnails(ThumbnailGenerator $generator, array $kinds, int $limit, bool $retry): array
    {
        $query = File::query()
            ->where('type', 'file')
            ->where('is_trashed', false)
            ->whereNotNull('disk_path')
            ->whereNull('thumb_path')
            ->when(! $retry, fn (Builder $q) => $q->whereNull('thumb_failed_at'))
            ->where(function (Builder $q) use ($kinds): void {
                foreach ($kinds as $kind) {
                    $q->orWhere(fn (Builder $k) => $k->ofKind($kind));
                }
            });

        $total = (clone $query)->count();
        $done = [];

        if ($total === 0) {
            $this->info('Every file that can have a thumbnail has one.');

            return $done;
        }

        $this->info("Thumbnails: {$total} file(s) without one.");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->chunkById(self::CHUNK, function (Collection $files) use ($generator, $retry, $limit, $bar, &$done) {
            foreach ($files as $file) {
                if ($limit > 0 && $this->worked >= $limit) {
                    return false;
                }

                $outcome = $this->work($generator, $file, $retry, $bar);
                $bar->advance();

                if ($outcome !== null) {
                    $done[(string) $file->id] = true;
                    $this->worked++;
                }
            }

            return true;
        });

        $bar->finish();
        $this->newLine();

        return $done;
    }

    /**
     * Large images that have a thumbnail but no rendition yet.
     *
     * @param  array<string, true>  $done  already handled by the thumbnail pass
     */
    private function renditions(ThumbnailGenerator $generator, int $limit, bool $retry, array $done): void
    {
        $query = File::query()
            ->where('type', 'file')
            ->where('is_trashed', false)
            ->whereNotNull('disk_path')
            ->where('size', '>', ThumbnailGenerator::RENDITION_MIN_BYTES)
            ->ofKind(ThumbnailGenerator::KIND_IMAGE);

        $total = (clone $query)->count();

        if ($total === 0) {
            return;
        }

        $this->info("Preview renditions: checking {$total} large image(s).");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->chunkById(self::CHUNK, function (Collection $files) use ($generator, $retry, $limit, $bar, $done) {
            foreach ($files as $file) {
                if ($limit > 0 && $this->worked >= $limit) {
                    return false;
                }

                $bar->advance();

                if (isset($done[(string) $file->id]) || ! $generator->needsRendition($file, $retry)) {
                    continue;
                }

                if ($this->work($generator, $file, false, null) !== null) {
                    $this->worked++;
                }
            }

            return true;
        });

        $bar->finish();
        $this->newLine();
    }

    /** --file: one file, failures retried, with a readable answer. */
    private function single(ThumbnailGenerator $generator, string $id): int
    {
        if (! Str::isUuid($id)) {
            $this->error("\"{$id}\" is not a file id.");

            return self::FAILURE;
        }

        $file = File::query()->find($id);

        if ($file === null || $file->isFolder()) {
            $this->error("No file with id {$id}.");

            return self::FAILURE;
        }

        $kind = $generator->kind($file);

        if ($kind === null) {
            $this->warn("\"{$file->name}\" ({$file->mime_type}) gets no thumbnail.");

            return self::SUCCESS;
        }

        if (! $generator->available($kind)) {
            $this->warn('The tool for '.$kind.' thumbnails is not installed; the file stays pending.');

            return self::SUCCESS;
        }

        try {
            $result = $generator->process($file, retry: true, replace: (bool) $this->option('force'));
        } catch (Throwable $e) {
            report($e);
            $this->error("\"{$file->name}\": {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->line("\"{$file->name}\": thumbnail {$result['thumb']}, rendition {$result['rendition']}.");

        if ($result['thumb'] === 'failed') {
            $this->line('Reason: see the application log ("Thumbnail failed").');
        }

        return $result['thumb'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Generate for one file and count the outcome. Null when nothing was
     * attempted (missing tool, unsupported type).
     */
    private function work(ThumbnailGenerator $generator, File $file, bool $retry, ?ProgressBar $bar): ?string
    {
        try {
            $result = $generator->process($file, retry: $retry);
        } catch (Throwable $e) {
            // A machine problem (the thumbnail disk): stop counting this
            // file, keep going with the others.
            report($e);
            $this->counts['errors']++;

            if ($bar !== null) {
                $bar->clear();
            }

            $this->error("\"{$file->name}\" ({$file->id}): {$e->getMessage()}");
            $bar?->display();

            return 'error';
        }

        $attempted = false;

        switch ($result['thumb']) {
            case 'created':
                $this->counts['thumbs created']++;
                $attempted = true;
                break;
            case 'failed':
                $this->counts['thumbs failed']++;
                $attempted = true;
                break;
            case 'stale':
                $this->counts['changed meanwhile']++;
                $attempted = true;
                break;
        }

        switch ($result['rendition']) {
            case 'created':
                $this->counts['renditions created']++;
                $attempted = true;
                break;
            case 'failed':
                $this->counts['renditions failed']++;
                $attempted = true;
                break;
            case 'none':
                // Only counted when it was really looked at (not just known).
                if ($attempted) {
                    $this->counts['no rendition needed']++;
                }
                break;
        }

        return $attempted ? $result['thumb'] : null;
    }

    /**
     * Delete renditions (and markers) of blobs that are no longer the
     * content of any file of their user: permanently deleted files, whose
     * bulk delete fires no event.
     */
    private function prunePreviews(): bool
    {
        $disk = File::thumbStorage();
        $removed = 0;
        $cutoff = now()->getTimestamp() - self::PRUNE_GRACE_SECONDS;

        try {
            if (! $disk->directoryExists('previews')) {
                $this->info('Previews: nothing to prune.');

                return true;
            }

            foreach ($disk->directories('previews') as $userDir) {
                $userId = basename($userDir);

                if (! ctype_digit($userId)) {
                    continue;
                }

                $removed += $this->pruneUser($disk, (int) $userId, $userDir, $cutoff);
            }
        } catch (Throwable $e) {
            report($e);
            $this->error('Pruning previews failed: '.$e->getMessage());

            return false;
        }

        $this->info("Previews: removed {$removed} rendition file(s) no file uses any more.");

        return true;
    }

    private function pruneUser(Filesystem $disk, int $userId, string $userDir, int $cutoff): int
    {
        // Every rendition the user's current contents may have, trashed
        // files included (they can be restored).
        $expected = [];

        File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->whereNotNull('disk_path')
            ->select(['id', 'disk_path'])
            ->chunkById(2000, function (Collection $rows) use (&$expected, $userId): void {
                foreach ($rows as $row) {
                    $expected[ThumbnailGenerator::renditionPathFor($userId, (string) $row->disk_path)] = true;
                }
            });

        $removed = 0;

        foreach ($disk->allFiles($userDir) as $path) {
            $key = match (true) {
                str_ends_with($path, '.webp') => $path,
                str_ends_with($path, '.none') => substr($path, 0, -strlen('.none')).'.webp',
                default => null,
            };

            // Leftovers of an interrupted write (".part") and anything
            // else that is not ours are only removed once they are old.
            if ($key !== null && isset($expected[$key])) {
                continue;
            }

            try {
                if ($disk->lastModified($path) > $cutoff) {
                    continue;
                }

                $disk->delete($path);
                $removed++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $removed;
    }
}
