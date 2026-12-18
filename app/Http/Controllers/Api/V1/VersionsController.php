<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Resources\Api\FileItem;
use App\Http\Responses\BlobResponder;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileVersions;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Earlier contents of a file: list, download, restore. (people_sharing) Of
 * a file shared with the user, with "edit" only, as in the web app.
 */
class VersionsController extends ApiController
{
    public function __construct(private FileVersions $versions) {}

    /** GET /api/v1/files/{file}/versions */
    public function index(Request $request, string $file): JsonResponse
    {
        return response()->json($this->payload($this->reachableFile($request, $file, 'edit')));
    }

    /** GET|HEAD /api/v1/files/{file}/versions/{version}/content */
    public function content(Request $request, string $file, string $version): Response
    {
        $item = $this->reachableFile($request, $file, 'edit');
        $row = $this->versionOf($item, $version);

        if (! $row->disk_path) {
            throw ApiProblem::notFound();
        }

        return BlobResponder::make($request, $row->disk_path, FileVersions::downloadName($item->name, $row->version), [
            // Versions written before the column existed have no type of
            // their own; the file's current one is the best guess.
            'mime' => $row->mime_type ?: $item->mime_type,
            'disposition' => 'attachment',
            'etag' => BlobResponder::etagFor($row->disk_path),
            'lastModified' => $row->modified_at ?? $row->created_at,
        ]);
    }

    /** POST /api/v1/files/{file}/versions/{version}/restore */
    public function restore(Request $request, string $file, string $version): JsonResponse
    {
        $item = $this->reachableFile($request, $file, 'edit');
        $row = $this->versionOf($item, $version);

        if ($item->is_trashed) {
            throw ApiProblem::trashed('The file is in the trash. Restore it from the trash first.');
        }

        if (! $this->versions->blobExists($row->disk_path)) {
            throw new ApiProblem(409, 'blob_missing', 'The content of this version is missing on the server.');
        }

        try {
            File::query()->findOrFail($item->id)->restoreVersion($row);
        } catch (ModelNotFoundException) {
            // Deleted or pruned by a concurrent write since it was listed.
            throw ApiProblem::notFound('This version no longer exists.');
        }

        $fresh = $this->reload($item);

        return response()->json([
            'restored' => $row->version,
            'item' => $this->itemJson($request, $fresh),
            ...$this->payload($fresh),
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(File $file): array
    {
        return $this->versions->payload($file, fn ($date) => FileItem::date($date));
    }

    private function versionOf(File $file, string $version): FileVersion
    {
        $row = Str::isUuid($version)
            ? FileVersion::query()->whereKey(strtolower($version))->where('file_id', $file->id)->first()
            : null;

        return $row ?? throw ApiProblem::notFound('No such version.');
    }
}
