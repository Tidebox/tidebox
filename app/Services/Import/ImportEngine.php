<?php

namespace App\Services\Import;

use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Models\File;
use App\Models\Import;
use App\Models\ImportArchive;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Services\BlobStore;
use App\Services\FileTree;
use App\Services\FileWriter;
use App\Services\MediaMetadata;
use App\Services\WriteOptions;
use App\Services\WriteResult;
use App\Support\BulkUpdate;
use App\Support\QuotaGuard;
use App\Support\StoredBlob;
use App\Support\StoreMutationLock;
use App\Support\UniqueName;
use App\Support\WriteActor;
use Carbon\CarbonInterface;
use Closure;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Does the work of an import, a step at a time.
 *
 * A step first reads the archives (nothing is written to the account), and
 * once somebody said yes stores what they hold. It works for about as long
 * as it is told, leaves everything in the database and can go on in another
 * process, after a restart or an update. Nothing is unpacked to disk but the
 * files on their way into the store.
 *
 * One worker at a time: a step begins by exchanging the import's ticket for
 * a new one, and every transaction it commits also updates the import's row
 * where the ticket is still its own. Whoever stops, removes or takes over
 * the import changes the ticket (or the status), and from then on the step
 * can commit nothing (Superseded).
 *
 * A file is stored in this order: unpacked to the scratch directory, size
 * and checksum compared with the archive, moved into the store, and then,
 * in one transaction for a batch of files, its row is written and its entry
 * marked. A crash at any point leaves the entry waiting and at most a stray
 * scratch file or blob (tidebox:prune-uploads, tidebox:fsck --orphans),
 * never a file twice.
 *
 * Nothing that exists is changed. The same content under the same name
 * counts as there already; other content under a taken name is stored as
 * "name (2).ext".
 *
 * Exports of Google Photos have a small file with information next to each
 * photo, those of iCloud Photos lists of them. They are read during the
 * check, once all the archives were (PhotoLibrary, ICloudLibrary), and given
 * to the photos with their rows (PhotoInformation).
 */
final class ImportEngine
{
    /** A batch is committed at this many files or bytes, or after this many seconds. */
    private const BATCH_FILES = 100;

    private const BATCH_BYTES = 256 * 1024 * 1024;

    private const BATCH_SECONDS = 5;

    /** Entries read from an index between two commits. */
    private const PAGE = 500;

    private const HEARTBEAT = 10;

    /** Folders remembered by their path, which may be long. */
    private const FOLDERS_KEPT = 5000;

    /** Bytes written between two looks at the free disk space. */
    private const DISK_RECHECK = 256 * 1024 * 1024;

    /** Slowest disk the time allowed for moving a file into the store assumes, bytes per second. */
    private const SLOW_DISK = 5 * 1024 * 1024;

    /**
     * Times a worker may die on the same entry before it is left out; more
     * for a large one, which takes long enough to be in the way of a few
     * restarts of the server.
     */
    private const CRASHES = 3;

    private const CRASHES_LARGE = 10;

    private const LARGE = 1024 ** 3;

    /** Bytes of an archive needed to try whether it can be read. */
    private const SAMPLE = 8 * 1024 * 1024;

    /** Entries left out that way, since the start or "Continue", before the import stops: then it is not the entries. */
    private const CRASHED_ENTRIES = 10;

    private Import $import;

    private string $ticket = '';

    private float $until = 0.0;

    private ?int $mediaLimit = null;

    private int $mediaStored = 0;

    /** @var (Closure(): bool)|null */
    private ?Closure $interrupted = null;

    private bool $progressed = false;

    /** The last worker died: commit every file by itself, to find out on which. */
    private bool $careful = false;

    private float $lastBeat = 0.0;

    private float $lastFlush = 0.0;

    private ?ImportArchive $archive = null;

    private ?ZipReader $reader = null;

    /** @var array<string, string|true> FileTree::ensurePath() cache */
    private array $folders = [];

    private ?string $targetId = null;

    /** @var list<array{entry: ImportEntry, tmp: string, sha256: string, mime: string, parent: ?string, media: bool, taken: ?CarbonInterface}> */
    private array $batch = [];

    private int $batchBytes = 0;

    /** @var array<string, true> names and contents in the batch */
    private array $batchKeys = [];

    /** @var list<array{id: int, state: string, error: ?string, file: ?string, size: int, folder: bool, info: ?int, inherited: bool, in: ?int, taken: ?CarbonInterface}> */
    private array $settled = [];

    /** @var array<string, int> import_folders.id by path */
    private array $libraryFolders = [];

    private PhotoLibrary|ICloudLibrary|null $library = null;

    private ?int $informationRead = null;

    private ?int $informationTotal = null;

    /** @var array<int, true> entries whose folder went away once already */
    private array $retried = [];

    /** @var array<string, bool> file extension => photo or video */
    private array $mediaTypes = [];

    public function __construct(
        private readonly FileTree $tree,
        private readonly FileWriter $writer,
        private readonly BlobStore $blobs,
        private readonly MediaMetadata $metadata,
        private readonly PhotoLibrary $google,
        private readonly ICloudLibrary $icloud,
        private readonly PhotoInformation $information,
    ) {}

    /**
     * Work on the import for about $seconds, or until $mediaLimit photos
     * and videos were stored. Returns the import with the ticket for the
     * next step, or null when this one was not allowed to work (the ticket
     * was used already, the import was stopped or is gone). Whether there is
     * a next step is what isActive() says.
     *
     * $interrupted says whether to end early: at once, even in the middle
     * of a large file, which is then unpacked again.
     *
     * @param  (Closure(): bool)|null  $interrupted
     *
     * @throws AnotherAtWork when the account has another import that is worked on now: try again later
     * @throws Throwable anything unexpected; the import keeps what was committed
     */
    public function step(string $importId, string $ticket, float $seconds, ?int $mediaLimit = null, ?Closure $interrupted = null): ?Import
    {
        $import = $this->claim($importId, $ticket);

        if ($import === null) {
            return null;
        }

        $this->reset($import, microtime(true) + $seconds, $mediaLimit);
        $this->interrupted = $interrupted;

        try {
            WriteActor::run($import->user_id, function (): void {
                $this->blobs->assertAvailable();
                $this->import->status === Import::CHECKING ? $this->check() : $this->store();
            });
        } catch (Superseded) {
            return null;
        } catch (StopImport $e) {
            if (! $this->flushBeforeStopping() || ! $this->finish(['status' => Import::STOPPED, 'error_code' => $e->reason, 'error' => $e->detail])) {
                return null;
            }
        } catch (StoreUnavailable|StorageWriteFailed|ScratchFull $e) {
            // The disk, not the archive: nothing to blame an entry for.
            Log::error('tidebox: an import stopped, the storage cannot be written to.', ['import' => $importId, 'error' => $e->getMessage()]);
            $code = $e instanceof ScratchFull ? StopImport::DISK_FULL : StopImport::STORAGE;

            if (! $this->finish(['status' => Import::STOPPED, 'error_code' => $code, 'error' => $e->getMessage()])) {
                return null;
            }
        } finally {
            $this->discardBatch();
            $this->reader = null;
            $this->archive = null;
        }

        return Import::query()->find($importId);
    }

    /** The ticket the last step worked with. */
    public function ticket(): string
    {
        return $this->ticket;
    }

    /**
     * Take the right to work on the import: the ticket is used up, whoever
     * else holds it. Only one import of an account is worked on at a time,
     * be it of the queue or of a command: two would not see what the other
     * is about to store, and store the same photo twice.
     *
     * @throws AnotherAtWork
     */
    private function claim(string $importId, string $ticket): ?Import
    {
        $this->ticket = $ticket;
        $next = Str::random(40);

        $ours = fn () => Import::query()->whereKey($importId)->where('ticket', $ticket)->whereIn('status', Import::ACTIVE);
        $userId = $ours()->value('user_id');

        $claimed = $userId !== null && DB::transaction(function () use ($importId, $userId, $ours, $next): bool {
            self::lockAccount($userId);

            if (Import::query()->atWork()->where('user_id', $userId)->whereKeyNot($importId)->exists()) {
                throw new AnotherAtWork;
            }

            return $ours()->update(['ticket' => $next, 'step_started_at' => now(), 'heartbeat_at' => now(), 'queued_at' => null]) === 1;
        });

        if (! $claimed) {
            return null;
        }

        $this->ticket = $next;

        return Import::query()->find($importId);
    }

    /**
     * Order what is decided about the imports of an account, inside the
     * caller's transaction and as the first thing in it: SQLite only waits
     * for another process with a transaction that begins by writing.
     */
    public static function lockAccount(int $userId): void
    {
        $account = DB::table('users')->where('id', $userId);

        DB::getDriverName() === 'pgsql'
            // Not against those who only add something to the account.
            ? $account->lock('for no key update')->value('id')
            : $account->update(['id' => $userId]);
    }

    private function reset(Import $import, float $until, ?int $mediaLimit): void
    {
        $this->import = $import;
        $this->until = $until;
        $this->mediaLimit = $mediaLimit;
        $this->mediaStored = 0;
        $this->progressed = false;
        $this->careful = $import->crashes > 0;
        $this->lastBeat = $this->lastFlush = microtime(true);
        $this->archive = $this->reader = $this->targetId = null;
        $this->folders = $this->batch = $this->batchKeys = $this->settled = $this->retried = $this->libraryFolders = [];
        $this->batchBytes = 0;
        $this->informationRead = $this->informationTotal = $this->library = null;
        $this->information->begin($import);
    }

    // ── Reading the archives ────────────────────────────────────────────────

    private function check(): void
    {
        if ($this->import->crashes >= self::CRASHES) {
            throw new StopImport(StopImport::UNEXPECTED, 'Reading the archives failed several times.');
        }

        $archives = $this->import->archives()->where('status', ImportArchive::WAITING)->get();

        foreach ($archives as $archive) {
            try {
                if (! $this->index($archive)) {
                    return;
                }
            } catch (ArchiveException $e) {
                $this->stopWhenGone($e, $archive);
                $this->refuseArchive($archive, $e);
            }

            if ($this->timeIsUp()) {
                return;
            }
        }

        if ($this->import->source !== Import::ZIP && ! ($this->readInformation() && $this->arrangePhotos())) {
            return;
        }

        $this->concludeCheck();
    }

    /** Read (on) the index of an archive; false when the time was up before its end. */
    private function index(ImportArchive $archive): bool
    {
        $reader = $this->openArchive($archive);
        $above = count(explode('/', trim($this->import->target, '/')));
        $most = (int) config('tidebox.import.max_entries');
        $rows = [];
        $sums = ['files' => 0, 'bytes' => 0, 'failed' => 0, 'ignored' => 0, 'packed' => 0, 'left_out' => 0];
        $position = $archive->entries;
        $offset = $archive->read_offset ?? $reader->start();

        foreach ($reader->entries($offset) as $next => $entry) {
            $offset = $next;
            $position++;

            if ($position > $most) {
                throw new ArchiveException(ArchiveException::TOO_MANY, "More than {$most} entries.");
            }

            $row = $this->row($archive, $entry, $position, $above);
            $sums['packed'] += $entry->packedSize;

            if ($archive->packed_bytes + $sums['packed'] > $archive->size) {
                // Entries that share their bytes: made to unpack to far
                // more than anybody would send.
                throw new ArchiveException(ArchiveException::DAMAGED, 'The entries overlap.');
            }

            if ($row === null) {
                $sums['ignored']++;
                $sums['left_out'] += $entry->special ? 1 : 0;
            } else {
                $rows[] = $row;

                if ($row['kind'] === ImportEntry::FILE) {
                    $sums['files']++;
                    $row['state'] === ImportEntry::FAILED ? $sums['failed']++ : $sums['bytes'] += $row['size'];
                }
            }

            if ($position % self::PAGE === 0) {
                $this->savePage($archive, $rows, $sums, $offset, $position, false);
                $rows = [];
                $sums = array_fill_keys(array_keys($sums), 0);

                if ($this->timeIsUp()) {
                    return false;
                }
            }
        }

        if (! $reader->isComplete($position)) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The index holds less than it says.');
        }

        $this->savePage($archive, $rows, $sums, $offset, $position, true);

        return true;
    }

    /**
     * The row of an entry, or null for what is left out.
     *
     * @return array<string, mixed>|null
     */
    private function row(ImportArchive $archive, ZipEntry $entry, int $position, int $above): ?array
    {
        $error = null;

        try {
            $path = ArchiveLayout::place($this->import->source, $entry->name, $above);
        } catch (ArchiveException $e) {
            $error = $e->reason;
            $path = Str::limit(mb_scrub(str_replace("\0", '', $entry->name), 'UTF-8'), 1000);
        }

        if ($path === '') {
            if ($entry->size === 0) {
                return null;
            }

            // Content without a name of its own.
            $error = ArchiveException::UNSAFE;
            $path = Str::limit(mb_scrub($entry->name, 'UTF-8'), 1000);
        }

        if ($path === null || ($entry->special && $error === null)) {
            return null;
        }

        // A folder with content is something else than it says.
        $folder = $entry->folder && $entry->size === 0;

        if (! $folder && $error === null) {
            $error = match (true) {
                $entry->broken || $entry->folder => ArchiveException::DAMAGED,
                $entry->encrypted => ArchiveException::ENCRYPTED,
                ! $entry->readable() => ArchiveException::METHOD,
                default => null,
            };
        }

        $name = $error === ArchiveException::UNSAFE ? '' : self::lastPart($path);
        $library = $error !== ArchiveException::UNSAFE && ArchiveLayout::isLibrary($this->import->source, $path, $archive->name);
        $icloud = $this->import->source === Import::ICLOUD;
        // Lists of iCloud also name photos that are damaged.
        $photos = $library && ! $folder && ($error === null || $icloud) && $this->import->source !== Import::ZIP;
        $information = $photos && $error === null && ($icloud ? ICloudPhotos::mayBeList($name, $entry->size) : GooglePhotos::mayBeInformation($name, $entry->size));

        return [
            'import_id' => $this->import->id,
            'archive_id' => $archive->id,
            'position' => $position,
            'kind' => $folder ? ImportEntry::FOLDER : ($information ? ImportEntry::INFO : ImportEntry::FILE),
            // The path for now; savePage() makes it the id.
            'folder_id' => $photos ? self::parentOf($path) : null,
            'path' => $icloud ? ICloudPhotos::merged($path) : $path,
            'name' => mb_substr($name, 0, 255),
            'info_key' => $photos && $icloud && ! $information ? ICloudPhotos::key($name) : null,
            'media' => ! $folder && $library && $this->looksLikeMedia($name),
            'header_offset' => $entry->headerOffset,
            'method' => $entry->method,
            'packed_size' => $entry->packedSize,
            'size' => $entry->size,
            'crc32' => $entry->crc32,
            'modified_at' => $entry->modifiedAt === null ? null : Carbon::createFromTimestamp($entry->modifiedAt, config('app.timezone')),
            'state' => $error !== null ? ImportEntry::FAILED : ($information ? ImportEntry::UNREAD : ImportEntry::WAITING),
            'error_code' => $error,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{files: int, bytes: int, failed: int, ignored: int, packed: int, left_out: int}  $sums
     */
    private function savePage(ImportArchive $archive, array $rows, array $sums, int $offset, int $position, bool $last): void
    {
        DB::transaction(function () use ($archive, $rows, $sums, $offset, $position, $last): void {
            $this->write([
                'files_total' => DB::raw('files_total + '.$sums['files']),
                'bytes_total' => DB::raw('bytes_total + '.$sums['bytes']),
                'files_failed' => DB::raw('files_failed + '.$sums['failed']),
                'files_ignored' => DB::raw('files_ignored + '.$sums['ignored']),
                'current' => $archive->name,
                'crashes' => 0,
            ]);

            $folders = $this->libraryFolders(array_unique(array_filter(array_column($rows, 'folder_id'), is_string(...))));

            foreach ($rows as &$row) {
                $row['folder_id'] = $row['folder_id'] === null ? null : $folders[$row['folder_id']];
            }

            unset($row);

            // SQLite takes a limited number of values in one statement.
            foreach (array_chunk($rows, 100) as $chunk) {
                ImportEntry::query()->insert($chunk);
            }

            $archive->update([
                'read_offset' => $offset,
                'entries' => $position,
                'bytes' => $archive->bytes + $sums['bytes'],
                'packed_bytes' => $archive->packed_bytes + $sums['packed'],
                'left_out' => $archive->left_out + $sums['left_out'],
                'status' => $last ? ImportArchive::READ : ImportArchive::WAITING,
            ]);
        });

        $this->progressed = true;
    }

    /**
     * An archive that cannot be read to the end of its index gives nothing:
     * better to download it again than to miss what was in the rest.
     */
    private function refuseArchive(ImportArchive $archive, ArchiveException $e): void
    {
        Log::warning('tidebox: an archive cannot be imported.', ['import' => $this->import->id, 'archive' => $archive->name, 'reason' => $e->reason, 'error' => $e->getMessage()]);

        $this->beat(600);

        DB::transaction(function () use ($archive, $e): void {
            $this->write([]);
            ImportEntry::query()->where('archive_id', $archive->id)->delete();
            $archive->update(['status' => ImportArchive::FAILED, 'error_code' => $e->reason, 'entries' => 0, 'bytes' => 0]);
            $this->write($this->import->countFiles());
        });
    }

    /**
     * The ids of folders of a photo library by their paths, inside the
     * caller's transaction.
     *
     * @param  array<string>  $paths
     * @return array<string, int>
     */
    private function libraryFolders(array $paths): array
    {
        if (count($this->libraryFolders) > self::FOLDERS_KEPT) {
            $this->libraryFolders = [];
        }

        $new = [];

        foreach ($paths as $path) {
            if (! isset($this->libraryFolders[$path])) {
                $new[sha1($path)] = $path;
            }
        }

        foreach (array_chunk($new, 100, true) as $chunk) {
            ImportFolder::query()->insertOrIgnore(array_map(
                fn (string $hash, string $path): array => ['import_id' => $this->import->id, 'path' => $path, 'path_hash' => $hash],
                array_keys($chunk),
                $chunk,
            ));

            foreach (ImportFolder::query()->where('import_id', $this->import->id)->whereIn('path_hash', array_keys($chunk))->get(['id', 'path_hash']) as $folder) {
                $this->libraryFolders[$chunk[$folder->path_hash]] = $folder->id;
            }
        }

        return $this->libraryFolders;
    }

    /** Read the information files of a photo library; false when the time was up before the last. */
    private function readInformation(): bool
    {
        // A list of iCloud has the information about many photos.
        $lists = $this->import->source === Import::ICLOUD;

        while (true) {
            $entries = ImportEntry::query()
                ->where('import_id', $this->import->id)
                ->where('state', ImportEntry::UNREAD)
                ->orderBy('id')
                ->limit($lists ? 1 : self::PAGE)
                ->get();

            if ($entries->isEmpty()) {
                $this->archive = $this->reader = null;

                return true;
            }

            $read = [];

            try {
                foreach ($entries as $entry) {
                    $this->beat();

                    if ($entry->archive_id !== $this->archive?->id) {
                        $this->archive = $this->import->archives()->whereKey($entry->archive_id)->first() ?? throw new Superseded;
                        $this->reader = $this->openArchive($this->archive);
                    }

                    $read[] = [$entry, $lists ? $this->listIn($entry) : $this->informationIn($entry)];

                    if ($this->timeIsUp()) {
                        break;
                    }
                }
            } catch (ArchiveException $e) {
                // The archive went away or changed since its index was read.
                [$archive, $this->archive, $this->reader] = [$this->archive, null, null];
                $this->stopWhenGone($e, $archive);
                $this->refuseArchive($archive, $e);

                continue;
            }

            $this->progressed = true;

            if (! $lists) {
                $this->commitInformation($read);
            } elseif (! $this->commitList(...$read[0])) {
                return false;
            }

            if ($this->timeIsUp()) {
                return false;
            }
        }
    }

    /**
     * What an information file says; null when it is something else, false
     * when it is damaged.
     *
     * @return array<string, mixed>|false|null
     *
     * @throws StopImport
     */
    private function informationIn(ImportEntry $entry): array|false|null
    {
        $out = fopen('php://memory', 'w+b');

        try {
            $this->reader->extract($entry->header_offset, $entry->method, $entry->packed_size, $entry->size, $entry->crc32, $out);
            rewind($out);

            return GooglePhotos::read((string) stream_get_contents($out));
        } catch (ArchiveException $e) {
            // Its turn as a file will come, and say what is wrong with it.
            $this->stopWhenGone($e, $this->archive, $entry);

            return false;
        } finally {
            fclose($out);
        }
    }

    /**
     * The same for a list of photos of iCloud, unpacked and not read yet.
     *
     * @return array{0: resource, 1: array<string, mixed>}|false|null
     *
     * @throws StopImport
     */
    private function listIn(ImportEntry $entry): array|false|null
    {
        $otherwise = ICloudPhotos::isNamedDetails($entry->name) ? false : null;

        if (ICloudPhotos::isTooLong($entry->size)) {
            return $otherwise;
        }

        $out = fopen('php://temp', 'w+b');

        try {
            $this->reader->extract($entry->header_offset, $entry->method, $entry->packed_size, $entry->size, $entry->crc32, $out, fn () => $this->beat());
        } catch (ArchiveException $e) {
            $this->stopWhenGone($e, $this->archive, $entry);

            return false;
        }

        $list = ICloudPhotos::open($out, $entry->path);

        return $list === null ? $otherwise : [$out, $list];
    }

    /**
     * Write down what a list says; false when the time was up before its end.
     *
     * @param  array{0: resource, 1: array<string, mixed>}|false|null  $list
     */
    private function commitList(ImportEntry $entry, array|false|null $list): bool
    {
        $library = $this->photoLibrary();

        if (is_array($list)) {
            try {
                return $library->keep($entry, $list[0], $list[1], function (Closure $work, bool $end): void {
                    DB::transaction(function () use ($work, $end): void {
                        // It gets on: a worker that dies later does not do so here.
                        $end ? $this->countInformation(1) : $this->write(['crashes' => 0]);
                        $work();
                    });
                }, $this->timeIsUp(...));
            } catch (ArchiveException $e) {
                Log::warning('tidebox: a list in an export is not made use of.', ['import' => $this->import->id, 'path' => $entry->path, 'reason' => $e->reason]);
                $list = false;
            }
        }

        $begun = $entry->facts !== null;

        if ($begun) {
            // Taking back a long one is a single statement.
            $this->beat(300);
        }

        DB::transaction(function () use ($library, $entry, $list, $begun): void {
            $this->countInformation(1);

            if ($begun) {
                $library->forget($entry);
            }

            $entry->update(['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING, 'mark' => $list === false ? ImportEntry::BROKEN : null, 'facts' => null]);
        });

        return true;
    }

    /** Say how far the reading of the information files is, inside the caller's transaction. */
    private function countInformation(int $read): void
    {
        $information = fn () => ImportEntry::query()->where('import_id', $this->import->id)->where('kind', ImportEntry::INFO)->where('position', '<', ICloudLibrary::ROWS);
        $this->informationRead ??= $information()->where('state', '!=', ImportEntry::UNREAD)->count();
        $this->informationTotal ??= $information()->count();
        $this->informationRead += $read;
        $this->write(['crashes' => 0, 'found' => json_encode(['information_read' => $this->informationRead, 'information' => $this->informationTotal])]);
    }

    /** @param  list<array{0: ImportEntry, 1: array<string, mixed>|false|null}>  $read */
    private function commitInformation(array $read): void
    {
        DB::transaction(function () use ($read): void {
            $this->countInformation(count($read));
            $values = $files = [];

            foreach ($read as [$entry, $facts]) {
                if (! is_array($facts)) {
                    $files[$entry->id] = ['kind' => ImportEntry::FILE, 'state' => ImportEntry::WAITING, 'mark' => $facts === false ? ImportEntry::BROKEN : null];

                    continue;
                }

                $photo = $facts['type'] === GooglePhotos::PHOTO;
                $values[$entry->id] = [
                    'state' => ImportEntry::READ,
                    'facts' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'info_key' => $photo ? GooglePhotos::key($facts) : null,
                ];

                if (! $photo) {
                    ImportFolder::query()->whereKey($entry->folder_id)->update(['has_info' => true, 'title' => isset($facts['title']) ? mb_substr($facts['title'], 0, 255) : null]);
                }
            }

            BulkUpdate::rows('import_entries', $values);
            BulkUpdate::rows('import_entries', $files);
        });
    }

    /** Give the photos their information; false when the time was up before the end. */
    private function arrangePhotos(): bool
    {
        $library = $this->photoLibrary();

        if ($library->isTooLarge()) {
            $library->giveUp();
        }

        while ($library instanceof PhotoLibrary && ($folder = ImportFolder::query()->where('import_id', $this->import->id)->where('paired', false)->orderBy('id')->first()) !== null) {
            $library->pair($folder);

            if ($this->timeIsUp()) {
                return false;
            }
        }

        $this->beat(900);
        $found = $library->arrange();
        $this->write([...$this->import->countFiles(), 'found' => json_encode($found)]);

        return true;
    }

    /** What makes sense of the photos in this export, at work on it. */
    private function photoLibrary(): PhotoLibrary|ICloudLibrary
    {
        return $this->library ??= ($this->import->source === Import::ICLOUD ? $this->icloud : $this->google)->of($this->import, function (Closure $work): void {
            DB::transaction(function () use ($work): void {
                $this->write([]);
                $work();
            });
        }, fn () => $this->beat());
    }

    private function concludeCheck(): void
    {
        $readable = $this->import->archives()->where('status', ImportArchive::READ)->exists();

        if (! $readable) {
            $this->finish(['status' => Import::FAILED, 'error_code' => ImportRefused::NO_ARCHIVE, 'finished_at' => now()]);

            return;
        }

        $this->markLikely();
        $this->finish(['status' => Import::READY, 'checked_at' => now(), ...$this->import->countFiles()]);
    }

    /**
     * Mark what seems to be in the account already, for the numbers shown
     * before the import: a file at the same place with the same size and
     * date (an import that is run again), and, where known photos are left
     * out, a photo with the same name and size anywhere. Every entry is
     * looked at again when its turn comes.
     */
    private function markLikely(): void
    {
        $userId = $this->import->user_id;
        $this->beat(900);

        if ($this->import->skipsKnownMedia()) {
            DB::update(
                'update import_entries set likely = ? where import_id = ? and state = ? and media = ? and exists ('
                .'select 1 from files where files.user_id = ? and files.type = ? and files.is_trashed = ? '
                .'and files.size = import_entries.size and files.name = import_entries.name)',
                [true, $this->import->id, ImportEntry::WAITING, true, $userId, 'file', false],
            );
        }

        $above = ['' => null];
        $target = $this->existingFolder($above, trim($this->import->target, '/'));

        if ($target === false) {
            return;
        }

        $folders = ['' => $target];
        $listings = [];
        $held = 0;
        $found = [];

        $entries = ImportEntry::query()
            ->where('import_id', $this->import->id)
            ->where('state', ImportEntry::WAITING)
            ->where('kind', ImportEntry::FILE)
            ->where('likely', false)
            ->select(['id', 'path', 'name', 'size', 'modified_at'])
            ->lazyById(1000);

        foreach ($entries as $entry) {
            $this->beat();

            if (count($folders) > self::FOLDERS_KEPT) {
                $folders = ['' => $target];
            }

            $folder = $this->existingFolder($folders, self::parentOf($entry->path));

            if ($folder === false || $entry->modified_at === null) {
                continue;
            }

            $key = $folder ?? '';

            if (! isset($listings[$key])) {
                if ($held > 20000) {
                    [$listings, $held] = [[], 0];
                }

                $listings[$key] = File::query()->where('user_id', $userId)->where('parent_id', $folder)->where('type', 'file')->notTrashed()
                    ->get(['name', 'size', 'modified_at'])
                    ->mapWithKeys(fn (File $file): array => [$file->name => [$file->size, $file->modified_at?->getTimestamp()]])
                    ->all();
                $held += count($listings[$key]) + 1;
            }

            if (($listings[$key][$entry->name] ?? null) === [$entry->size, $entry->modified_at->getTimestamp()]) {
                $found[] = $entry->id;
            }

            if (count($found) >= self::PAGE) {
                ImportEntry::query()->whereIn('id', $found)->update(['likely' => true]);
                $found = [];
            }
        }

        ImportEntry::query()->whereIn('id', $found)->update(['likely' => true]);
    }

    /**
     * The id of a folder by its path below the one $folders begins with
     * (null: the top of the account), or false when it does not exist.
     *
     * @param  array<string, string|false|null>  $folders  what was looked up already, by path
     */
    private function existingFolder(array &$folders, string $path): string|false|null
    {
        if (! array_key_exists($path, $folders)) {
            $parent = $this->existingFolder($folders, self::parentOf($path));
            $folder = $parent === false ? null : $this->tree->liveChild($this->import->user_id, $parent, self::lastPart($path));
            $folders[$path] = $folder?->type === 'folder' ? (string) $folder->id : false;
        }

        return $folders[$path];
    }

    // ── Storing what they hold ──────────────────────────────────────────────

    private function store(): void
    {
        $this->openTarget();

        if ($this->import->crashes >= self::CRASHES) {
            $this->leaveOutTheCulprit();
        }

        while (true) {
            $entries = ImportEntry::query()
                ->where('import_id', $this->import->id)
                ->where('state', ImportEntry::WAITING)
                ->orderBy('id')
                ->limit(self::PAGE)
                ->get();

            if ($entries->isEmpty()) {
                $this->closeArchives();
                $found = json_encode($this->import->foundAtTheEnd());
                $this->beat(300);

                DB::transaction(function () use ($found): void {
                    $this->write([]);
                    ICloudLibrary::clear($this->import);
                    $this->finish(['status' => Import::DONE, 'finished_at' => now(), 'current' => null, 'error_code' => null, 'error' => null, 'found' => $found]);
                });

                return;
            }

            $this->information->load($entries);

            foreach ($entries as $entry) {
                if ($this->progressed && ($this->timeIsUp() || ($this->mediaLimit !== null && $this->mediaStored >= $this->mediaLimit))) {
                    $this->flush();

                    return;
                }

                if ($entry->archive_id !== $this->archive?->id) {
                    $this->flush();
                    $this->closeArchives();

                    if (! $this->nextArchive($entry->archive_id)) {
                        // Its entries were settled together: look again.
                        break;
                    }
                }

                $this->take($entry);
                $this->progressed = true;

                if ($this->batchIsFull()) {
                    $this->flush();
                }
            }

            // Before looking for waiting entries again.
            $this->flush();
        }
    }

    /** The folder everything goes into, made again when it went away. */
    private function openTarget(): void
    {
        $this->folders = [];

        try {
            $this->targetId = $this->tree->ensurePath($this->import->user_id, null, trim($this->import->target, '/'), $this->folders);
        } catch (PathBlocked|InvalidPath $e) {
            throw new StopImport(StopImport::TARGET, $e->getMessage());
        }
    }

    /** Open the archive of the next entry; when it cannot be, everything that waits in it fails. */
    private function nextArchive(int $archiveId): bool
    {
        $archive = $this->import->archives()->whereKey($archiveId)->first() ?? throw new Superseded;
        $this->archive = $this->reader = null;

        try {
            $this->reader = $this->openArchive($archive);
            $this->archive = $archive;

            return true;
        } catch (ArchiveException $e) {
            $this->stopWhenGone($e, $archive);
            Log::warning('tidebox: an archive of an import cannot be read any more.', ['import' => $this->import->id, 'archive' => $archive->name, 'reason' => $e->reason]);
            $this->beat(600);

            DB::transaction(function () use ($archive, $e): void {
                $this->write([]);
                $waiting = fn () => ImportEntry::query()->where('archive_id', $archive->id)->where('state', ImportEntry::WAITING);
                $files = $waiting()->where('kind', ImportEntry::FILE)->count();
                $bytes = (int) $waiting()->sum('size');
                $waiting()->update(['state' => ImportEntry::FAILED, 'error_code' => $e->reason]);
                $archive->update(['status' => ImportArchive::FAILED, 'error_code' => $e->reason]);
                $this->write([
                    'files_failed' => DB::raw('files_failed + '.$files),
                    'bytes_done' => DB::raw('bytes_done + '.$bytes),
                ]);
            });

            return false;
        }
    }

    /**
     * @throws ArchiveException
     */
    private function openArchive(ImportArchive $archive): ZipReader
    {
        return ZipReader::open($this->pathOf($archive), new DateTimeZone((string) config('tidebox.media_timezone')));
    }

    /**
     * Where the archive is, once it is known to be the one of the start.
     *
     * @throws ArchiveException
     * @throws StopImport when the disk it is on seems to be unplugged
     */
    private function pathOf(ImportArchive $archive): string
    {
        $path = $archive->path;

        if ($path === null) {
            $file = $archive->file_id === null ? null : File::query()->find($archive->file_id);

            if ($file === null || ! $this->blobs->isLocal()) {
                throw new ArchiveException(ArchiveException::MISSING, 'The archive is not in the account any more.');
            }

            // Another blob is other content under the same name.
            if ($file->disk_path !== $archive->disk_path) {
                throw new ArchiveException(ArchiveException::CHANGED, 'The archive was replaced.');
            }

            $path = $this->blobs->absolutePath((string) $file->disk_path);
        }

        clearstatcache(true, $path);
        $stat = @stat($path);

        if ($stat === false) {
            // Of a file on the server: the disk it is on may only be
            // unplugged. The store of the account's files was found to be
            // there at the beginning of the step.
            throw $archive->path === null
                ? new ArchiveException(ArchiveException::MISSING, 'The content of the archive is missing.')
                : self::unreadable($archive);
        }

        if ($stat['size'] !== $archive->size || ($archive->mtime !== null && $stat['mtime'] !== $archive->mtime)) {
            throw new ArchiveException(ArchiveException::CHANGED, 'The archive is not the one that was checked.');
        }

        return $path;
    }

    private static function unreadable(ImportArchive $archive): StopImport
    {
        return new StopImport(StopImport::STORAGE, "The archive {$archive->name} cannot be read.");
    }

    /**
     * When the archive could not be read at some point: a bad spot costs
     * what is there, but with the whole disk gone the import has to wait.
     *
     * @throws StopImport
     */
    private function stopWhenGone(ArchiveException $e, ImportArchive $archive, ?ImportEntry $entry = null): void
    {
        if ($e->reason !== ArchiveException::UNREADABLE) {
            return;
        }

        $after = $entry === null ? 0 : $entry->header_offset + $entry->packed_size;
        $ahead = $archive->size - $after > self::SAMPLE;

        if (! ZipReader::answers($this->pathOf($archive), $ahead ? $after : 0)) {
            throw self::unreadable($archive);
        }

        // Too near the end to try places that were not read before: the
        // answer may come from memory. The import stops the first time, and
        // gives the entry up when it is the same after "Continue".
        if ($entry !== null && ! $ahead && $entry->error_code !== ArchiveException::UNREADABLE) {
            DB::transaction(function () use ($entry): void {
                $this->write([]);
                $entry->update(['error_code' => ArchiveException::UNREADABLE]);
            });

            throw self::unreadable($archive);
        }
    }

    /** Work out what one entry becomes: a file in the batch, or settled at once. */
    private function take(ImportEntry $entry): void
    {
        $userId = $this->import->user_id;

        try {
            if ($entry->kind === ImportEntry::FOLDER) {
                $this->settle($entry, ImportEntry::STORED, $this->folder($entry->path));

                return;
            }

            $parent = $this->folder(self::parentOf($entry->path));
        } catch (PathBlocked) {
            $this->settle($entry, ImportEntry::FAILED, error: ArchiveException::BLOCKED);

            return;
        } catch (InvalidPath) {
            $this->settle($entry, ImportEntry::FAILED, error: ArchiveException::UNSAFE);

            return;
        }

        $this->flushIfInBatch(self::nameKey($parent, $entry->name));
        $there = $this->tree->liveChild($userId, $parent, $entry->name);

        // Stored from an archive before: no need to unpack it again. Not
        // good enough when the archive is deleted on the strength of it.
        if ($there !== null && ! $this->import->deletesArchives() && $this->cameFromAnArchive($there, $entry)) {
            $this->settle($entry, ImportEntry::KNOWN, (string) $there->id);

            return;
        }

        $tmp = $this->blobs->tmpFile('import');
        $kept = false;

        try {
            $sha256 = $this->unpack($entry, $tmp);
            $mime = $this->blobs->detectMime($tmp, $entry->name);
            $media = MediaMetadata::isMedia('file', $mime);
            $once = $media && $entry->media && $this->import->skipsKnownMedia();

            if ($once) {
                $this->flushIfInBatch($sha256);
            }

            $known = $there === null ? null : $this->sameContent($parent, $entry, $sha256);
            $known ??= $once ? $this->contentAnywhere($sha256, $entry->size) : null;

            if ($known !== null) {
                $this->settle($entry, ImportEntry::KNOWN, $known);

                return;
            }

            $this->batch[] = [
                'entry' => $entry, 'tmp' => $tmp, 'sha256' => $sha256, 'mime' => $mime, 'parent' => $parent, 'media' => $media,
                // Now, not under the locks of the batch: a video is given to ffprobe.
                'taken' => $media
                    ? MediaMetadata::preferred($this->metadata->takenAt($tmp, $mime), $this->information->takenAt($entry), ! $entry->inherited)
                        ?? $this->metadata->fallbackDate(new File(['modified_at' => $entry->modified_at]))
                    : null,
            ];
            $this->batchBytes += $entry->size;
            $this->batchKeys[self::nameKey($parent, $entry->name)] = true;
            $this->batchKeys[$sha256] = true;
            $kept = true;
        } catch (ArchiveException $e) {
            $this->stopWhenGone($e, $this->archive, $entry);
            $this->settle($entry, ImportEntry::FAILED, error: $e->reason);
        } finally {
            if (! $kept) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Whether an import stored this file, untouched since, from an entry
     * with the same size, date and checksum. Size and date alone are not
     * enough: an archive may hold two files with the same name, and dates
     * in a ZIP are two seconds apart at best.
     */
    private function cameFromAnArchive(File $file, ImportEntry $entry): bool
    {
        return $file->type === 'file'
            && $entry->modified_at !== null
            && $file->size === $entry->size
            && $file->modified_at?->getTimestamp() === $entry->modified_at->getTimestamp()
            && ImportEntry::query()
                ->where('file_id', $file->id)
                ->where('size', $entry->size)
                ->where('crc32', $entry->crc32)
                ->whereIn('state', [ImportEntry::STORED, ImportEntry::KNOWN])
                ->exists();
    }

    /**
     * Unpack an entry to a scratch file; returns its SHA-256.
     *
     * @throws ArchiveException
     * @throws StopImport when the disk has no room for it
     */
    private function unpack(ImportEntry $entry, string $tmp): string
    {
        $room = $this->blobs->writableBytes();

        if ($room !== null && $entry->size > $room) {
            throw new StopImport(StopImport::DISK_FULL);
        }

        $out = @fopen($tmp, 'wb');

        if ($out === false) {
            throw new StorageWriteFailed("Cannot write the scratch file {$tmp}.");
        }

        $measure = self::DISK_RECHECK;

        try {
            $sha256 = $this->reader->extract(
                $entry->header_offset,
                $entry->method,
                $entry->packed_size,
                $entry->size,
                $entry->crc32,
                $out,
                function (int $written) use ($entry, &$measure): void {
                    $this->beat(0, $written);

                    if ($this->isInterrupted()) {
                        throw new StopImport(StopImport::INTERRUPTED);
                    }

                    if ($written >= $measure) {
                        $measure = $written + self::DISK_RECHECK;
                        $room = $this->blobs->writableBytes();

                        if ($room !== null && $entry->size - $written > $room) {
                            throw new StopImport(StopImport::DISK_FULL);
                        }
                    }
                },
            );

            if (! fflush($out)) {
                throw new ScratchFull;
            }

            return $sha256;
        } finally {
            fclose($out);
        }
    }

    /**
     * A file with this content under the entry's name, or under the name it
     * got when the name was taken ("name (2).ext").
     */
    private function sameContent(?string $parent, ImportEntry $entry, string $sha256): ?string
    {
        $files = File::query()
            ->where('user_id', $this->import->user_id)
            ->where('sha256', $sha256)
            ->where('size', $entry->size)
            ->where('parent_id', $parent)
            ->where('type', 'file')
            ->notTrashed()
            ->get(['id', 'name']);

        foreach ($files as $file) {
            if ($file->name === $entry->name || UniqueName::isVariant($file->name, $entry->name)) {
                return (string) $file->id;
            }
        }

        return null;
    }

    private function contentAnywhere(string $sha256, int $size): ?string
    {
        $id = File::query()
            ->where('user_id', $this->import->user_id)
            ->where('sha256', $sha256)
            ->where('size', $size)
            ->where('type', 'file')
            ->notTrashed()
            ->orderBy('created_at')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /** The folder at a path below the target, made when it is missing. */
    private function folder(string $path): ?string
    {
        if (count($this->folders) > self::FOLDERS_KEPT) {
            $this->folders = [];
        }

        try {
            return $this->tree->ensurePath($this->import->user_id, $this->targetId, $path, $this->folders);
        } catch (InvalidParent) {
            // The target itself went to the trash meanwhile.
            $this->openTarget();

            return $this->tree->ensurePath($this->import->user_id, $this->targetId, $path, $this->folders);
        }
    }

    // ── Committing ──────────────────────────────────────────────────────────

    private function settle(ImportEntry $entry, string $state, ?string $file = null, ?string $error = null): void
    {
        $this->settled[] = [
            'id' => $entry->id, 'state' => $state, 'error' => $error, 'file' => $file,
            'size' => $entry->size, 'folder' => $entry->kind === ImportEntry::FOLDER,
            'info' => $entry->info_id, 'inherited' => $entry->inherited, 'in' => $entry->media ? $entry->folder_id : null,
            'taken' => $state === ImportEntry::KNOWN ? $this->information->dateForKnown($entry, (string) $file) : null,
        ];
    }

    private function batchIsFull(): bool
    {
        return $this->careful
            || count($this->batch) + count($this->settled) >= self::BATCH_FILES
            || $this->batchBytes >= self::BATCH_BYTES
            || microtime(true) - $this->lastFlush >= self::BATCH_SECONDS;
    }

    private function flushIfInBatch(string $key): void
    {
        if (isset($this->batchKeys[$key])) {
            $this->flush();
        }
    }

    /**
     * Write the batch: the files' rows and what became of every entry, in
     * one transaction that only commits while the ticket is ours.
     */
    private function flush(): void
    {
        $this->lastFlush = microtime(true);

        if ($this->batch === [] && $this->settled === []) {
            return;
        }

        // Moving a large file to another disk takes long: say so before.
        $this->beat((int) ($this->batchBytes / self::SLOW_DISK) + 60);

        [$stop, $stored] = StoreMutationLock::shared(function (): array {
            $blobs = [];

            try {
                foreach ($this->batch as $index => $item) {
                    $blobs[$index] = $this->blobs->adoptLocalFile($item['tmp'], $this->import->user_id, $item['sha256']);
                }

                [$settled, $unused, $stop, $stored] = File::flushUsageOnce(fn (): array => DB::transaction(
                    fn (): array => QuotaGuard::run($this->import->user_id, function () use ($blobs): array {
                        // First of all, so that whoever removes the import
                        // or the account takes the locks in the same order.
                        $this->write([]);
                        $result = $this->storeRows($blobs);
                        $this->commit([...$this->settled, ...$result[0]]);

                        return $result;
                    }),
                ));
            } catch (Throwable $e) {
                File::discardUnreferencedBlobs(array_map(static fn (StoredBlob $blob): string => $blob->path, $blobs));

                throw $e;
            }

            File::discardUnreferencedBlobs($unused);

            return [$stop, $stored];
        });

        $this->mediaStored += $stored;
        $this->batch = $this->batchKeys = $this->settled = [];
        $this->batchBytes = 0;
        $this->lastFlush = microtime(true);

        if ($stop !== null) {
            throw $stop;
        }
    }

    /**
     * The rows of the batch's files, each in a savepoint of its own. When
     * the space of the account ends, what fits is kept and the rest waits.
     *
     * @param  array<int, StoredBlob>  $blobs
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: ?StopImport, 3: int} settled, blobs not used, why to stop, photos and videos stored
     */
    private function storeRows(array $blobs): array
    {
        [$settled, $unused, $stop, $media] = [[], [], null, 0];

        foreach ($this->batch as $index => $item) {
            $entry = $item['entry'];
            $result = [
                'id' => $entry->id, 'state' => ImportEntry::FAILED, 'error' => null, 'file' => null, 'size' => $entry->size, 'folder' => false,
                'info' => $entry->info_id, 'inherited' => $entry->inherited, 'in' => $item['media'] ? $entry->folder_id : null, 'taken' => null,
            ];

            if ($stop !== null) {
                $unused[] = $blobs[$index]->path;

                continue;
            }

            try {
                $written = DB::transaction(fn (): WriteResult => $this->writer->store(
                    $this->import->user_id,
                    $item['parent'],
                    $entry->name,
                    $blobs[$index],
                    new WriteOptions(mime: $item['mime'], modifiedAt: $entry->modified_at, onConflict: WriteOptions::KEEP_BOTH, takenAt: $item['taken']),
                ));

                $settled[] = [...$result, 'state' => ImportEntry::STORED, 'file' => (string) $written->file->id];
                $media += $item['media'] ? 1 : 0;

                continue;
            } catch (QuotaExceeded $e) {
                $stop = new StopImport($e->shared ? StopImport::SERVER_FULL : StopImport::QUOTA);
            } catch (InvalidParent) {
                // The folder was moved to the trash meanwhile: once more
                // with a new one, then the entry is given up.
                $this->folders = [];
                $again = isset($this->retried[$entry->id]);
                $this->retried[$entry->id] = true;

                if ($again) {
                    $settled[] = [...$result, 'error' => ArchiveException::BLOCKED];
                }
            } catch (NameConflict) {
                $settled[] = [...$result, 'error' => ArchiveException::BLOCKED];
            } catch (InvalidFileName) {
                $settled[] = [...$result, 'error' => ArchiveException::UNSAFE];
            }

            $unused[] = $blobs[$index]->path;
        }

        return [$settled, $unused, $stop, $media];
    }

    /**
     * Mark entries and count them, inside the caller's transaction.
     *
     * @param  list<array<string, mixed>>  $settled
     */
    private function commit(array $settled): void
    {
        $sums = [ImportEntry::STORED => 0, ImportEntry::KNOWN => 0, ImportEntry::FAILED => 0];
        [$bytes, $bytesStored] = [0, 0];

        foreach ($settled as $item) {
            ImportEntry::query()->whereKey($item['id'])->update(['state' => $item['state'], 'error_code' => $item['error'], 'file_id' => $item['file']]);

            if (! $item['folder']) {
                $sums[$item['state']]++;
                $bytes += $item['size'];
                $bytesStored += $item['state'] === ImportEntry::STORED ? $item['size'] : 0;
            }
        }

        $photos = array_filter($settled, static fn (array $item): bool => $item['file'] !== null && $item['in'] !== null);

        if ($photos !== []) {
            $this->information->give(array_map(
                static fn (array $item): array => ['file' => $item['file'], 'entry' => $item['id'], 'info' => $item['info'], 'inherited' => $item['inherited'], 'folder' => $item['in'], 'taken' => $item['taken']],
                array_values($photos),
            ));
        }

        $last = $this->batch === [] ? null : $this->batch[array_key_last($this->batch)]['entry']->path;

        $this->write([
            'files_stored' => DB::raw('files_stored + '.$sums[ImportEntry::STORED]),
            'files_known' => DB::raw('files_known + '.$sums[ImportEntry::KNOWN]),
            'files_failed' => DB::raw('files_failed + '.$sums[ImportEntry::FAILED]),
            'bytes_done' => DB::raw('bytes_done + '.$bytes),
            'bytes_stored' => DB::raw('bytes_stored + '.$bytesStored),
            'bytes_current' => 0,
            'crashes' => 0,
            ...($last === null ? [] : ['current' => $last]),
        ]);
    }

    /** Keep what is ready when the import has to stop; false when it is not ours any more. */
    private function flushBeforeStopping(): bool
    {
        try {
            $this->flush();
        } catch (StopImport) {
            // The space ended too: what fitted is kept.
        } catch (Superseded) {
            return false;
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /** Scratch files of a batch that was not committed. */
    private function discardBatch(): void
    {
        foreach ($this->batch as $item) {
            @unlink($item['tmp']);
        }

        $this->batch = $this->batchKeys = $this->settled = [];
        $this->batchBytes = 0;
    }

    /**
     * Archives with nothing left waiting are done; when that was asked,
     * those of the account are deleted, but only when every file in them
     * was stored or found with the same content.
     */
    private function closeArchives(): void
    {
        $archives = $this->import->archives()
            ->where('status', ImportArchive::READ)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('import_entries')
                ->whereColumn('import_entries.archive_id', 'import_archives.id')
                ->where('import_entries.state', ImportEntry::WAITING))
            ->get();

        foreach ($archives as $archive) {
            if ($this->archive?->id === $archive->id) {
                $this->archive = $this->reader = null;
            }

            DB::transaction(function () use ($archive): void {
                $this->write([]);
                $archive->update(['status' => ImportArchive::DONE]);
            });
        }

        if ($this->import->deletesArchives()) {
            // Also those a worker that died was about to delete.
            $done = $this->import->archives()->where('status', ImportArchive::DONE)->whereNotNull('file_id')->whereNull('error_code')->get();
            // A photo of a later archive may still fail, and want its information again.
            $wanted = $done->isEmpty() ? [] : $this->import->archivesAbout(ImportEntry::WAITING);

            foreach ($done->whereNotIn('id', array_keys($wanted)) as $archive) {
                $this->deleteArchive($archive);
            }
        }
    }

    /**
     * Delete an archive of the account for good, unless anything it held
     * would go with it.
     */
    private function deleteArchive(ImportArchive $archive): void
    {
        $this->beat(600);

        try {
            $kept = DB::transaction(function () use ($archive): ?string {
                $this->write([]);
                $file = File::query()->whereKey($archive->file_id)->lockForUpdate()->first();
                $kept = $this->reasonToKeep($archive, $file);

                if ($kept === null) {
                    $file->forceDeleteTree();
                }

                $archive->update($kept === null ? ['status' => ImportArchive::DELETED, 'file_id' => null] : ['error_code' => $kept]);

                return $kept;
            });

            if ($kept !== null) {
                Log::warning('tidebox: an imported archive is not deleted.', ['import' => $this->import->id, 'archive' => $archive->name, 'reason' => $kept]);
            }
        } catch (Superseded $e) {
            throw $e;
        } catch (Throwable $e) {
            // The content is safe; the archive only takes space.
            report($e);
            rescue(fn () => ImportArchive::query()->whereKey($archive->id)->whereNotNull('file_id')->update(['error_code' => ImportArchive::KEPT_ERROR]));
        }
    }

    private function reasonToKeep(ImportArchive $archive, ?File $file): ?string
    {
        if ($file === null || (int) $file->user_id !== $this->import->user_id || $file->disk_path !== $archive->disk_path) {
            return ImportArchive::KEPT_CHANGED;
        }

        if ($file->versions()->exists()) {
            return ImportArchive::KEPT_VERSIONS;
        }

        // Headers and names take some room; far more than that is something
        // the index does not speak of.
        $unexplained = $archive->size - $archive->packed_bytes - 2048 * $archive->entries;

        if ($archive->entries === 0 || $archive->left_out > 0 || $unexplained > 1024 ** 2) {
            return ImportArchive::KEPT_LEFT_OUT;
        }

        $entries = fn () => ImportEntry::query()->where('archive_id', $archive->id);

        if ($entries()->where('state', ImportEntry::SKIPPED)->exists()) {
            return ImportArchive::KEPT_LEFT_OUT;
        }

        // Information about a photo that could not be stored: with the
        // photo's archive it is wanted again.
        if (isset($this->import->archivesAbout(ImportEntry::FAILED)[$archive->id])) {
            return ImportArchive::KEPT_FILES;
        }

        // And it says that a photo in an archive that stays was in the trash.
        if (isset($this->import->archivesAbout(ImportEntry::SKIPPED)[$archive->id])) {
            return ImportArchive::KEPT_LEFT_OUT;
        }

        if ($this->import->seemsIncomplete()) {
            return ImportArchive::KEPT_INCOMPLETE;
        }

        $lost = $entries()
            ->where('kind', ImportEntry::FILE)
            ->where(fn ($query) => $query
                ->whereNotIn('state', [ImportEntry::STORED, ImportEntry::KNOWN])
                ->orWhereNotExists(fn ($files) => $files->selectRaw('1')->from('files')
                    ->whereColumn('files.id', 'import_entries.file_id')
                    ->whereColumn('files.size', 'import_entries.size')
                    ->where('files.user_id', $this->import->user_id)
                    ->where('files.type', 'file')
                    ->where('files.is_trashed', false)))
            ->exists();

        return $lost ? ImportArchive::KEPT_FILES : null;
    }

    /**
     * Workers died here again and again: the first entry that waits is the
     * one they died on, since the last one committed every file by itself.
     */
    private function leaveOutTheCulprit(): void
    {
        if ($this->import->crashed_entries >= self::CRASHED_ENTRIES) {
            throw new StopImport(StopImport::UNEXPECTED, 'Too many files could not be stored for an unknown reason.');
        }

        $entry = ImportEntry::query()
            ->where('import_id', $this->import->id)
            ->where('state', ImportEntry::WAITING)
            ->orderBy('id')
            ->first();

        if ($entry !== null && ($entry->size < self::LARGE || $this->import->crashes >= self::CRASHES_LARGE)) {
            Log::error('tidebox: an entry is left out of an import, the worker died on it.', ['import' => $this->import->id, 'path' => $entry->path]);
            $this->settle($entry, ImportEntry::FAILED, error: ArchiveException::CRASHED);
            $this->flush();
            $this->write(['crashed_entries' => DB::raw('crashed_entries + 1')]);
        }
    }

    // ── The import's row ────────────────────────────────────────────────────

    /**
     * Change the import's row, as long as it is ours to change.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws Superseded
     */
    private function write(array $values, ?CarbonInterface $heartbeat = null): void
    {
        $changed = Import::query()
            ->whereKey($this->import->id)
            ->where('ticket', $this->ticket)
            ->where('status', $this->import->status)
            ->update([...$values, 'heartbeat_at' => $heartbeat ?? now()]);

        if ($changed !== 1) {
            throw new Superseded;
        }

        $this->lastBeat = microtime(true);
    }

    /**
     * Say that the step is alive, every few seconds; with $ahead at once,
     * and for that many seconds more, before something that cannot say so.
     */
    private function beat(int $ahead = 0, ?int $bytes = null): void
    {
        if ($ahead === 0 && microtime(true) - $this->lastBeat < self::HEARTBEAT) {
            return;
        }

        $this->write($bytes === null ? [] : ['bytes_current' => $bytes], now()->addSeconds($ahead));
    }

    /**
     * End the step with a new status; false when it is not ours any more.
     *
     * @param  array<string, mixed>  $values
     */
    private function finish(array $values): bool
    {
        try {
            $this->write([...$values, 'step_started_at' => null, 'bytes_current' => 0]);
        } catch (Superseded) {
            return false;
        }

        $this->import->status = $values['status'];

        return true;
    }

    private function timeIsUp(): bool
    {
        return microtime(true) >= $this->until || $this->isInterrupted();
    }

    private function isInterrupted(): bool
    {
        return $this->interrupted !== null && ($this->interrupted)();
    }

    private function looksLikeMedia(string $name): bool
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($extension === '' || strlen($extension) > 10) {
            return false;
        }

        return $this->mediaTypes[$extension] ??= MediaMetadata::isMedia('file', $this->blobs->detectMime('', 'x.'.$extension));
    }

    private static function nameKey(?string $parent, string $name): string
    {
        return ($parent ?? '').'/'.$name;
    }

    private static function parentOf(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    private static function lastPart(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }
}
