<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\FileVersion;
use App\Services\BlobStore;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressBar;
use Throwable;

/**
 * Fills files.sha256 and file_versions.sha256 where they are still empty:
 * content stored before checksums existed, rows of an import that ran
 * without --checksum, versions taken over from those rows.
 *
 * The hash is written with a plain UPDATE that changes nothing else (no
 * updated_at, no model events), and only while the row still points at
 * the blob that was hashed. A blob that is missing, or whose size differs
 * from the row, is reported and left without a checksum: hashing a
 * truncated file would make the damage look like the truth.
 *
 * Resumable: every run continues with the rows that still have none.
 * Reads the whole store; run it outside the backup window.
 */
class ChecksumFiles extends Command
{
    protected $signature = 'tidebox:checksum
        {--limit=0 : Stop after this many blobs were hashed (0 = no limit)}
        {--user= : Only the files of this user id}';

    protected $description = 'Compute the missing SHA-256 checksums of files and versions';

    private const CHUNK = 500;

    private BlobStore $blobs;

    private int $limit = 0;

    private int $hashed = 0;

    private int $hashedBytes = 0;

    /** @var array<string, int> */
    private array $counts = [
        'files hashed' => 0,
        'versions hashed' => 0,
        'missing blobs' => 0,
        'size mismatches' => 0,
        'changed meanwhile' => 0,
        'errors' => 0,
    ];

    public function handle(BlobStore $blobs): int
    {
        $this->blobs = $blobs;
        $this->limit = max(0, (int) $this->option('limit'));

        $userOption = $this->option('user');
        $userId = null;

        if ($userOption !== null && $userOption !== '') {
            if (! ctype_digit((string) $userOption)) {
                $this->error('--user must be a user id.');

                return self::FAILURE;
            }

            $userId = (int) $userOption;
        }

        try {
            $blobs->assertAvailable();
        } catch (Throwable $e) {
            $this->error('The blob store is not available (is the volume mounted?): '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $started = microtime(true);

        $this->files($userId);

        if (! $this->limitReached()) {
            $this->versions($userId);
        }

        $this->newLine();
        $this->table(['', 'count'], collect($this->counts)->map(fn (int $n, string $label) => [$label, $n])->values()->all());

        $seconds = max(0.001, microtime(true) - $started);
        $this->line(sprintf('Hashed %s in %ds (%s/s).', $this->formatBytes($this->hashedBytes), (int) $seconds, $this->formatBytes((int) ($this->hashedBytes / $seconds))));

        if ($this->limitReached()) {
            $this->line("Stopped at the limit of {$this->limit} blob(s); run again for the rest.");
        }

        if ($this->counts['missing blobs'] > 0 || $this->counts['size mismatches'] > 0) {
            $this->warn('Some blobs are missing or damaged; run tidebox:fsck for the full picture.');
        }

        return $this->counts['missing blobs'] + $this->counts['size mismatches'] + $this->counts['errors'] > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function files(?int $userId): void
    {
        $query = File::query()
            ->where('type', 'file')
            ->whereNotNull('disk_path')
            ->whereNull('sha256')
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId));

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Every file has a checksum.');

            return;
        }

        $this->info("Files without a checksum: {$total}.");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->select(['id', 'user_id', 'name', 'disk_path', 'size'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($bar): bool {
                foreach ($rows as $row) {
                    if ($this->limitReached()) {
                        return false;
                    }

                    $sha256 = $this->hashOf($bar, 'file', (string) $row->id, (string) $row->name, (string) $row->disk_path, $row->size);
                    $bar->advance();

                    if ($sha256 === null) {
                        continue;
                    }

                    $written = File::query()
                        ->whereKey($row->id)
                        ->where('disk_path', $row->disk_path)
                        ->whereNull('sha256')
                        ->toBase()
                        ->update(['sha256' => $sha256]);

                    $this->counts[$written === 1 ? 'files hashed' : 'changed meanwhile']++;
                }

                return true;
            });

        $bar->finish();
        $this->newLine();
    }

    private function versions(?int $userId): void
    {
        $query = FileVersion::query()
            ->whereNull('sha256')
            ->when($userId !== null, fn (Builder $q) => $q->whereHas('file', fn (Builder $f) => $f->where('user_id', $userId)));

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Every version has a checksum.');

            return;
        }

        $this->info("Versions without a checksum: {$total}.");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->select(['id', 'file_id', 'version', 'disk_path', 'size'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($bar): bool {
                foreach ($rows as $row) {
                    if ($this->limitReached()) {
                        return false;
                    }

                    $label = 'version '.$row->version.' of file '.$row->file_id;
                    $sha256 = $this->hashOf($bar, 'version', (string) $row->id, $label, (string) $row->disk_path, $row->size);
                    $bar->advance();

                    if ($sha256 === null) {
                        continue;
                    }

                    $written = FileVersion::query()
                        ->whereKey($row->id)
                        ->where('disk_path', $row->disk_path)
                        ->whereNull('sha256')
                        ->toBase()
                        ->update(['sha256' => $sha256]);

                    $this->counts[$written === 1 ? 'versions hashed' : 'changed meanwhile']++;
                }

                return true;
            });

        $bar->finish();
        $this->newLine();
    }

    /** SHA-256 of a blob, or null (reported) when it is missing or damaged. */
    private function hashOf(ProgressBar $bar, string $kind, string $id, string $label, string $path, mixed $expectedSize): ?string
    {
        try {
            $disk = $this->blobs->disk();

            if ($path === '' || ! $disk->exists($path)) {
                $this->counts['missing blobs']++;
                $this->problem($bar, "Missing blob of {$kind} {$id} ({$label}): {$path}");

                return null;
            }

            $size = (int) $disk->size($path);

            if ($expectedSize !== null && (int) $expectedSize !== $size) {
                $this->counts['size mismatches']++;
                $this->problem($bar, "Size of {$kind} {$id} ({$label}) is {$size} bytes on disk, {$expectedSize} in the database: {$path}");

                return null;
            }

            $sha256 = $this->blobs->isLocal()
                ? $this->blobs->sha256OfFile($this->blobs->absolutePath($path))
                : $this->hashStream($disk->readStream($path));

            $this->hashed++;
            $this->hashedBytes += $size;

            return $sha256;
        } catch (Throwable $e) {
            report($e);
            $this->counts['errors']++;
            $this->problem($bar, "Could not hash {$kind} {$id} ({$label}): {$e->getMessage()}");

            return null;
        }
    }

    /**
     * @param  resource|null  $stream
     */
    private function hashStream($stream): string
    {
        if (! is_resource($stream)) {
            throw new \RuntimeException('The blob cannot be read.');
        }

        try {
            $hash = hash_init('sha256');

            if (hash_update_stream($hash, $stream) === 0 && ! feof($stream)) {
                throw new \RuntimeException('The blob cannot be read.');
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function problem(ProgressBar $bar, string $message): void
    {
        $bar->clear();
        $this->warn(OutputFormatter::escape($message));
        $bar->display();
    }

    private function limitReached(): bool
    {
        return $this->limit > 0 && $this->hashed >= $this->limit;
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : number_format($value, 1)).' '.$units[$unit];
    }
}
