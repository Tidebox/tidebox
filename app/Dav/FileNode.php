<?php

namespace App\Dav;

use App\Models\File;
use App\Services\FileWriter;
use App\Services\WriteOptions;
use Illuminate\Support\Facades\Log;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\IFile;
use Sabre\DAV\IProperties;
use Sabre\DAV\PropPatch;
use Throwable;

/**
 * A file of the signed-in user over WebDAV.
 */
class FileNode implements IFile, IProperties
{
    public function __construct(private DavContext $context, private File $file) {}

    public function model(): File
    {
        return $this->file;
    }

    // ── IFile ────────────────────────────────────────────────────────────────

    /**
     * The content as a stream. A row whose blob is gone (a disk problem, a
     * restore from an older backup) is a 404, not a server error.
     *
     * @return resource|string
     */
    public function get()
    {
        $path = $this->file->disk_path;

        if ($path === null || $path === '') {
            if ((int) $this->file->size === 0) {
                return '';
            }

            throw $this->missingContent();
        }

        try {
            $stream = File::storage()->readStream($path);
        } catch (Throwable $e) {
            if (! $this->blobExists($path)) {
                throw $this->missingContent();
            }

            throw $e;
        }

        if (! is_resource($stream)) {
            throw $this->missingContent();
        }

        return $stream;
    }

    /**
     * PUT on an existing file: new content through FileWriter::overwrite().
     * The new bytes are stored and checked first (announced length, quota,
     * free disk), so a truncated or refused upload never replaces the good
     * content. The content they replace becomes a version; WebDAV is a
     * writer that saves often, so a burst of saves keeps one version from
     * before the burst (see File::replaceContents()). Identical bytes
     * change nothing but the modification time.
     *
     * The file keeps its id, name, folder, star and links.
     *
     * @param  resource|string|null  $data
     */
    public function put($data): ?string
    {
        $userId = $this->context->userId();

        $file = File::query()
            ->whereKey($this->file->getKey())
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->notTrashed()
            ->first();

        if ($file === null) {
            throw new NotFound('This file no longer exists.');
        }

        $modifiedAt = $this->context->clientMtime();
        $stream = DavHelper::bodyStream($data);

        // Receiving and hashing a large file takes longer than the default limit.
        @set_time_limit(0);

        try {
            $result = DavHelper::translate(fn () => app(FileWriter::class)->overwrite($file, $stream, new WriteOptions(
                modifiedAt: $modifiedAt,
                expectedSize: $this->context->expectedBodyLength(),
                coalesce: true,
            )));
        } finally {
            if (! is_resource($data) && is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->context->forgetQuota();

        if ($modifiedAt !== null) {
            $this->context->markMtimeApplied();
        }

        $this->file = $result->file;

        return $result->file->etag();
    }

    public function getContentType(): string
    {
        return DavHelper::contentType($this->file->mime_type);
    }

    public function getETag(): string
    {
        return $this->file->etag();
    }

    public function getSize(): int
    {
        return max(0, (int) $this->file->size);
    }

    // ── INode ────────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return $this->file->name;
    }

    public function setName($name): void
    {
        $this->file = NodeOps::rename($this->context, $this->file, $name);
    }

    public function delete(): void
    {
        // Soft delete: WebDAV deletions land in the Tidebox trash.
        NodeOps::trash($this->context, $this->file);
    }

    /** When the content last changed (rename, move and star leave it alone). */
    public function getLastModified(): ?int
    {
        return ($this->file->modified_at ?? $this->file->updated_at ?? $this->file->created_at)?->getTimestamp();
    }

    // ── IProperties ──────────────────────────────────────────────────────────

    public function propPatch(PropPatch $propPatch): void
    {
        DavHelper::patchProperties($propPatch, $this->file, $this->context);
    }

    /**
     * @param  array<int, string>  $properties
     * @return array<string, string>
     */
    public function getProperties($properties): array
    {
        return DavHelper::deadProperties(is_array($properties) ? $properties : [], $this->file);
    }

    // ── Private ──────────────────────────────────────────────────────────────

    private function blobExists(string $path): bool
    {
        try {
            return File::storage()->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    private function missingContent(): NotFound
    {
        Log::warning('WebDAV: the content of a file is missing from the blob store.', [
            'file_id' => (string) $this->file->getKey(),
            'disk_path' => $this->file->disk_path,
        ]);

        return new NotFound('The content of this file is missing on the server.');
    }
}
