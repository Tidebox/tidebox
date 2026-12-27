<?php

namespace App\Services\Users;

use App\Models\File;
use App\Models\FileGrant;
use App\Models\FileVersion;
use App\Models\Import;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\BlobStore;
use App\Services\UploadSessionService;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes a disabled account and everything it stores (run by the queued
 * App\Jobs\DeleteUserAccount, asked for by AccountManager::delete()).
 *
 * The same steps as the rest of the app, in this order:
 *  1. browser sessions are removed and open uploads cancelled
 *     (UploadSessionService::cancel: part files, staged blobs), the
 *     account's own and those it opened in folders shared with it; every
 *     people share it gave or received goes (file_grants), and so do its
 *     imports;
 *  2. every top-level item of the account, trash included, goes through
 *     File::forceDeleteTree(), the path of tidebox:purge-trash: rows
 *     deepest level first (versions, shares, album entries and media
 *     details cascade with their file), then the blobs and thumbnails the
 *     rows named, after the commit; the file_changes triggers record the
 *     deletions like any other;
 *  3. what is left in the account's own folders of the store
 *     (cloudspace/{uid}/..., previews/{uid}/..., the scratch upload
 *     folders) is removed, but only when no row of any account still
 *     points into them: never another account's blob;
 *  4. the user row is deleted: devices, app passwords, albums, passkeys,
 *     upload sessions, sign-in requests, links, ML data and the rest
 *     cascade (see the migrations).
 *
 * Idempotent: every step can run again after a failure, and an account
 * that is already gone is a success.
 */
final class AccountDeletion
{
    /** Top-level items taken per round. */
    private const BATCH = 200;

    public function __construct(
        private readonly UserSessions $sessions,
        private readonly BlobStore $blobs,
        private readonly UploadSessionService $uploads,
    ) {}

    /**
     * Delete the account. True when it is gone, false when it is refused
     * (no longer disabled: someone enabled it again meanwhile).
     */
    public function run(int $userId): bool
    {
        $user = User::query()->find($userId);

        if ($user === null) {
            Log::info('Account deletion: the account is already gone.', ['user' => $userId]);

            return true;
        }

        if (! $user->isDisabled()) {
            Log::warning('Account deletion refused: the account is not disabled.', ['user' => $userId]);
            User::query()->whereKey($userId)->update(['deleting_at' => null]);

            return false;
        }

        $started = microtime(true);
        Log::info('Account deletion started.', ['user' => $userId]);

        $this->sessions->forget($user);
        $this->cancelUploads($userId);

        // A disabled account already reaches nothing and shares nothing
        // (FileAccess); its grants also cascade with the user row and its
        // files, but they go first so nothing points at a half-deleted tree.
        FileGrant::query()
            ->where('owner_id', $userId)
            ->orWhere('grantee_id', $userId)
            ->delete();

        // An import at work notices at its next commit and writes nothing more.
        Import::query()->where('user_id', $userId)->delete();

        $items = $this->deleteFiles($userId);
        $swept = $this->sweepStore($userId);

        // Everything else of the account cascades. The change log rows of
        // the deletions are left to its daily prune (they hold ids only).
        User::query()->whereKey($userId)->delete();

        File::flushUsage($userId);

        Log::info('Account deleted.', [
            'user' => $userId,
            'trees' => $items,
            'store_folders_removed' => $swept,
            'seconds' => round(microtime(true) - $started, 1),
        ]);

        return true;
    }

    /**
     * Cancel the uploads that are still receiving bytes: into the account's
     * folders, and the account's own into folders shared with it.
     */
    private function cancelUploads(int $userId): void
    {
        UploadSession::query()
            ->where(fn ($query) => $query->where('user_id', $userId)->orWhere('uploaded_by', $userId))
            ->orderBy('id')
            ->each(function (UploadSession $session): void {
                try {
                    $this->uploads->cancel($session);
                } catch (Throwable $e) {
                    // Its rows go with the account; its files with step 3.
                    report($e);
                }
            });
    }

    /**
     * Delete every file and folder of the account, trash included, the way
     * the trash purge does. Returns how many trees were deleted.
     *
     * Top-level items first, then, while rows of the account remain
     * (written meanwhile, or whose parent belongs elsewhere), whatever is
     * left, a tree at a time, until a round removes nothing more.
     */
    private function deleteFiles(int $userId): int
    {
        $count = 0;

        do {
            $roots = File::query()
                ->where('user_id', $userId)
                ->whereNull('parent_id')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            foreach ($roots as $root) {
                // A failure stops the run: the job fails, the account
                // stays disabled and the admin can ask again.
                $root->forceDeleteTree();
                $count++;
            }
        } while ($roots->count() === self::BATCH);

        $left = File::query()->where('user_id', $userId)->count();

        while ($left > 0) {
            $rows = File::query()
                ->where('user_id', $userId)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            foreach ($rows as $row) {
                // An earlier tree of this round may have taken it already.
                if (File::query()->whereKey($row->getKey())->exists()) {
                    $row->forceDeleteTree();
                    $count++;
                }
            }

            $before = $left;
            $left = File::query()->where('user_id', $userId)->count();

            if ($left >= $before) {
                break;
            }
        }

        if ($left > 0) {
            // Rows the tree walk cannot reach: they go with the user row
            // (cascade), their blobs with the sweep of the account's folders.
            Log::warning('Account deletion: files the tree walk did not reach are left to the cascade.', [
                'user' => $userId,
                'rows' => $left,
            ]);
        }

        return $count;
    }

    /**
     * Remove the account's own folders of the store and of the scratch
     * directory. Skipped (and logged) when a row of any account still
     * points into them. Returns how many folders were removed.
     */
    private function sweepStore(int $userId): int
    {
        $prefix = "cloudspace/{$userId}/";

        $referenced = File::query()
            ->where(fn ($query) => $query
                ->where('disk_path', 'like', $prefix.'%')
                ->orWhere('thumb_path', 'like', $prefix.'%'))
            ->exists()
            || FileVersion::query()->where('disk_path', 'like', $prefix.'%')->exists();

        if ($referenced) {
            Log::warning('Account deletion: rows still point into the account\'s store folder; it is left in place.', [
                'user' => $userId,
                'folder' => $prefix,
            ]);

            return 0;
        }

        $removed = 0;
        $blobDisk = File::storage();
        $thumbDisk = File::thumbStorage();
        $targets = [
            [$blobDisk, "cloudspace/{$userId}"],
            [$thumbDisk, "cloudspace/{$userId}"],
            [$thumbDisk, "previews/{$userId}"],
        ];

        foreach ($targets as [$disk, $directory]) {
            try {
                if ($disk->directoryExists($directory) && $disk->deleteDirectory($directory)) {
                    $removed++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        try {
            $tmp = $this->blobs->tmpRoot();

            foreach (["{$tmp}/uploads/{$userId}", "{$tmp}/chunks/{$userId}"] as $directory) {
                if (is_dir($directory) && Filesystem::deleteDirectory($directory)) {
                    $removed++;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $removed;
    }
}
