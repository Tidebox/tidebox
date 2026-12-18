<?php

namespace App\Http\Controllers;

use App\Http\Resources\FileData;
use App\Http\Responses\BlobResponder;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileVersions;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Version history of a file: list, download, restore and delete earlier
 * contents. Everything but the download answers JSON; errors carry a
 * stable machine code next to an English message:
 *
 *   404 not_found      the version is gone (deleted, pruned, restored)
 *   409 trashed        the file is in the trash: restore it first
 *   409 blob_missing   the bytes of the version are no longer on disk
 *
 * A folder, or a version that belongs to another file, is a plain 404.
 */
class FileVersionsController extends Controller
{
    /** Most versions listed at once (the totals still cover all of them). */
    public const LIST_MAX = FileVersions::LIST_MAX;

    /**
     * GET /files/{file}/versions
     *
     * {file, keep, min_interval, count, total_size, truncated, versions}
     * with versions newest first.
     */
    public function index(File $file): JsonResponse
    {
        // Earlier contents are for those who may change the file: the
        // owner, or someone it is shared with "Can edit".
        $this->authorize('update', $file);
        $this->ensureFile($file);

        return response()->json($this->payload($file));
    }

    /** GET /files/{file}/versions/{version}/download */
    public function download(Request $request, File $file, FileVersion $version): Response
    {
        $this->authorize('update', $file);
        $this->ensureFile($file);
        $this->ensureVersionOf($file, $version);

        if (! $version->disk_path) {
            abort(404);
        }

        return BlobResponder::make($request, $version->disk_path, FileVersions::downloadName($file->name, $version->version), [
            // Versions written before the column existed have no type of
            // their own; the file's current one is the best guess.
            'mime' => $version->mime_type ?: $file->mime_type,
            'disposition' => 'attachment',
            'etag' => BlobResponder::etagFor($version->disk_path),
            'lastModified' => $version->modified_at ?? $version->created_at,
        ]);
    }

    /**
     * POST /files/{file}/versions/{version}/restore
     *
     * The version becomes the current content; what the file held until
     * now becomes the newest version. The name stays, the type comes back
     * with the bytes.
     *
     * There is no quota check: the bytes of a version are already counted
     * in the user's usage. With versioning on, the two blobs only swap
     * roles (usage is unchanged); with versioning off (versions_keep = 0,
     * old versions left from before) the outgoing content is dropped and
     * usage goes down. A restore can never push the user over the quota.
     */
    public function restore(File $file, FileVersion $version): JsonResponse
    {
        $this->authorize('update', $file);
        $this->ensureFile($file);
        $this->ensureVersionOf($file, $version);

        if ($file->is_trashed) {
            return $this->error(409, 'trashed', 'The file is in the trash. Restore it from the trash first.');
        }

        if (! $this->blobExists($version->disk_path)) {
            return $this->error(409, 'blob_missing', 'The content of this version is missing on the server.');
        }

        try {
            $file->restoreVersion($version);
        } catch (ModelNotFoundException) {
            // Deleted or pruned by a concurrent write since it was listed.
            return $this->error(404, 'not_found', 'This version no longer exists.');
        }

        $file->refresh();

        return response()->json([
            'restored' => $version->version,
            'item' => FileData::from($file),
            ...$this->payload($file),
        ]);
    }

    /** DELETE /files/{file}/versions/{version} */
    public function destroy(File $file, FileVersion $version): JsonResponse
    {
        // Deleting history is the owner's; restoring is editing.
        $this->authorize('own', $file);
        $this->ensureFile($file);
        $this->ensureVersionOf($file, $version);

        $file->deleteVersion($version);

        return response()->json([
            'deleted' => 1,
            ...$this->payload($file),
        ]);
    }

    /** DELETE /files/{file}/versions: the whole history, the current content stays. */
    public function destroyAll(File $file): JsonResponse
    {
        $this->authorize('own', $file);
        $this->ensureFile($file);

        $deleted = $file->deleteAllVersions();

        return response()->json([
            'deleted' => $deleted,
            ...$this->payload($file),
        ]);
    }

    /** @see FileVersions::downloadName() */
    public static function downloadName(string $name, int $version): string
    {
        return FileVersions::downloadName($name, $version);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(File $file): array
    {
        return app(FileVersions::class)->payload($file);
    }

    private function ensureFile(File $file): void
    {
        abort_if($file->isFolder(), 404);
    }

    private function ensureVersionOf(File $file, FileVersion $version): void
    {
        abort_unless((string) $version->file_id === (string) $file->getKey(), 404);
    }

    private function blobExists(?string $path): bool
    {
        return app(FileVersions::class)->blobExists($path);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
