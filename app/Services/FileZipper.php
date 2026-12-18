<?php

namespace App\Services;

use App\Models\File;
use App\Support\FileName;
use App\Support\UniqueName;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * ZIP archives of files and folders.
 *
 * streamTo() is the download path: it writes the archive straight to an
 * output stream while it walks the tree, so the first bytes leave at once
 * and nothing is ever written to a temporary file.
 */
class FileZipper
{
    /** Rows read per query while walking one folder. */
    private const CHUNK = 500;

    /** Earliest and latest instants an MS-DOS date (the ZIP entry time) can hold. */
    private const DOS_MIN = '1980-01-02 00:00:00';

    private const DOS_MAX = '2107-12-30 00:00:00';

    /** Folder ids already written by the running streamTo(): a parent cycle cannot loop. */
    private array $visited = [];

    /** Archive paths of files whose content could not be read. */
    private array $missing = [];

    private int $fileCount = 0;

    private int $folderCount = 0;

    private int $byteCount = 0;

    private DateTimeZone $zone;

    /**
     * Write a ZIP of the given files and folders (recursively, live rows
     * only) to $outputStream.
     *
     * Entries are stored without compression (the payload is mostly media)
     * with data descriptors and ZIP64, so files above 4 GiB and archives of
     * any size work and no file is read twice. Each entry keeps the
     * modification time of the file, written in $zone (ZIP times carry no
     * zone; the extracting computer reads them as its local time).
     *
     * Names are made safe for every operating system (characters Windows
     * cannot store become "_") and unique per folder, case-insensitively:
     * two entries never overwrite each other on extraction. Files whose
     * content is gone from the store are skipped and listed in a text file
     * at the root of the archive.
     *
     * Once the first byte is out the HTTP status cannot change any more: an
     * exception here leaves a truncated archive, and the caller logs it.
     *
     * @param  resource  $outputStream
     * @param  iterable<File>  $files
     * @return array{files: int, folders: int, bytes: int, missing: list<string>}
     */
    public function streamTo($outputStream, iterable $files, ?DateTimeZone $zone = null): array
    {
        $this->zone = $zone ?? self::defaultZone();
        $this->visited = [];
        $this->missing = [];
        $this->fileCount = 0;
        $this->folderCount = 0;
        $this->byteCount = 0;

        $meta = stream_get_meta_data($outputStream);

        $zip = new ZipStream(
            outputStream: $outputStream,
            defaultCompressionMethod: CompressionMethod::STORE,
            enableZip64: true,
            defaultEnableZeroHeader: true,
            sendHttpHeaders: false,
            // Push every block to the client as it is produced; only when
            // the archive goes to the HTTP response.
            flushOutput: ($meta['uri'] ?? '') === 'php://output',
        );

        /** @var array<string, true> $taken entry names used at the root */
        $taken = [];

        foreach ($files as $file) {
            if (! $file instanceof File || $file->is_trashed) {
                continue;
            }

            if ($file->isFolder()) {
                $this->streamFolder($zip, $file, '', $taken);
            } else {
                $this->streamFile($zip, $file, '', $taken);
            }
        }

        if ($this->missing !== []) {
            $this->addMissingNote($zip, $taken);
        }

        $zip->finish();

        return [
            'files' => $this->fileCount,
            'folders' => $this->folderCount,
            'bytes' => $this->byteCount,
            'missing' => $this->missing,
        ];
    }

    /** The zone entry times are written in when the caller gives none. */
    public static function defaultZone(): DateTimeZone
    {
        $zone = config('tidebox.media_timezone');

        try {
            return new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * A folder and everything live below it, one query per CHUNK children,
     * so a folder of any size is never loaded whole. A folder without any
     * written entry below it becomes a directory entry of its own.
     *
     * @param  array<string, true>  $taken  names used in the parent directory
     */
    private function streamFolder(ZipStream $zip, File $folder, string $prefix, array &$taken): bool
    {
        $id = (string) $folder->id;

        if (isset($this->visited[$id])) {
            return false;
        }

        $this->visited[$id] = true;

        $path = $prefix.$this->entryName($folder->name, $taken).'/';

        /** @var array<string, true> $childTaken */
        $childTaken = [];
        $written = false;

        $children = File::query()
            ->where('parent_id', $id)
            ->where('user_id', $folder->user_id)
            ->notTrashed()
            ->lazyById(self::CHUNK, 'id');

        foreach ($children as $child) {
            $written = ($child->isFolder()
                ? $this->streamFolder($zip, $child, $path, $childTaken)
                : $this->streamFile($zip, $child, $path, $childTaken)) || $written;
        }

        if (! $written) {
            $zip->addDirectory(
                fileName: $path,
                lastModificationDateTime: $this->entryTime($folder->modified_at ?? $folder->updated_at ?? $folder->created_at),
            );
        }

        $this->folderCount++;

        // Something was written for this folder either way.
        return true;
    }

    /**
     * One file. The blob is opened before its entry header is written, so a
     * blob that is gone costs a line in the "missing" list, never a broken
     * entry.
     *
     * @param  array<string, true>  $taken  names used in the parent directory
     */
    private function streamFile(ZipStream $zip, File $file, string $prefix, array &$taken): bool
    {
        $name = $this->entryName($file->name, $taken);

        // A row without a blob that claims no content is an empty file.
        if (! $file->disk_path && (int) $file->size === 0) {
            $zip->addFile(
                fileName: $prefix.$name,
                data: '',
                lastModificationDateTime: $this->entryTime($file->modified_at ?? $file->created_at),
            );
            $this->fileCount++;

            return true;
        }

        $stream = $this->openBlob($file);

        if ($stream === null) {
            $this->missing[] = $prefix.$name;

            return false;
        }

        try {
            $zip->addFileFromStream(
                fileName: $prefix.$name,
                stream: $stream,
                lastModificationDateTime: $this->entryTime($file->modified_at ?? $file->created_at),
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->fileCount++;
        $this->byteCount += (int) $file->size;

        return true;
    }

    /** @return resource|null a readable stream of the file's content */
    private function openBlob(File $file)
    {
        if (! $file->disk_path) {
            return null;
        }

        $store = app(BlobStore::class);

        try {
            if ($store->isLocal()) {
                $path = $store->absolutePath($file->disk_path);

                if (! is_file($path) || ! is_readable($path)) {
                    return null;
                }

                $stream = @fopen($path, 'rb');

                return is_resource($stream) ? $stream : null;
            }

            $stream = $store->disk()->readStream($file->disk_path);

            return is_resource($stream) ? $stream : null;
        } catch (Throwable $e) {
            Log::warning('ZIP download: blob could not be opened', [
                'file' => $file->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * A text file at the root that lists what could not be included, so a
     * missing file never goes unnoticed in an archive that otherwise opens
     * fine.
     *
     * @param  array<string, true>  $taken
     */
    private function addMissingNote(ZipStream $zip, array &$taken): void
    {
        $lines = [__('zip.missing_intro', ['count' => count($this->missing)]), ''];

        foreach ($this->missing as $path) {
            $lines[] = $path;
        }

        $zip->addFile(
            fileName: $this->entryName(__('zip.missing_name'), $taken),
            data: implode("\r\n", $lines)."\r\n",
            lastModificationDateTime: $this->entryTime(null),
        );

        Log::warning('ZIP download: files without content were skipped', [
            'count' => count($this->missing),
        ]);
    }

    /**
     * The name an item gets in the archive: safe on Windows, macOS and
     * Linux, and not yet used in its directory (compared the way Windows and
     * macOS compare names: case-insensitively, trailing dots and spaces
     * ignored). Clashes get the usual " (2)" suffix.
     *
     * @param  array<string, true>  $taken
     */
    private function entryName(string $name, array &$taken): string
    {
        $safe = self::safeName($name);
        $unique = UniqueName::for($safe, fn (string $candidate): bool => isset($taken[self::nameKey($candidate)]));
        $taken[self::nameKey($unique)] = true;

        return $unique;
    }

    /** One path segment that every common unzip tool extracts as it is. */
    private static function safeName(string $name): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }

        $name = FileName::normalize($name);

        // Control characters, path separators and what Windows cannot store.
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '_', $name) ?? $name;
        $name = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '_', $name);

        // Windows drops trailing dots and spaces on extraction.
        $name = rtrim($name, '. ');

        if ($name === '' || trim($name) === '') {
            return '_';
        }

        return $name;
    }

    /** How a name is compared for clashes inside one directory. */
    private static function nameKey(string $name): string
    {
        return mb_strtolower(rtrim($name, '. '), 'UTF-8');
    }

    /** A timestamp in the archive's zone, kept inside the range ZIP can store. */
    private function entryTime(?DateTimeInterface $time): DateTimeInterface
    {
        $time = CarbonImmutable::instance($time ?? now())->setTimezone($this->zone);

        $min = CarbonImmutable::parse(self::DOS_MIN, 'UTC');
        $max = CarbonImmutable::parse(self::DOS_MAX, 'UTC');

        if ($time->lessThan($min)) {
            return $min->setTimezone($this->zone);
        }

        if ($time->greaterThan($max)) {
            return $max->setTimezone($this->zone);
        }

        return $time;
    }
}
