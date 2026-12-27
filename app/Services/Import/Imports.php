<?php

namespace App\Services\Import;

use App\Jobs\RunImport;
use App\Models\File;
use App\Models\Import;
use App\Models\ImportArchive;
use App\Models\ImportEntry;
use App\Models\ImportFolder;
use App\Services\BlobStore;
use App\Support\FileName;
use App\Support\QuotaGuard;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The life of an import of archives: made (and checked), started, stopped,
 * continued, removed. The work itself is ImportEngine's.
 *
 * An import of the "queue" runner is worked on by the queue worker, one
 * step after the other (RunImport); nudge() puts it back to work when a
 * worker died or a job was lost. One of the "console" runner is worked on
 * by the command that made it, which calls step() itself.
 */
final class Imports
{
    public const MAX_ARCHIVES = 500;

    /** Seconds without a sign of life after which a step is taken for dead. */
    private const STALE = 300;

    /** Seconds after which a step that was queued is queued once more. */
    private const LOST = 1800;

    /** Seconds before a step that failed is tried again. */
    private const RETRY = 30;

    /** Rows of iCloud lists that the stopped imports of an account may hold together. */
    private const LISTS_KEPT = 1_000_000;

    public function __construct(private readonly ImportEngine $engine, private readonly BlobStore $blobs) {}

    /**
     * Make an import and begin to read its archives: files of the account,
     * or paths on this server. Nothing is written to the account before
     * start().
     *
     * Options: skip_known_media (photos and videos the account already has
     * are not stored again; on for photo libraries), delete_archives,
     * archived_photos, albums and favourites (see Import::deletesArchives(),
     * takesArchived(), takesAlbums() and takesFavourites()).
     *
     * @param  list<File|string>  $archives
     * @param  array<string, bool>  $options
     *
     * @throws ImportRefused
     */
    public function create(int $userId, string $source, array $archives, array $options = [], ?string $target = null, string $runner = Import::QUEUE): Import
    {
        if (! in_array($source, Import::SOURCES, true)) {
            throw new InvalidArgumentException("Unknown source \"{$source}\".");
        }

        if ($archives === []) {
            throw new ImportRefused(ImportRefused::NO_ARCHIVE, 'No archive was given.');
        }

        if (count($archives) > self::MAX_ARCHIVES) {
            throw new ImportRefused(ImportRefused::TOO_MANY, 'Too many archives for one import.');
        }

        $rows = [];

        foreach ($archives as $archive) {
            $row = $this->archive($userId, $archive);
            $rows[$row['file_id'] ?? $row['path']] ??= $row;
        }

        $rows = array_values($rows);
        $target = '/'.trim($target ?? self::defaultTarget($userId, $source, array_column($rows, 'name')), '/');

        $import = DB::transaction(function () use ($userId, $source, $rows, $options, $target, $runner): Import {
            if ($runner === Import::QUEUE) {
                $this->assertNoOther($userId);

                // A check that nobody went on with makes room for this one.
                Import::query()
                    ->where('user_id', $userId)
                    ->where('runner', Import::QUEUE)
                    ->whereIn('status', [Import::READY, Import::STOPPED])
                    ->whereNull('started_at')
                    ->delete();
            }

            $this->dropLists($userId);

            $import = Import::query()->create([
                'user_id' => $userId,
                'source' => $source,
                'status' => Import::CHECKING,
                'runner' => $runner,
                'target' => $target,
                'options' => [
                    'skip_known_media' => (bool) ($options['skip_known_media'] ?? $source !== Import::ZIP),
                    'delete_archives' => (bool) ($options['delete_archives'] ?? false),
                    // What somebody hid in iCloud would be among all the other photos here.
                    'archived_photos' => (bool) ($options['archived_photos'] ?? $source !== Import::ICLOUD),
                    'albums' => (bool) ($options['albums'] ?? true),
                    'favourites' => (bool) ($options['favourites'] ?? true),
                ],
                'ticket' => Str::random(40),
            ]);

            foreach ($rows as $position => $row) {
                ImportArchive::query()->create([...$row, 'import_id' => $import->id, 'position' => $position + 1, 'status' => ImportArchive::WAITING]);
            }

            $this->enqueue($import);

            return $import;
        });

        return $import->refresh();
    }

    /**
     * Store what was found. The options given here replace the ones the
     * import was made with.
     *
     * @param  array<string, bool>  $options
     *
     * @throws ImportRefused when it is not ready any more, or does not fit
     */
    public function start(Import $import, array $options = []): Import
    {
        $import->options = [...$import->options, ...array_map(boolval(...), array_intersect_key($options, $import->options))];
        $this->assertRoom($import);

        return DB::transaction(function () use ($import): Import {
            $import = $this->change($import, [Import::READY], [
                'status' => Import::RUNNING,
                'options' => json_encode($import->options),
                'started_at' => now(),
            ]);

            if (! $import->takesArchived()) {
                $import->entries()->where('kind', ImportEntry::FILE)->where('state', ImportEntry::WAITING)->where('mark', ImportEntry::ARCHIVED)
                    ->update(['state' => ImportEntry::SKIPPED, 'error_code' => ImportEntry::ARCHIVED]);
                $import->update($import->countFiles());
            }

            return $import;
        });
    }

    /** Stop at once: what is stored stays, the rest waits. */
    public function stop(Import $import): Import
    {
        return $this->change($import, Import::ACTIVE, ['status' => Import::STOPPED, 'error_code' => null, 'error' => null, 'step_started_at' => null, 'bytes_current' => 0]);
    }

    /**
     * Go on after stop(), or after what stood in the way is solved.
     *
     * @throws ImportRefused
     */
    public function resume(Import $import): Import
    {
        if ($import->checked_at !== null) {
            $this->assertRoom($import);
        }

        return $this->change($import, [Import::STOPPED], [
            'status' => $import->checked_at === null ? Import::CHECKING : Import::RUNNING,
            'error_code' => null,
            'error' => null,
            'crashes' => 0,
            'crashed_entries' => 0,
        ]);
    }

    /**
     * Forget an import. What it stored stays in the account, and so do the archives.
     *
     * @throws ImportRefused
     */
    public function remove(Import $import): void
    {
        // A step at work notices at its next commit.
        $this->soon(fn () => $import->delete());
    }

    /**
     * Bytes the import still needs and bytes there are: in the space of the
     * account and on the disk of the server (null when nothing limits it).
     * With delete_archives an archive's own space comes back when it is
     * done, so what counts is the worst moment.
     *
     * @return array{needed: int, quota: ?int, disk: ?int, fits: bool}
     */
    public function room(Import $import): array
    {
        $once = $import->skipsKnownMedia();
        $waiting = fn () => ImportEntry::query()
            ->where('import_id', $import->id)
            ->where('state', ImportEntry::WAITING)
            ->where('likely', false)
            ->when(! $import->takesArchived(), fn ($query) => $query->where(fn ($mark) => $mark->whereNull('mark')->orWhere('mark', '!=', ImportEntry::ARCHIVED)));

        $bytes = $waiting()
            ->when($once, fn ($query) => $query->where('media', false))
            ->groupBy('archive_id')
            ->selectRaw('archive_id, sum(size) as bytes')
            ->toBase()
            ->pluck('bytes', 'archive_id');

        // A photo that is in its year and in three albums is stored once.
        $photos = ! $once ? collect() : DB::query()
            ->fromSub($waiting()->where('media', true)->groupBy('crc32', 'size')->selectRaw('min(archive_id) as archive_id, size'), 'photos')
            ->groupBy('archive_id')
            ->selectRaw('archive_id, sum(size) as bytes')
            ->pluck('bytes', 'archive_id');

        [$held, $needed] = [0, 0];
        $archives = $import->archives()->get();
        $freed = $this->freedAfter($import, $archives);

        foreach ($archives as $archive) {
            $held += (int) ($bytes[$archive->id] ?? 0) + (int) ($photos[$archive->id] ?? 0);
            $needed = max($needed, $held);
            $held -= $freed[$archive->position] ?? 0;
        }

        $quota = QuotaGuard::remaining($import->user_id);
        $disk = $this->blobs->writableBytes();

        return [
            'needed' => $needed,
            'quota' => $quota,
            'disk' => $disk,
            'fits' => ($quota === null || $needed <= $quota) && ($disk === null || $needed <= $disk),
        ];
    }

    /**
     * The space that archives give back when they are deleted during the
     * import, by the position of the archive after which they are. The
     * rules are those of ImportEngine::closeArchives().
     *
     * @param  Collection<int, ImportArchive>  $archives
     * @return array<int, int>
     */
    private function freedAfter(Import $import, Collection $archives): array
    {
        if (! $import->deletesArchives() || $import->seemsIncomplete()) {
            return [];
        }

        $wanted = $import->archivesAbout(ImportEntry::WAITING);
        $kept = $import->entries()
            ->where(fn ($query) => $query->where('state', ImportEntry::SKIPPED)
                ->when(! $import->takesArchived(), fn ($left) => $left->orWhere('mark', ImportEntry::ARCHIVED)))
            ->distinct()->pluck('archive_id')->flip()->all()
            + $import->archivesAbout(ImportEntry::SKIPPED)
            + ($import->takesArchived() ? [] : $import->archivesAbout(ImportEntry::WAITING, ImportEntry::ARCHIVED));
        $freed = [];

        foreach ($archives as $archive) {
            // One that is done may still wait for photos that need its information.
            $goes = $archive->status === ImportArchive::READ
                || ($archive->status === ImportArchive::DONE && $archive->error_code === null && isset($wanted[$archive->id]));

            if ($goes && $archive->file_id !== null && $archive->left_out === 0 && ! isset($kept[$archive->id])) {
                $after = max($archive->position, $wanted[$archive->id] ?? 0);
                $freed[$after] = ($freed[$after] ?? 0) + $archive->size;
            }
        }

        return $freed;
    }

    /**
     * @throws ImportRefused
     */
    private function assertRoom(Import $import): void
    {
        $room = $this->room($import);

        if (! $room['fits']) {
            throw $room['quota'] !== null && $room['needed'] > $room['quota']
                ? new ImportRefused(ImportRefused::QUOTA, 'The import does not fit in the space of the account.')
                : new ImportRefused(ImportRefused::DISK_FULL, 'The import does not fit on the disk of the server.');
        }
    }

    // ── Work ────────────────────────────────────────────────────────────────

    /** A step of the queue worker (RunImport), and the next one behind it. */
    public function work(string $importId, string $ticket): void
    {
        try {
            $import = $this->engine->step($importId, $ticket, (float) config('tidebox.import.step_seconds'), (int) config('tidebox.import.step_media'));
        } catch (AnotherAtWork) {
            // One that a command works on.
            $import = Import::query()->whereKey($importId)->where('ticket', $ticket)->first();

            if ($import !== null) {
                $this->enqueue($import, self::RETRY);
            }

            return;
        } catch (Throwable $e) {
            report($e);
            $this->crashed($importId, $this->engine->ticket());

            return;
        }

        if ($import !== null && $import->isActive()) {
            $this->enqueue($import);
        }
    }

    /**
     * A step of a command that works on the import itself. Null when the
     * import is not its own to work on any more.
     *
     * @param  (Closure(): bool)|null  $interrupted  see ImportEngine::step()
     *
     * @throws AnotherAtWork
     * @throws Throwable
     */
    public function step(Import $import, float $seconds, ?Closure $interrupted = null): ?Import
    {
        try {
            return $this->engine->step($import->id, $import->ticket, $seconds, interrupted: $interrupted);
        } catch (AnotherAtWork $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->crashed($import->id, $this->engine->ticket());

            throw $e;
        }
    }

    /**
     * Put back to work what lost its worker (killed, restarted with the
     * server) or its job. Run every minute. Returns how many.
     */
    public function nudge(): int
    {
        $count = 0;

        $dead = Import::query()
            ->where('runner', Import::QUEUE)
            ->whereIn('status', Import::ACTIVE)
            ->where(fn ($query) => $query
                ->where(fn ($step) => $step->whereNotNull('step_started_at')->where('heartbeat_at', '<', now()->subSeconds(self::STALE)))
                ->orWhere(fn ($wait) => $wait->whereNull('step_started_at')->where(fn ($queued) => $queued->whereNull('queued_at')->orWhere('queued_at', '<', now()->subSeconds(self::LOST)))))
            ->get();

        foreach ($dead as $import) {
            if ($import->step_started_at !== null) {
                Log::warning('tidebox: the worker of an import died; it goes on.', ['import' => $import->id]);
                $this->crashed($import->id, $import->ticket, 0);
            } else {
                // The same ticket: if the job is only waiting for its turn,
                // the first of the two does the step.
                $this->enqueue($import);
            }

            $count++;
        }

        return $count;
    }

    /** Lists of what archives held, and imports nobody came back to. Returns how many imports. */
    public function prune(): int
    {
        $before = now()->subDays((int) config('tidebox.import.keep_days'));

        $abandoned = Import::query()
            ->whereIn('status', [Import::READY, Import::STOPPED, ...Import::ACTIVE])
            ->where('updated_at', '<', $before)
            ->get();

        $abandoned->each(fn (Import $import) => DB::transaction(fn () => $this->abandon($import)));

        $over = Import::query()
            ->whereIn('status', [Import::DONE, Import::FAILED])
            ->where('finished_at', '<', $before)
            ->pluck('id');

        foreach ($over as $id) {
            // What failed stays: it is the list somebody may still need.
            ImportEntry::query()->where('import_id', $id)->where('state', '!=', ImportEntry::FAILED)->delete();
            ImportFolder::query()->where('import_id', $id)->delete();
        }

        return $abandoned->count() + $over->count();
    }

    /** Close an import nobody goes on with, inside the caller's transaction. */
    private function abandon(Import $import): void
    {
        // Never started: there is nothing to tell.
        if ($import->started_at === null) {
            $import->delete();

            return;
        }

        $import->update(['status' => Import::FAILED, 'error_code' => 'expired', 'finished_at' => now(), 'ticket' => Str::random(40), 'found' => $import->foundAtTheEnd()]);
        ICloudLibrary::clear($import);
    }

    /**
     * The lists of iCloud are small in an archive and large in the database.
     * When those of the imports an account has stopped add up, the oldest of
     * them are closed, inside the caller's transaction.
     */
    private function dropLists(int $userId): void
    {
        $rows = 0;

        $stopped = Import::query()
            ->where('user_id', $userId)
            ->where('source', Import::ICLOUD)
            ->whereIn('status', [Import::READY, Import::STOPPED])
            ->latest('updated_at')
            ->get();

        foreach ($stopped as $import) {
            $rows += ICloudLibrary::rowsOfLists()->where('import_id', $import->id)->count();

            if ($rows > self::LISTS_KEPT) {
                $this->abandon($import);
            }
        }
    }

    /**
     * One import of the queue at a time for each account: two could store
     * the same file twice. Call it inside a transaction.
     *
     * @throws ImportRefused
     */
    private function assertNoOther(int $userId, ?string $except = null): void
    {
        // The account's row orders two requests made at the same time.
        ImportEngine::lockAccount($userId);

        $other = Import::query()
            ->where('user_id', $userId)
            ->where('runner', Import::QUEUE)
            ->whereIn('status', Import::ACTIVE)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($other) {
            throw new ImportRefused(ImportRefused::BUSY, 'Another import is at work.');
        }
    }

    /** Queue the next step, together with saying so. */
    private function enqueue(Import $import, int $delay = 0): void
    {
        if ($import->runner !== Import::QUEUE) {
            return;
        }

        DB::transaction(function () use ($import, $delay): void {
            $ours = Import::query()
                ->whereKey($import->id)
                ->where('ticket', $import->ticket)
                ->whereIn('status', Import::ACTIVE)
                ->update(['queued_at' => now()->addSeconds($delay), 'step_started_at' => null]);

            if ($ours === 1) {
                RunImport::dispatch($import->id, $import->ticket)->delay($delay === 0 ? null : now()->addSeconds($delay));
            }
        });
    }

    /**
     * A step ended in a way nobody planned: count it, void its ticket and
     * go on with a new one. After a few times the engine leaves out the
     * file it happens on.
     */
    private function crashed(string $importId, string $ticket, int $delay = self::RETRY): void
    {
        $next = Str::random(40);

        $ours = Import::query()
            ->whereKey($importId)
            ->where('ticket', $ticket)
            ->whereIn('status', Import::ACTIVE)
            ->update(['ticket' => $next, 'crashes' => DB::raw('crashes + 1'), 'step_started_at' => null, 'bytes_current' => 0]);

        if ($ours === 1 && ($import = Import::query()->find($importId)) !== null) {
            $this->enqueue($import, $delay);
        }
    }

    /**
     * Change the status when it is one of $from, with a new ticket: whoever
     * works on the import can write nothing more.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $values
     *
     * @throws ImportRefused
     */
    private function change(Import $import, array $from, array $values): Import
    {
        $this->soon(function () use ($import, $from, $values): void {
            if ($import->runner === Import::QUEUE && in_array($values['status'], Import::ACTIVE, true)) {
                $this->assertNoOther($import->user_id, $import->id);
            }

            $changed = Import::query()
                ->whereKey($import->id)
                ->whereIn('status', $from)
                ->update([...$values, 'ticket' => Str::random(40)]);

            if ($changed !== 1) {
                throw new ImportRefused(ImportRefused::STATE, 'The import is not in a state that allows this.');
            }

            $import->refresh();

            if ($import->isActive()) {
                $this->enqueue($import);
            }
        });

        return $import->refresh();
    }

    /**
     * A transaction that does not wait long for a step that holds the
     * import's row: the one who asks is a request, and there are only so
     * many of those at a time on a server.
     *
     * @throws ImportRefused
     */
    private function soon(Closure $work): void
    {
        try {
            DB::transaction(function () use ($work): void {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("set local lock_timeout = '5s'");
                }

                $work();
            });
        } catch (QueryException $e) {
            // lock_not_available
            throw (string) $e->getCode() === '55P03' ? new ImportRefused(ImportRefused::LOCKED, 'The import is in the middle of something. Try again in a moment.') : $e;
        }
    }

    // ── Archives and folders ────────────────────────────────────────────────

    /**
     * The row of an archive, with what tells later whether it is still the
     * same file.
     *
     * @return array<string, mixed>
     *
     * @throws ImportRefused
     */
    private function archive(int $userId, File|string $archive): array
    {
        if ($archive instanceof File) {
            if ((int) $archive->user_id !== $userId || $archive->type !== 'file' || $archive->is_trashed) {
                throw new ImportRefused(ImportRefused::NO_ARCHIVE, 'The archive is not a file of the account.');
            }

            return [
                'file_id' => $archive->id,
                'disk_path' => $archive->disk_path,
                'name' => $archive->name,
                'size' => $archive->size,
            ];
        }

        $path = realpath($archive);
        $stat = $path === false ? false : @stat($path);

        if ($path === false || $stat === false || ! is_file($path)) {
            throw new ImportRefused(ImportRefused::NO_ARCHIVE, "{$archive} is not a file.");
        }

        return [
            'path' => $path,
            'name' => mb_substr(mb_scrub(basename(str_replace('\\', '/', $path)), 'UTF-8'), 0, 255),
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
        ];
    }

    /**
     * "Imported/Google", or for any other ZIP the name of the archive: the
     * same archives go into the same folder every time, so that a second
     * import finds what the first one stored.
     *
     * @param  list<string>  $names
     */
    private static function defaultTarget(int $userId, string $source, array $names): string
    {
        $folder = match ($source) {
            Import::GOOGLE => 'Google',
            Import::ICLOUD => 'iCloud',
            default => count($names) === 1 ? trim((string) preg_replace('/\.zip\z/iu', '', $names[0])) : 'ZIP',
        };

        $parent = self::topFolder($userId, 'import.folder')?->name ?? __('import.folder');

        return $parent.'/'.(FileName::isValid($folder) ? $folder : 'ZIP');
    }

    /** The folder archives are uploaded to, once there is one. */
    public static function archivesFolder(int $userId): ?File
    {
        return self::topFolder($userId, 'import.archives');
    }

    /** A folder at the top of the account, by the name it has in any language: the one of an earlier import. */
    private static function topFolder(int $userId, string $name): ?File
    {
        return File::query()
            ->where('user_id', $userId)
            ->whereNull('parent_id')
            ->where('type', 'folder')
            ->whereIn('name', array_unique([__($name), __($name, [], 'en'), __($name, [], 'it')]))
            ->notTrashed()
            ->orderBy('created_at')
            ->first();
    }
}
