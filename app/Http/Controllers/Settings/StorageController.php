<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\StorageUsage;
use App\Support\FilePaths;
use App\Support\QuotaGuard;
use App\Support\StorageAllocation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Settings > Storage: how the user's space splits into current files,
 * version history and trash; the files with the largest history; the
 * retention policy; a way to drop every version at once; and, for admins,
 * the space given to Tidebox on the server's disk.
 */
class StorageController extends Controller
{
    /** Files listed under "largest version history". */
    public const TOP_FILES = 25;

    /** Files whose versions are deleted per transaction. */
    private const DELETE_CHUNK = 100;

    public function index(Request $request): Response
    {
        $userId = (int) $request->user()->id;

        return Inertia::render('settings/Storage', [
            'breakdown' => $this->breakdown($userId),
            'topFiles' => $this->topFiles($userId),
            'policy' => [
                'versionsKeep' => max(0, (int) config('tidebox.versions_keep')),
                'versionsMinInterval' => max(0, (int) config('tidebox.versions_min_interval')),
                'trashRetentionDays' => max(0, (int) config('tidebox.trash_retention_days')),
                // This account's limit: its own quota or what the server
                // allocation leaves it, whichever is smaller (0 = none).
                'quota' => QuotaGuard::limit($userId),
            ],
            // The server's disk and the space given to Tidebox: admins only.
            'allocation' => Gate::allows('admin') ? StorageAllocation::current() : null,
        ]);
    }

    /**
     * DELETE settings/storage/versions: every version of every file of the
     * user (current contents stay). Works through the files in chunks, each
     * its own transaction, so a large history never holds one huge lock;
     * blobs go only after their rows are committed, and only when nothing
     * refers to them any more.
     */
    public function destroyVersions(Request $request): RedirectResponse
    {
        $userId = (int) $request->user()->id;
        $deleted = 0;
        $lastId = null;

        while (true) {
            // Keyset over the file ids: a chunk that deletes nothing (rows
            // gone in between) cannot make the loop run forever.
            $fileIds = DB::table('file_versions')
                ->join('files', 'files.id', '=', 'file_versions.file_id')
                ->where('files.user_id', $userId)
                ->when($lastId !== null, fn ($query) => $query->where('files.id', '>', $lastId))
                ->orderBy('files.id')
                ->distinct()
                ->limit(self::DELETE_CHUNK)
                ->pluck('files.id')
                ->map(fn ($id) => (string) $id)
                ->all();

            if ($fileIds === []) {
                break;
            }

            $lastId = end($fileIds);

            $deleted += DB::transaction(function () use ($fileIds, $userId): int {
                // Same lock order as File::replaceContents() and
                // File::restoreVersion(): the file rows, then their versions.
                File::query()
                    ->whereIn('id', $fileIds)
                    ->where('user_id', $userId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');

                $rows = FileVersion::query()
                    ->whereIn('file_id', $fileIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'disk_path']);

                if ($rows->isEmpty()) {
                    return 0;
                }

                FileVersion::query()->whereIn('id', $rows->pluck('id')->all())->delete();

                $paths = $rows->pluck('disk_path')->all();

                DB::afterCommit(fn () => File::discardUnreferencedBlobs($paths));

                return $rows->count();
            });
        }

        File::flushUsage($userId);

        Inertia::flash('versionsDeleted', $deleted);

        return to_route('settings.storage');
    }

    /**
     * @return array{files: array{bytes: int, count: int}, trash: array{bytes: int, count: int, items: int}, versions: array{bytes: int, count: int, files: int}, total: int}
     */
    private function breakdown(int $userId): array
    {
        return app(StorageUsage::class)->breakdown($userId);
    }

    /**
     * The files whose history takes the most space, from one grouped query,
     * with the folder each one is in.
     *
     * @return list<array<string, mixed>>
     */
    private function topFiles(int $userId): array
    {
        $columns = ['files.id', 'files.user_id', 'files.parent_id', 'files.name', 'files.mime_type', 'files.size', 'files.is_trashed', 'files.modified_at', 'files.created_at'];

        $files = File::query()
            ->join('file_versions', 'file_versions.file_id', '=', 'files.id')
            ->where('files.user_id', $userId)
            ->groupBy($columns)
            ->select($columns)
            ->selectRaw('count(file_versions.id) as versions_count, coalesce(sum(file_versions.size), 0) as versions_size, max(file_versions.created_at) as versions_latest')
            ->orderByDesc('versions_size')
            ->orderBy('files.id')
            ->limit(self::TOP_FILES)
            ->get();

        FilePaths::for($files);

        return $files->map(fn (File $file): array => [
            'id' => $file->id,
            'parent_id' => $file->parent_id,
            'name' => $file->name,
            'mime_type' => $file->mime_type,
            'size' => (int) $file->size,
            'is_trashed' => (bool) $file->is_trashed,
            'parent_path' => (string) $file->getAttribute('parent_path'),
            'versions_count' => (int) $file->getAttribute('versions_count'),
            'versions_size' => (int) $file->getAttribute('versions_size'),
            'versions_latest' => self::isoDate($file->getAttribute('versions_latest')),
        ])->values()->all();
    }

    private static function isoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toISOString();
        } catch (Throwable) {
            return null;
        }
    }
}
