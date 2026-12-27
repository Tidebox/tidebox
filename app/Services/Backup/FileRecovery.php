<?php

namespace App\Services\Backup;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Models\BackupDestination;
use App\Models\File;
use App\Services\BlobStore;
use App\Services\FileTree;
use App\Services\FileWriter;
use App\Services\MediaMetadata;
use App\Services\WriteOptions;
use App\Support\QuotaGuard;
use App\Support\StoreMutationLock;
use App\Support\UniqueName;
use App\Support\WriteActor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File as Files;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recovers single files from a backup Tidebox made (docs/backups.md).
 *
 * Every backup holds a list of each account's files (CatalogWriter).
 * open() takes the list of one account out of a backup and opens it for
 * browsing (RecoveryCatalog); recover() brings back what was picked from
 * it, into a new folder at the top of the account's files. Nothing that
 * exists is changed or overwritten.
 *
 * list(), open() and recover() talk to the destination and run in the
 * backup service (App\Jobs\RecoverFiles), holding the lock of Workspace.
 * The rest only reads the work folder and serves the page.
 */
final class FileRecovery
{
    /** An opened list is used again for this long; then what became of the files is looked at anew. */
    private const FRESH = 3600;

    /** An opened list is deleted after this long. */
    private const KEEP = 86400;

    /** Files and bytes asked of restic at a time: what the scratch folder holds at most, and one step of the progress. */
    private const GROUP_FILES = 500;

    private const GROUP_BYTES = 1024 ** 3;

    /** Names of files that could not be recovered, kept for the page. */
    private const SKIPPED_KEPT = 20;

    public function __construct(
        private Destinations $destinations,
        private Restic $restic,
        private FileTree $tree,
        private FileWriter $writer,
        private BlobStore $blobs,
    ) {}

    // ── For the page ────────────────────────────────────────────────────────

    /** The opened list of an account's files in a backup, or null when it is not open (any more). */
    public function catalog(int $userId, int $destinationId, string $snapshotId, bool $fresh = false): ?RecoveryCatalog
    {
        $file = self::catalogFile($userId, $destinationId, $snapshotId);

        if ((int) @filemtime($file) < time() - ($fresh ? self::FRESH : self::KEEP)) {
            return null;
        }

        return RecoveryCatalog::open($file, $userId);
    }

    /**
     * Refuse what cannot fit, before anything is asked of the backup.
     *
     * @throws ResticException
     */
    public function assertRoom(int $userId, int $bytes): void
    {
        $remaining = QuotaGuard::remaining($userId);

        if ($remaining !== null && $bytes > $remaining) {
            throw new ResticException(ResticException::QUOTA, 'What was picked does not fit in the space left.');
        }

        $writable = $this->blobs->writableBytes();

        if ($writable !== null && $bytes > $writable) {
            throw new ResticException(ResticException::SERVER_FULL, 'What was picked does not fit on the disk of this server.');
        }
    }

    // ── In the backup service ───────────────────────────────────────────────

    /** Read again which backups a destination holds. */
    public function list(BackupDestination $destination): void
    {
        SnapshotList::save($destination->id, SnapshotList::recognise(
            $this->restic->snapshots($this->connect($destination), $this->password(), readOnly: true),
        ));
    }

    /** Take an account's list of files out of a backup and open it. */
    public function open(int $userId, BackupDestination $destination, string $snapshotId): RecoveryCatalog
    {
        self::prune();

        $snapshot = $this->snapshot($destination, $snapshotId);
        $scratch = Workspace::ensure().'/recover/list-'.bin2hex(random_bytes(6));

        try {
            try {
                $restored = $this->restic->restore(
                    $this->connect($destination),
                    $this->password(),
                    $snapshot['id'],
                    $snapshot['stage'].'/'.CatalogWriter::FOLDER,
                    $scratch,
                    only: [CatalogWriter::name($userId)],
                );
            } catch (ResticException $e) {
                // A backup made before the lists were part of it.
                if ($e->reason === ResticException::FAILED && str_contains($e->getMessage(), 'not found')) {
                    throw new ResticException(ResticException::NO_CATALOG, 'This backup holds no list of files.');
                }

                throw $e;
            }

            if ($restored['damaged']) {
                throw new ResticException(ResticException::DAMAGED, 'The list of files is damaged in this backup.');
            }

            $source = $scratch.'/'.CatalogWriter::name($userId);

            if (! is_file($source)) {
                throw new ResticException(ResticException::NO_CATALOG, 'This backup holds no list of the files of this account.');
            }

            return RecoveryCatalog::build($source, self::catalogFile($userId, $destination->id, $snapshotId), $userId, ['time' => $snapshot['time']]);
        } finally {
            Files::deleteDirectory($scratch);
        }
    }

    /**
     * Bring back what was picked, with everything in the folders among it,
     * into a new folder called $folderName.
     *
     * $report is called with what changed as the work goes on, at least
     * after every group of files; it returns false to stop the recovery.
     * What was recovered until then stays.
     *
     * @param  list<string>  $ids  of the backup's list
     * @param  callable(array<string, mixed>): bool  $report
     */
    public function recover(int $userId, BackupDestination $destination, string $snapshotId, array $ids, string $folderName, callable $report): void
    {
        WriteActor::run($userId, function () use ($userId, $destination, $snapshotId, $ids, $folderName, $report): void {
            $catalog = $this->catalog($userId, $destination->id, $snapshotId) ?? $this->open($userId, $destination, $snapshotId);
            $snapshot = $this->snapshot($destination, $snapshotId);
            $picked = $catalog->pick($ids);

            if ($picked['files'] + $picked['folders'] === 0) {
                throw new ResticException(ResticException::NOT_THERE, 'Nothing of what was picked is in this backup.');
            }

            $this->assertRoom($userId, $picked['bytes']);
            $repo = $this->connect($destination);
            $password = $this->password();
            $folders = $this->folders($userId, $catalog, $folderName, $report);
            $scratch = self::scratch();
            $anyDamaged = false;
            $done = ['files_total' => $picked['files'], 'bytes_total' => $picked['bytes'], 'files_done' => 0, 'bytes_done' => 0, 'media' => 0, 'skipped' => 0, 'skipped_names' => []];
            $shown = 0;
            $tell = static function (array $values = []) use (&$done, &$shown, $report): void {
                $values += $done;
                // Restored first, stored after: the bar never goes back.
                $values['bytes_done'] = $shown = max($shown, $values['bytes_done']);

                if (! $report($values)) {
                    throw new ResticException(ResticException::CANCELLED, 'The recovery was stopped.');
                }
            };
            $tell();

            try {
                foreach ($catalog->pickedFiles(self::GROUP_FILES, self::GROUP_BYTES) as $group) {
                    // Also what an interrupted recovery left (the lock is ours).
                    Files::deleteDirectory($scratch);

                    if (! @mkdir($scratch, 0700, true) && ! is_dir($scratch)) {
                        throw new ResticException(ResticException::FAILED, "The folder {$scratch} could not be created.");
                    }

                    $this->assertRoom($userId, array_sum(array_column($group, 'size')));
                    $only = array_values(array_filter(array_column($group, 'blob'), static fn (?string $blob): bool => $blob !== null && Restic::plainPath($blob)));

                    $damaged = false;

                    if ($only !== []) {
                        $before = $done['bytes_done'];
                        $damaged = $this->restic->restore($repo, $password, $snapshot['id'], $snapshot['blobs'], $scratch, static function (array $status) use ($tell, $before): void {
                            $tell(['bytes_done' => $before + (int) ($status['bytes_restored'] ?? 0)]);
                        }, $only, static function () use ($report): void {
                            if (! $report([])) {
                                throw new ResticException(ResticException::CANCELLED, 'The recovery was stopped.');
                            }
                        })['damaged'];
                    }

                    $anyDamaged = $anyDamaged || $damaged;

                    foreach ($group as $file) {
                        if ((! $damaged || self::intact($file, $scratch)) && $this->put($userId, $file, $scratch, $folders)) {
                            $done['files_done']++;
                            $done['media'] += MediaMetadata::isMedia('file', $file['mime']) ? 1 : 0;
                        } else {
                            $done['skipped']++;

                            if (count($done['skipped_names']) < self::SKIPPED_KEPT) {
                                $done['skipped_names'][] = $file['name'];
                            }
                        }

                        $done['bytes_done'] += $file['size'];
                        $tell();
                    }
                }
            } finally {
                Files::deleteDirectory($scratch);
            }

            if ($picked['files'] > 0 && $done['files_done'] === 0) {
                throw $anyDamaged
                    ? new ResticException(ResticException::DAMAGED, 'What was picked is damaged in this backup.')
                    : new ResticException(ResticException::NOT_THERE, 'The content of what was picked is not in this backup.');
            }

            // Folders with nothing in them come back too.
            foreach (array_keys($catalog->pickedFolders()) as $id) {
                $folders((string) $id, null);
            }

            $tell();
        });
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Whether a file came out of the backup whole, when restic reported
     * damaged data: what it leaves then can have holes. Without a checksum
     * there is no telling, so the file is not taken.
     *
     * @param  array{id: string, blob: ?string, size: int, sha256: ?string}  $file
     */
    private static function intact(array $file, string $scratch): bool
    {
        $source = $scratch.'/'.$file['blob'];

        if ($file['blob'] !== null && $file['sha256'] !== null && is_file($source)
            && filesize($source) === $file['size'] && hash_equals($file['sha256'], (string) hash_file('sha256', $source))) {
            return true;
        }

        Log::warning('A file to recover is damaged in the backup.', ['file' => $file['id'], 'blob' => $file['blob']]);

        return false;
    }

    /**
     * Put one restored file into its folder. False when the backup did not
     * hold it or it could not be stored; the others go on.
     *
     * @param  array{id: string, parent: string, name: string, size: int, modified: ?int, mime: ?string, blob: ?string, sha256: ?string}  $file
     * @param  callable(string, ?array<string, mixed>): array{0: ?string, 1: string}  $folders
     */
    private function put(int $userId, array $file, string $scratch, callable $folders): bool
    {
        $source = $scratch.'/'.$file['blob'];

        if ($file['blob'] === null || ! Restic::plainPath($file['blob']) || ! is_file($source)) {
            Log::warning('A file to recover is not in the backup.', ['file' => $file['id'], 'blob' => $file['blob']]);

            return false;
        }

        [$parentId, $name] = $folders($file['parent'], $file);

        return StoreMutationLock::shared(function () use ($userId, $file, $source, $parentId, $name): bool {
            $blob = $this->blobs->adoptLocalFile($source, $userId);

            try {
                $result = $this->writer->store($userId, $parentId, $name, $blob, new WriteOptions(
                    mime: $file['mime'],
                    modifiedAt: $file['modified'] !== null ? CarbonImmutable::createFromTimestamp($file['modified'], 'UTC') : null,
                    onConflict: WriteOptions::KEEP_BOTH,
                ));
            } catch (Throwable $e) {
                File::discardUnreferencedBlobs([$blob->path]);

                if ($e instanceof QuotaExceeded) {
                    throw new ResticException(ResticException::QUOTA, 'The space of the account is full.');
                }

                if ($e instanceof DiskFull) {
                    throw new ResticException(ResticException::SERVER_FULL, 'The disk of this server is full.');
                }

                report($e);

                return false;
            }

            if ($file['sha256'] !== null && $result->file->sha256 !== null && $file['sha256'] !== $result->file->sha256) {
                // The backup holds what was on the disk: it was damaged then.
                Log::warning('A recovered file differs from what the database knew of it.', ['file' => $file['id'], 'recovered' => $result->file->id]);
            }

            return true;
        });
    }

    /**
     * Where things go: a function from a folder of the backup's list (and a
     * file in it) to the new folder's id and the name to use. The folders,
     * and the one that holds them all, are made when something needs them.
     *
     * @param  callable(array<string, mixed>): bool  $report
     * @return callable(string, ?array<string, mixed>): array{0: ?string, 1: string}
     */
    private function folders(int $userId, RecoveryCatalog $catalog, string $folderName, callable $report): callable
    {
        $old = $catalog->pickedFolders();
        $tops = [];
        $taken = [];

        // Two picked things may have the same name in different folders.
        foreach ($catalog->pickedTops() as $top) {
            $name = UniqueName::for($top['name'], static fn (string $candidate): bool => isset($taken[$candidate]));
            $taken[$name] = true;
            $tops[$top['id']] = $name;
        }

        $root = null;
        $made = [];

        $rootId = function () use ($userId, $folderName, $report, &$root): string {
            if ($root === null) {
                $name = UniqueName::inFolder($userId, null, $folderName);
                $root = (string) $this->tree->ensurePath($userId, null, $name);
                $report(['folder_id' => $root, 'folder_name' => $name]);
            }

            return $root;
        };

        $folder = function (string $id) use ($userId, $old, $tops, $rootId, &$made, &$folder): string {
            if (! isset($old[$id])) {
                return $rootId();
            }

            if (! isset($made[$id])) {
                $parent = isset($tops[$id]) ? $rootId() : $folder($old[$id]['parent']);

                try {
                    $made[$id] = (string) $this->tree->ensurePath($userId, $parent, $tops[$id] ?? $old[$id]['name']);
                } catch (InvalidPath|PathBlocked $e) {
                    // A name today's rules refuse: its files go one level up.
                    report($e);
                    $made[$id] = $parent;
                }
            }

            return $made[$id];
        };

        return static function (string $folderId, ?array $file) use ($folder, $rootId, $tops): array {
            if ($file !== null && isset($tops[$file['id']])) {
                return [$rootId(), $tops[$file['id']]];
            }

            return [$folder($folderId), $file['name'] ?? ''];
        };
    }

    /** @return array{id: string, time: string, blobs: string, stage: string} */
    private function snapshot(BackupDestination $destination, string $snapshotId): array
    {
        $snapshot = SnapshotList::find($destination->id, $snapshotId);

        if ($snapshot === null) {
            $this->list($destination);
            $snapshot = SnapshotList::find($destination->id, $snapshotId);
        }

        return $snapshot ?? throw new ResticException(ResticException::SNAPSHOT_GONE, 'That backup is not there any more.');
    }

    private function connect(BackupDestination $destination): Repository
    {
        if ($destination->repository_id === null) {
            throw new ResticException(ResticException::REPO_MISSING, 'There is no backup at this destination yet.');
        }

        $this->destinations->connect($destination, $this->password());

        return $this->destinations->repository($destination);
    }

    private function password(): string
    {
        return RecoveryKey::ensure()['key'];
    }

    /** On the file system of the blobs: a restored file becomes a blob without being copied. */
    private static function scratch(): string
    {
        return app(BlobStore::class)->tmpRoot().'/recover';
    }

    private static function catalogFile(int $userId, int $destinationId, string $snapshotId): string
    {
        return Workspace::root().'/recover/'.$userId.'-'.$destinationId.'-'.substr($snapshotId, 0, 32).'.sqlite';
    }

    /**
     * Remove opened lists nobody uses any more, and what an interrupted
     * recovery left in the scratch folder. Call it holding the lock.
     */
    public static function prune(): void
    {
        Files::deleteDirectory(self::scratch());
        $dir = Workspace::root().'/recover';

        foreach (@scandir($dir) ?: [] as $entry) {
            $path = $dir.'/'.$entry;

            if ($entry === '.' || $entry === '..' || (int) @filemtime($path) >= time() - self::KEEP) {
                continue;
            }

            is_dir($path) && ! is_link($path) ? Files::deleteDirectory($path) : @unlink($path);
        }
    }
}
