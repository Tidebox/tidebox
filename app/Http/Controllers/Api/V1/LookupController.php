<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Support\FilePaths;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * POST /api/v1/files/lookup: which contents the account already has, by
 * SHA-256 (the duplicate check of camera backup). One query per request
 * of up to 1000 hashes on the partial index files_user_sha256_idx (live
 * files); the trash only when asked.
 */
class LookupController extends ApiController
{
    public const MAX_ITEMS = 1000;

    /** Files listed per hash. */
    public const FILES_PER_HASH = 10;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*' => ['required', 'array'],
            'items.*.sha256' => ['required', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/'],
            'items.*.size' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'include_trashed' => ['sometimes', 'boolean'],
        ]);

        $userId = $this->userId($request);
        $hashes = array_values(array_unique(array_map(
            fn (array $item) => strtolower((string) $item['sha256']),
            $data['items'],
        )));

        $found = $this->find($userId, $hashes, false);

        if ($request->boolean('include_trashed')) {
            $found = $found->merge($this->find($userId, $hashes, true));
        }

        FilePaths::for($found);

        /** @var array<string, list<File>> $byHash */
        $byHash = [];

        foreach ($found as $file) {
            $byHash[strtolower((string) $file->sha256)][] = $file;
        }

        $results = [];

        foreach ($data['items'] as $item) {
            $sha = strtolower((string) $item['sha256']);
            $size = isset($item['size']) ? (int) $item['size'] : null;

            $files = array_values(array_filter(
                $byHash[$sha] ?? [],
                fn (File $file) => $size === null || (int) $file->size === $size,
            ));

            $files = array_slice($files, 0, self::FILES_PER_HASH);

            $results[] = [
                'sha256' => $sha,
                'size' => $size,
                'found' => $files !== [],
                'files' => array_map(fn (File $file) => [
                    'id' => (string) $file->id,
                    'parent_id' => $file->parent_id === null ? null : (string) $file->parent_id,
                    'parent_path' => (string) $file->getAttribute('parent_path'),
                    'name' => $file->name,
                    'size' => (int) $file->size,
                    'modified_at' => FileItem::date($file->modified_at ?? $file->created_at),
                    'is_trashed' => (bool) $file->is_trashed,
                ], $files),
            ];
        }

        return response()->json(['results' => $results]);
    }

    /**
     * Files with these checksums, live or in the trash, newest first.
     *
     * @param  list<string>  $hashes
     * @return Collection<int, File>
     */
    private function find(int $userId, array $hashes, bool $trashed): Collection
    {
        // The exact predicate of the partial index on PostgreSQL.
        return File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->where('is_trashed', $trashed)
            ->whereNotNull('sha256')
            ->whereIn('sha256', $hashes)
            ->orderByDesc('modified_at')
            ->orderBy('id')
            ->get(['id', 'user_id', 'parent_id', 'name', 'size', 'sha256', 'is_trashed', 'modified_at', 'created_at']);
    }
}
