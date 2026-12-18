<?php

namespace App\Services;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\SourceRefused;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Models\File;
use App\Support\FileName;
use App\Support\QuotaGuard;
use App\Support\StoredBlob;
use App\Support\StoreMutationLock;
use App\Support\UniqueName;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings a directory tree of this machine into a user's Tidebox tree
 * (the engine of tidebox:import).
 *
 * The walk:
 *  - uses an explicit stack, reads one directory at a time and sorts its
 *    entries, so memory depends on the widest directory, never on the
 *    size of the tree;
 *  - skips symbolic links, sockets, pipes and devices (logged), the
 *    default excludes (.DS_Store, Thumbs.db, desktop.ini, ._*) and the
 *    caller's patterns;
 *  - stores every name in NFC; invalid UTF-8, control characters and
 *    backslashes become "_" (logged). deploy/manifest-fs.sh applies the
 *    same rules, so the manifests of source and import can be diffed;
 *  - loads the live children of each target folder with one query and
 *    creates folders through FileTree::ensurePath() with one cache for the
 *    whole run.
 *
 * Every file row is written with Eloquent through FileWriter::store(), so
 * the model listeners run (capture date, usage); only thumbnail jobs are
 * held back (ThumbnailGenerator::withoutJobs()), the nightly backfill
 * makes them.
 *
 * Re-running is safe: a file whose name exists in the target folder with
 * the same size and modification time (with $checksum: the same SHA-256)
 * counts as already imported and is skipped. Other content under a taken
 * name follows the conflict policy: skip, replace (the earlier content
 * becomes a version) or rename ("name (2).ext").
 *
 * Move mode never removes a source before its row is committed:
 *  1. the source is read once for its SHA-256;
 *  2. it is hard-linked to its final blob path (same filesystem; a copy
 *     otherwise, or when the link is refused);
 *  3. the rows of up to BATCH files are written in one transaction;
 *  4. only then are those sources unlinked.
 * A crash between 3 and 4 is healed by the next run: a source found
 * already imported is unlinked when it is the very inode of the row's
 * blob, or when its SHA-256 equals the row's. A failed commit leaves
 * every source of the batch in place and deletes the new blob names.
 *
 * The source can change while the walk runs (someone else's files, a
 * mounted share). Every entry is pinned by the device and inode its
 * directory listing recorded, and before it is read, hard-linked,
 * removed or descended into it is checked again (recheck()):
 *  - lstat() must still show the same kind of entry with the same
 *    device and inode (a name that became a symbolic link, or now names
 *    another file, is refused);
 *  - realpath() must be exactly the path the walk built under the
 *    resolved source (a directory on the way swapped for a link is
 *    refused), and outside every protected root (the blob store, its
 *    scratch directory, the thumbnails, the application), wherever in
 *    them it points;
 *  - a file is opened once on the checked path and fstat() of the open
 *    handle must show the recorded device and inode before a byte is
 *    used; a hard link made into the store must be that inode too.
 * A refused entry is counted ("refused"), named in the summary and in
 * the log, and left untouched; the run goes on with the next one.
 */
class TreeImporter
{
    /** Files whose rows are committed together in move mode. */
    public const BATCH = 200;

    /** Names left out whatever the case they are written in. */
    public const DEFAULT_EXCLUDES = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];

    /** Names starting with this are left out (macOS resource forks). */
    public const DEFAULT_EXCLUDE_PREFIX = '._';

    private const TYPE_MASK = 0170000;

    private const TYPE_DIR = 0040000;

    private const TYPE_FILE = 0100000;

    private const TYPE_LINK = 0120000;

    /** Refused paths listed in the stats (all of them are in the log). */
    public const REFUSED_LISTED = 50;

    private ImportOptions $options;

    /** @var Closure(string, string, string, string): void level, event, path, message */
    private Closure $log;

    /** @var Closure(): bool */
    private Closure $stopRequested;

    /** @var (Closure(string, int, int): void)|null */
    private ?Closure $onFile = null;

    /** @var array<string, mixed> */
    private array $stats = [];

    /** @var array<string, string|true> FileTree::ensurePath() cache for the whole run */
    private array $folderCache = [];

    /** @var list<array{abs: string, rel: string, blob: StoredBlob, parent: ?string, name: string, st: array<string, int>, linked: bool}> */
    private array $pending = [];

    /** @var array<string, true> "dev:ino" of directories that are never walked (the store itself) */
    private array $forbidden = [];

    /** @var list<string> real paths of the directories nothing inside of is ever touched */
    private array $forbiddenRoots = [];

    /** The resolved source directory every entry must stay under. */
    private string $sourceReal = '';

    /** @var array<string, int>|null lstat() of the source when the run began */
    private ?array $rootStat = null;

    private bool $linkable = false;

    private ?string $fatal = null;

    public function __construct(
        private FileTree $tree,
        private FileWriter $writer,
        private BlobStore $blobs,
    ) {}

    /**
     * Import (or, with $options->dryRun, only plan) the tree.
     *
     * $log receives every event: level ("info", "warning", "error"), event
     * name, path relative to the source, message. $stopRequested is asked
     * before every file; when it says yes, the pending batch is finished
     * and the walk ends (stats "interrupted").
     *
     * Errors of single files are counted and logged and the walk goes on.
     * The run stops early (stats "fatal") when the store, the disk or the
     * quota cannot take more, or when a batch cannot be committed.
     * Other exceptions (the database is gone) propagate after the pending
     * batch was handled.
     *
     * $onFile sees every regular file the walk reaches (excludes, links
     * and special files left out): its path as it is stored (relative to
     * --into, sanitised), size and modification time, in the manifest
     * format. A move uses it to record the source before it disappears.
     *
     * @param  Closure(string, string, string, string): void|null  $log
     * @param  Closure(): bool|null  $stopRequested
     * @param  (Closure(string, int, int): void)|null  $onFile
     * @return array<string, mixed>
     *
     * @throws InvalidFileName when --into is not a valid path
     * @throws PathBlocked when a file is in the way of --into
     */
    public function run(ImportOptions $options, ?Closure $log = null, ?Closure $stopRequested = null, ?Closure $onFile = null): array
    {
        $this->options = $options;
        $this->onFile = $onFile;
        $this->log = $log ?? static function (string $level, string $event, string $path, string $message): void {};
        $this->stopRequested = $stopRequested ?? static fn (): bool => false;
        $this->stats = self::emptyStats();
        $this->folderCache = [];
        $this->pending = [];
        $this->fatal = null;
        [$this->forbidden, $this->forbiddenRoots] = $this->forbiddenDirectories();
        clearstatcache(true);
        $real = realpath($options->source);
        $this->sourceReal = $real === false ? rtrim($options->source, '/') : $real;
        $root = @lstat($options->source);
        $this->rootStat = $root === false ? null : $root;
        $this->linkable = $options->moves() && $this->canLink($options->source);
        $this->stats['linkable'] = $this->linkable;

        if ($options->dryRun) {
            $this->walk();
        } else {
            StoreMutationLock::shared(fn () => ThumbnailGenerator::withoutJobs(function (): void {
                try {
                    $this->walk();
                } finally {
                    $this->flush();
                }
            }));
        }

        $this->stats['fatal'] = $this->fatal;

        return $this->stats;
    }

    /** The counters of the run so far. */
    public function stats(): array
    {
        return $this->stats;
    }

    /**
     * Whether files of $source can become blobs by a hard link: the blob
     * disk is local and on the same device.
     */
    public function canLink(string $source): bool
    {
        if (! $this->blobs->isLocal()) {
            return false;
        }

        $a = @stat($source);
        $b = @stat($this->blobRoot());

        return $a !== false && $b !== false && $a['dev'] === $b['dev'];
    }

    // ── Names ───────────────────────────────────────────────────────────────

    /**
     * The name a source entry gets in Tidebox: NFC; every invalid UTF-8
     * byte, control character and backslash becomes "_"; a name of blanks
     * only becomes underscores. Mirrored by deploy/manifest-fs.sh: change
     * both together.
     */
    public static function sanitizeName(string $raw): string
    {
        $name = $raw;

        if (! mb_check_encoding($name, 'UTF-8')) {
            $previous = mb_substitute_character();
            mb_substitute_character(0x5F);

            try {
                $name = mb_scrub($name, 'UTF-8');
            } finally {
                mb_substitute_character($previous);
            }
        }

        $name = FileName::normalize($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F\\\\]/u', '_', $name);

        if (trim($name) === '') {
            $name = str_repeat('_', max(1, mb_strlen($name, 'UTF-8')));
        }

        return $name;
    }

    /**
     * Whether the entry is left out: the default excludes, or one of the
     * patterns (fnmatch; a pattern with "/" is matched against the path
     * relative to the source, the others against the name). Mirrored by
     * deploy/manifest-fs.sh.
     *
     * @param  list<string>  $patterns
     */
    public static function isExcluded(string $raw, string $rawRelative, array $patterns = []): bool
    {
        foreach (self::DEFAULT_EXCLUDES as $excluded) {
            if (strcasecmp($raw, $excluded) === 0) {
                return true;
            }
        }

        if (str_starts_with($raw, self::DEFAULT_EXCLUDE_PREFIX)) {
            return true;
        }

        foreach ($patterns as $pattern) {
            $matched = str_contains($pattern, '/')
                ? fnmatch(ltrim($pattern, '/'), $rawRelative)
                : fnmatch($pattern, $raw);

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Windows (and so a WebDAV or sync client there) cannot
     * represent the name: one of : ? * < > | ", a trailing dot or space,
     * or a reserved device name (CON, PRN, AUX, NUL, COM1-9, LPT1-9).
     */
    public static function windowsIncompatible(string $name): bool
    {
        if (preg_match('/[:?*<>|"]/', $name) === 1 || preg_match('/[. ]\z/', $name) === 1) {
            return true;
        }

        $stem = rtrim(strtoupper(explode('.', $name, 2)[0]), ' ');

        return preg_match('/\A(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/', $stem) === 1;
    }

    // ── Walk ────────────────────────────────────────────────────────────────

    private function walk(): void
    {
        [$exists, $intoId] = $this->resolveInto();

        $stack = [[
            'rel' => '',
            'clean' => '',
            'root' => true,
            'post' => false,
            'parent' => null,
            'name' => '',
            'known' => $exists ? ($intoId ?? '') : null,
        ]];

        while ($stack !== [] && ! $this->stopping()) {
            $frame = array_pop($stack);

            if ($frame['post']) {
                $this->pruneDirectory($frame['rel'], $frame['st']);

                continue;
            }

            $folder = $this->openFolder($frame);

            if ($folder === false) {
                continue;
            }

            [$folderExists, $folderId] = $folder;

            $children = $this->walkDirectory($frame, $folderExists, $folderId);

            if ($children === null) {
                continue;
            }

            if ($this->options->moves() && $this->options->pruneEmptyDirs && ! $this->options->dryRun && $frame['rel'] !== '') {
                $stack[] = ['rel' => $frame['rel'], 'post' => true, 'st' => $frame['st'] ?? null];
            }

            foreach (array_reverse($children) as $child) {
                $stack[] = $child + ['root' => false, 'post' => false];
            }
        }
    }

    /**
     * The Tidebox folder of a frame: [exists, id]. A real run creates
     * it when it is missing; a dry run only notes that it would be.
     * False when it cannot be had (logged).
     *
     * @param  array<string, mixed>  $frame
     * @return array{0: bool, 1: ?string}|false
     */
    private function openFolder(array $frame): array|false
    {
        $known = $frame['known'];

        if ($frame['root']) {
            return $known === null ? [false, null] : [true, $known === '' ? null : $known];
        }

        if ($known !== null) {
            return [true, $known];
        }

        $this->stats['folders_created']++;

        if ($this->options->dryRun) {
            $this->event('info', 'folder', $frame['rel'], 'would be created');

            return [false, null];
        }

        try {
            $id = $this->tree->ensurePath($this->options->userId, $frame['parent'], $frame['name'], $this->folderCache);
        } catch (PathBlocked) {
            $this->stats['folders_created']--;
            $this->stats['type_conflicts']++;
            $this->event('warning', 'type_conflict', $frame['rel'], 'a file in Tidebox has the name of this directory; the directory was not imported');

            return false;
        } catch (InvalidFileName|InvalidParent $e) {
            $this->stats['folders_created']--;
            $this->error($frame['rel'], 'cannot create the folder: '.$e->getMessage());

            return false;
        }

        $this->event('info', 'folder', $frame['rel'], 'created');

        return [true, $id];
    }

    /**
     * Import the files of one directory and return the frames of its
     * subdirectories (in name order), or null when it cannot be read.
     *
     * @param  array<string, mixed>  $frame
     * @return list<array<string, mixed>>|null
     */
    private function walkDirectory(array $frame, bool $folderExists, ?string $folderId): ?array
    {
        $rel = $frame['rel'];
        $abs = $this->absolute($rel);

        $this->stats['directories']++;

        // The directory recorded by its parent's listing (the source itself
        // for the root): refused when it became a link, was swapped, or is
        // protected.
        $recorded = $frame['root'] ? $this->rootStat : ($frame['st'] ?? null);

        if ($recorded === null) {
            $this->error($rel, 'the directory cannot be examined');

            return null;
        }

        try {
            $this->recheck($abs, $rel, $recorded, true);
        } catch (SourceRefused $e) {
            $this->refuse($rel, $e->getMessage().'; the directory was not imported');

            return null;
        }

        $names = $this->listDirectory($abs);

        if ($names === null) {
            $this->error($rel, 'the directory cannot be read');

            return null;
        }

        // Once more after the listing: the names must come from that very
        // directory, not from one swapped in while it was read.
        try {
            $this->recheck($abs, $rel, $recorded, true);
        } catch (SourceRefused $e) {
            $this->refuse($rel, $e->getMessage().'; the directory was not imported');

            return null;
        }

        $existing = $folderExists ? $this->liveChildren($folderId) : [];
        $childCount = count($existing);
        $seen = [];
        $subdirectories = [];

        foreach ($names as $raw) {
            if ($this->stopping()) {
                break;
            }

            $entryRel = $rel === '' ? $raw : $rel.'/'.$raw;

            if (self::isExcluded($raw, $entryRel, $this->options->excludes)) {
                $this->stats['excluded']++;
                $this->event('info', 'excluded', $entryRel, 'left out');

                continue;
            }

            $st = @lstat($abs.'/'.$raw);

            if ($st === false) {
                $this->error($entryRel, 'vanished while the directory was read');

                continue;
            }

            $type = $st['mode'] & self::TYPE_MASK;

            if ($type === self::TYPE_LINK) {
                $this->stats['symlinks']++;
                $this->event('info', 'symlink', $entryRel, 'symbolic link skipped');

                continue;
            }

            if ($type !== self::TYPE_DIR && $type !== self::TYPE_FILE) {
                $this->stats['special']++;
                $this->event('info', 'special', $entryRel, 'not a regular file or directory (socket, pipe or device); skipped');

                continue;
            }

            $name = $this->cleanName($raw, $entryRel);

            if ($name === null) {
                continue;
            }

            if (self::windowsIncompatible($name)) {
                $this->stats['windows_names']++;
            }

            $collision = isset($seen[$name]);
            $seen[$name] = true;

            if ($collision) {
                $this->event('warning', 'name_collision', $entryRel, "another entry of this directory also becomes \"{$name}\" (Unicode normalisation or replaced characters)");
            }

            $row = $existing[$name] ?? null;

            if ($type === self::TYPE_DIR) {
                if ($row !== null && $row->type !== 'folder') {
                    $this->stats['type_conflicts']++;
                    $this->event('warning', 'type_conflict', $entryRel, 'a file in Tidebox has the name of this directory; the directory was not imported');

                    continue;
                }

                if ($row === null && ! $collision) {
                    $childCount++;
                }

                $subdirectories[] = [
                    'rel' => $entryRel,
                    'clean' => $frame['clean'] === '' ? $name : $frame['clean'].'/'.$name,
                    'parent' => $folderId,
                    'name' => $name,
                    // Null: the folder is missing and is created (or, in a
                    // dry run, would be) when the frame is reached.
                    'known' => $row !== null ? (string) $row->id : null,
                    // What the listing saw: the frame is refused when the
                    // entry is something else by the time it is walked.
                    'st' => $st,
                ];

                continue;
            }

            if ($this->onFile !== null) {
                ($this->onFile)($frame['clean'] === '' ? $name : $frame['clean'].'/'.$name, (int) $st['size'], (int) $st['mtime']);
            }

            if ($this->importFile($abs.'/'.$raw, $entryRel, $name, $st, $folderId, $existing, $collision)) {
                $childCount++;
            }
        }

        if ($childCount > $this->stats['max_children']) {
            $this->stats['max_children'] = $childCount;
            $this->stats['max_children_path'] = $frame['clean'] === '' ? '/' : $frame['clean'];
        }

        return $subdirectories;
    }

    /**
     * One regular file. Returns whether it adds a name to the folder.
     *
     * The decision, in this order:
     *  - no live item has the name: create;
     *  - the file there holds this content: already imported;
     *  - with "rename", a numbered twin ("name (2).ext") holds this
     *    content: already imported (so a re-run does not add "name (3)");
     *  - two entries of the source became the same name: only "rename"
     *    can keep both, otherwise a conflict (replacing one with the other
     *    on every run would never converge);
     *  - a folder has the name: only "rename" can import the file;
     *  - otherwise the policy: skip, replace or rename.
     *
     * @param  array<string, int>  $st
     * @param  array<string, File>  $existing  live children of the folder before this directory was walked
     */
    private function importFile(string $abs, string $rel, string $name, array $st, ?string $folderId, array $existing, bool $collision): bool
    {
        $options = $this->options;
        $size = (int) $st['size'];
        $row = $existing[$name] ?? null;

        $this->stats['files']++;
        $this->stats['bytes'] += $size;

        try {
            $sourceSha = null;
            $twin = null;

            if ($row === null && ! $collision) {
                $action = 'create';
            } elseif (($row !== null && $row->type === 'file' && $this->alreadyImported($row, $abs, $st, $sourceSha, $collision))
                || ($options->onConflict === ImportOptions::RENAME && ($twin = $this->renamedTwin($existing, $name, $abs, $st, $sourceSha, $collision)) !== null)) {
                $this->stats['already']++;
                $this->event('info', 'already', $rel, $twin === null ? 'already imported' : "already imported as \"{$twin->name}\"");

                if ($options->moves() && ! $options->dryRun) {
                    $this->converge($twin ?? $row, $abs, $rel, $st, $sourceSha);
                }

                return false;
            } elseif ($options->onConflict === ImportOptions::RENAME) {
                $action = ImportOptions::RENAME;
            } elseif ($collision) {
                $this->conflict($rel, 'another entry of this directory becomes the same name; skipped (only --on-conflict=rename keeps both)');

                return false;
            } elseif ($row !== null && $row->type !== 'file') {
                $this->stats['type_conflicts']++;
                $this->event('warning', 'type_conflict', $rel, 'a folder in Tidebox has the name of this file; the file was not imported (--on-conflict=rename would import it under another name)');

                return false;
            } elseif ($options->onConflict === ImportOptions::SKIP) {
                $this->conflict($rel, 'a different file with this name is already in Tidebox; skipped (see --on-conflict)');

                return false;
            } else {
                $action = ImportOptions::REPLACE;
            }

            if ($options->dryRun) {
                $this->countPlanned($action, $size);
                $this->event('info', 'would_'.$action, $rel, 'dry run');

                return $action !== ImportOptions::REPLACE;
            }

            $this->ingest($abs, $rel, $name, $st, $folderId, $sourceSha);

            return $action !== ImportOptions::REPLACE;
        } catch (DiskFull|StoreUnavailable|QuotaExceeded $e) {
            $this->stop($rel, $e);
        } catch (SourceRefused $e) {
            $this->refuse($rel, $e->getMessage().'; the file was not imported');
        } catch (StorageWriteFailed|InvalidFileName|InvalidParent|NameConflict $e) {
            $this->error($rel, $e->getMessage());
        }

        return false;
    }

    /**
     * Whether $row already holds this source: same size and modification
     * time, or with --checksum (or $strict) the same SHA-256.
     *
     * $strict is for an entry whose name collides with another entry of
     * the same directory: both have the row's name, so only the content
     * can tell which of them the row holds.
     *
     * @param  array<string, int>  $st
     */
    private function alreadyImported(File $row, string $abs, array $st, ?string &$sourceSha, bool $strict = false): bool
    {
        if ((int) $row->size !== (int) $st['size']) {
            return false;
        }

        if (! $this->options->checksum && ! $strict) {
            return $row->modified_at !== null && $row->modified_at->getTimestamp() === (int) $st['mtime'];
        }

        $rowSha = $this->rowSha($row);

        if ($rowSha === null) {
            return false;
        }

        $sourceSha ??= $this->hashSource($abs, $st);

        return hash_equals($rowSha, $sourceSha);
    }

    /**
     * A numbered variant of the name ("name (2).ext", as UniqueName makes
     * them) that already holds this source.
     *
     * @param  array<string, File>  $existing
     * @param  array<string, int>  $st
     */
    private function renamedTwin(array $existing, string $name, string $abs, array $st, ?string &$sourceSha, bool $strict): ?File
    {
        [$stem, $extension] = UniqueName::split($name);
        $pattern = '/\A'.preg_quote($stem, '/').' \(\d{1,9}\)'.preg_quote($extension, '/').'\z/u';

        foreach ($existing as $candidate => $row) {
            if ($row->type === 'file'
                && preg_match($pattern, (string) $candidate) === 1
                && $this->alreadyImported($row, $abs, $st, $sourceSha, $strict)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Store one file: at once in copy mode, into the pending batch in move
     * mode.
     *
     * @param  array<string, int>  $st
     */
    private function ingest(string $abs, string $rel, string $name, array $st, ?string $folderId, ?string $sourceSha): void
    {
        if ($this->options->moves()) {
            // The kernel (fs.protected_hardlinks) refuses to link a file of
            // another user: copy it straight away instead of reading it twice.
            $ownFile = ! function_exists('posix_geteuid') || (int) $st['uid'] === posix_geteuid();
            $blob = $this->linkable && $ownFile ? $this->link($abs, $st, $sourceSha) : null;
            $linked = $blob !== null;
            $blob ??= $this->copy($abs, $st, $sourceSha);

            $this->pending[] = [
                'abs' => $abs,
                'rel' => $rel,
                'blob' => $blob,
                'parent' => $folderId,
                'name' => $name,
                'st' => $st,
                'linked' => $linked,
            ];

            if (count($this->pending) >= self::BATCH) {
                $this->flush();
            }

            return;
        }

        $blob = $this->copy($abs, $st, $sourceSha);

        try {
            $result = $this->writer->store($this->options->userId, $folderId, $name, $blob, $this->writeOptions($st));
        } catch (Throwable $e) {
            // A blob store() did not take is still ours.
            File::discardUnreferencedBlobs([$blob->path]);

            throw $e;
        }

        $this->record($result, $rel);
    }

    /**
     * Commit the rows of the pending batch (move mode) in one transaction,
     * then unlink the sources whose content is now in Tidebox.
     */
    private function flush(): void
    {
        if ($this->pending === []) {
            return;
        }

        $batch = $this->pending;
        $this->pending = [];
        $results = [];

        try {
            DB::transaction(function () use ($batch, &$results): void {
                $results = [];

                // One quota run for the batch: the locks are taken and the
                // usage is counted once, each stored file adds its delta.
                QuotaGuard::run($this->options->userId, function () use ($batch, &$results): void {
                    foreach ($batch as $index => $entry) {
                        // Every statement of store() that can fail runs in its
                        // own savepoint, so a refused file does not abort the
                        // batch; anything else does, and rolls all of it back.
                        try {
                            $results[$index] = $this->writer->store(
                                $this->options->userId,
                                $entry['parent'],
                                $entry['name'],
                                $entry['blob'],
                                $this->writeOptions($entry['st']),
                            );
                        } catch (QuotaExceeded|InvalidFileName|InvalidParent|NameConflict $e) {
                            $results[$index] = $e;
                        }
                    }
                });
            });
        } catch (Throwable $e) {
            // Nothing was committed: the sources stay, the new blob names go.
            $this->discardQuietly(array_map(fn (array $entry) => $entry['blob']->path, $batch));

            foreach ($batch as $entry) {
                $this->error($entry['rel'], 'not imported, the batch could not be committed; the source was left in place');
            }

            $this->stop('', $e, 'committing a batch failed: ');

            return;
        }

        foreach ($batch as $index => $entry) {
            $result = $results[$index] ?? null;

            if ($result instanceof Throwable) {
                $this->discardQuietly([$entry['blob']->path]);

                if ($result instanceof NameConflict && $result->reason === 'type_conflict') {
                    $this->stats['type_conflicts']++;
                    $this->event('warning', 'type_conflict', $entry['rel'], 'a folder in Tidebox has the name of this file; the source was left in place');
                } elseif ($result instanceof QuotaExceeded) {
                    $this->stop($entry['rel'], $result);
                } else {
                    $this->error($entry['rel'], $result->getMessage().' The source was left in place.');
                }

                continue;
            }

            if (! $result instanceof WriteResult) {
                continue;
            }

            $this->record($result, $entry['rel']);

            if ($result->outcome !== WriteResult::SKIPPED) {
                // Its content is in Tidebox (identical content included).
                $this->unlinkSource($entry['abs'], $entry['rel'], $entry['st']);
            }
        }
    }

    /**
     * Move mode, a source that is already imported: remove it when the row
     * provably holds the same bytes (the same inode, or the same SHA-256).
     *
     * @param  array<string, int>  $st
     */
    private function converge(File $row, string $abs, string $rel, array $st, ?string $sourceSha): void
    {
        $same = false;

        if ($this->blobs->isLocal() && (string) $row->disk_path !== '') {
            $blob = @stat($this->blobs->absolutePath((string) $row->disk_path));
            $same = $blob !== false && $blob['dev'] === $st['dev'] && $blob['ino'] === $st['ino'];
        }

        if (! $same) {
            $rowSha = $this->rowSha($row);
            $sourceSha ??= $this->hashSource($abs, $st);
            $same = $rowSha !== null && hash_equals($rowSha, $sourceSha);
        }

        if (! $same) {
            $this->stats['sources_left']++;
            $this->event('warning', 'left_in_place', $rel, 'Tidebox has a file with this name, size and time but other content; the source was left in place (use --checksum with --on-conflict=replace or rename to import it)');

            return;
        }

        $this->unlinkSource($abs, $rel, $st);
    }

    /**
     * The source as a blob by a hard link, without copying a byte. Null
     * when the link is refused (another filesystem, a file of someone
     * else): the caller copies instead.
     *
     * @param  array<string, int>  $st
     *
     * @throws StorageWriteFailed
     */
    private function link(string $abs, array $st, ?string $sourceSha): ?StoredBlob
    {
        // (1) the one read of the source.
        $sha = $sourceSha ?? $this->hashSource($abs, $st);

        // The bytes must be on the disk before a name makes them a blob.
        $this->syncFile($abs, $st);

        // link() does not follow a link in the last component, but a
        // directory on the way could have been swapped meanwhile.
        $this->recheck($abs, '', $st, false);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = $this->blobs->newPath($this->options->userId);

            try {
                $this->blobs->disk()->makeDirectory(dirname($path));
            } catch (Throwable $e) {
                throw new StorageWriteFailed('Cannot create the directory of '.$path.'.', $e);
            }

            $target = $this->blobs->absolutePath($path);
            clearstatcache(true, $target);

            if (file_exists($target) || is_link($target)) {
                continue;
            }

            // (2) the final blob name.
            if (! @link($abs, $target)) {
                return null;
            }

            // The web server must be able to read the blob; add read bits
            // only, as the umask allows (the source goes away anyway).
            $mode = ($st['mode'] & 07777) | (0444 & ~umask());

            if ($mode !== ($st['mode'] & 07777)) {
                @chmod($target, $mode);
            }

            // The new name must be the very inode that was checked and read.
            clearstatcache(true, $target);
            $linked = @lstat($target);

            if ($linked === false || $linked['dev'] !== $st['dev'] || $linked['ino'] !== $st['ino']) {
                @unlink($target);

                throw new SourceRefused('the hard link made for it is not the file its directory listing recorded');
            }

            $this->syncDirectory(dirname($target));

            clearstatcache(true, $abs);

            if (! $this->unchanged($st, @lstat($abs))) {
                @unlink($target);

                throw new StorageWriteFailed('The file changed while it was being imported; it was left as it is.');
            }

            $this->stats['linked']++;

            return new StoredBlob($path, (int) $st['size'], $sha);
        }

        throw new StorageWriteFailed('Cannot find a free blob path.');
    }

    /**
     * The source copied into the store (hashed on the way, synced). The
     * copy is refused when the source changed while it was read.
     *
     * @param  array<string, int>  $st
     *
     * @throws SourceRefused
     * @throws StorageWriteFailed
     * @throws DiskFull
     * @throws StoreUnavailable
     */
    private function copy(string $abs, array $st, ?string $expectedSha): StoredBlob
    {
        $in = $this->openSource($abs, $st);

        try {
            $blob = $this->blobs->putStream($in, $this->options->userId);
        } finally {
            fclose($in);
        }

        clearstatcache(true, $abs);

        $changed = $blob->size !== (int) $st['size']
            || ! $this->unchanged($st, @lstat($abs))
            || ($expectedSha !== null && $blob->sha256 !== null && ! hash_equals($expectedSha, $blob->sha256));

        if ($changed) {
            // Nothing refers to the new blob yet.
            $this->blobs->delete($blob->path);

            throw new StorageWriteFailed('The file changed while it was being imported; it was left as it is.');
        }

        $this->stats['copied']++;

        return $blob;
    }

    /**
     * Remove a source whose content is committed, unless it changed since
     * it was read.
     *
     * @param  array<string, int>  $st
     */
    private function unlinkSource(string $abs, string $rel, array $st): void
    {
        clearstatcache(true, $abs);
        $now = @lstat($abs);

        if ($now === false) {
            $this->event('warning', 'source_gone', $rel, 'the source had already disappeared');

            return;
        }

        try {
            $this->recheck($abs, $rel, $st, false);
        } catch (SourceRefused $e) {
            $this->refuse($rel, $e->getMessage().'; its content is in Tidebox and the source was left in place');

            return;
        }

        if (! $this->unchanged($st, $now)) {
            $this->error($rel, 'the source changed after it was read; Tidebox holds the earlier content and the source was left in place');

            return;
        }

        if (! @unlink($abs)) {
            $this->error($rel, 'imported, but the source cannot be removed (permissions?)');

            return;
        }

        $this->stats['sources_removed']++;
        $this->event('info', 'source_removed', $rel, 'source removed');
    }

    /**
     * Move mode with --prune-empty-dirs: remove a source directory that
     * ended up empty.
     *
     * @param  array<string, int>|null  $st  what the parent's listing recorded
     */
    private function pruneDirectory(string $rel, ?array $st): void
    {
        // Its files must be committed and unlinked first.
        $this->flush();

        if ($this->stopping() || $st === null) {
            return;
        }

        $abs = $this->absolute($rel);

        clearstatcache(true, $abs);

        if (@lstat($abs) === false) {
            return;
        }

        try {
            $this->recheck($abs, $rel, $st, true);
        } catch (SourceRefused $e) {
            $this->refuse($rel, $e->getMessage().'; it was not removed');

            return;
        }

        if (@rmdir($abs)) {
            $this->stats['dirs_removed']++;
            $this->event('info', 'dir_removed', $rel, 'empty directory removed');
        }
    }

    // ── Bookkeeping ─────────────────────────────────────────────────────────

    private function record(WriteResult $result, string $rel): void
    {
        $size = (int) $result->file->size;

        switch ($result->outcome) {
            case WriteResult::CREATED:
                $this->stats['created']++;
                $this->stats['bytes_new'] += $size;
                $this->event('info', 'created', $rel, 'imported');
                break;

            case WriteResult::REPLACED:
                $this->stats['replaced']++;
                $this->stats['bytes_new'] += $size;
                $this->event('info', 'replaced', $rel, 'imported; the earlier content became a version');
                break;

            case WriteResult::RENAMED:
                $this->stats['renamed']++;
                $this->stats['bytes_new'] += $size;
                $this->event('warning', 'renamed', $rel, "the name was taken; imported as \"{$result->file->name}\"");
                break;

            case WriteResult::UNCHANGED:
                $this->stats['unchanged']++;
                $this->event('info', 'unchanged', $rel, 'Tidebox already had this exact content');
                break;

            default:
                $this->conflict($rel, 'the name was taken meanwhile; skipped');
        }
    }

    private function countPlanned(string $action, int $size): void
    {
        $key = match ($action) {
            ImportOptions::REPLACE => 'replaced',
            ImportOptions::RENAME => 'renamed',
            default => 'created',
        };

        $this->stats[$key]++;
        $this->stats['bytes_new'] += $size;
    }

    private function conflict(string $rel, string $message): void
    {
        $this->stats['conflicts']++;
        $this->event('warning', 'conflict', $rel, $message);
    }

    private function error(string $rel, string $message): void
    {
        $this->stats['errors']++;
        $this->event('error', 'error', $rel, $message);
    }

    /**
     * An entry left untouched because it is not, or no longer, safe to use
     * (see recheck()). Counted apart from errors; the first REFUSED_LISTED
     * paths are kept for the summary.
     */
    private function refuse(string $rel, string $message): void
    {
        $this->stats['refused']++;

        if (count($this->stats['refused_paths']) < self::REFUSED_LISTED) {
            $this->stats['refused_paths'][] = $rel === '' ? '/' : $rel;
        }

        $this->event('warning', 'refused', $rel, 'refused: '.$message);
    }

    /** An error after which nothing more can be stored: the run ends. */
    private function stop(string $rel, Throwable $e, string $prefix = ''): void
    {
        $message = $prefix.$e->getMessage();

        $this->error($rel, $message);
        $this->fatal ??= $message;
    }

    private function event(string $level, string $event, string $path, string $message): void
    {
        ($this->log)($level, $event, $path, $message);
    }

    private function stopping(): bool
    {
        if ($this->fatal !== null) {
            return true;
        }

        if (($this->stopRequested)()) {
            $this->stats['interrupted'] = true;

            return true;
        }

        return false;
    }

    /**
     * The sanitised name, or null (logged) when even that is not a valid
     * name.
     */
    private function cleanName(string $raw, string $rel): ?string
    {
        $name = self::sanitizeName($raw);
        $plain = mb_check_encoding($raw, 'UTF-8') ? FileName::normalize($raw) : null;

        if ($name !== $plain) {
            $this->stats['names_changed']++;
            $this->event('warning', 'name_changed', $rel, "stored as \"{$name}\" (invalid UTF-8, control characters or backslashes replaced; original bytes: ".bin2hex($raw).')');
        }

        $reason = FileName::invalidReason($name);

        if ($reason !== null) {
            $this->error($rel, "the name cannot be stored ({$reason})");

            return null;
        }

        return $name;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * The target folder: [exists, id]. A real run creates the missing
     * folders of the path; a dry run only looks them up.
     *
     * @return array{0: bool, 1: ?string}
     *
     * @throws InvalidFileName
     * @throws PathBlocked
     */
    private function resolveInto(): array
    {
        $segments = self::intoSegments($this->options->into);

        if ($segments === []) {
            return [true, null];
        }

        $userId = $this->options->userId;
        $id = null;

        if (! $this->options->dryRun) {
            foreach ($segments as $segment) {
                $id = $this->tree->ensurePath($userId, $id, $segment, $this->folderCache);
            }

            return [true, $id];
        }

        $written = '';

        foreach ($segments as $segment) {
            $written = $written === '' ? $segment : $written.'/'.$segment;
            $child = $this->tree->liveChild($userId, $id, FileName::clean($segment));

            if ($child === null) {
                return [false, null];
            }

            if ($child->type !== 'folder') {
                throw new PathBlocked($written);
            }

            $id = (string) $child->id;
        }

        return [true, $id];
    }

    /**
     * The segments of a Tidebox folder path such as "/a/b".
     *
     * @return list<string>
     *
     * @throws InvalidFileName
     */
    public static function intoSegments(string $path): array
    {
        $segments = [];

        foreach (explode('/', trim($path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            $segments[] = FileName::clean($segment);
        }

        return $segments;
    }

    /**
     * The live children of a folder (null = root), by name.
     *
     * @return array<string, File>
     */
    private function liveChildren(?string $folderId): array
    {
        return File::query()
            ->where('user_id', $this->options->userId)
            ->where('parent_id', $folderId)
            ->notTrashed()
            ->get(['id', 'user_id', 'parent_id', 'name', 'type', 'size', 'modified_at', 'sha256', 'disk_path'])
            ->keyBy('name')
            ->all();
    }

    /**
     * The entry names of a directory, sorted bytewise; null when it cannot
     * be read.
     *
     * @return list<string>|null
     */
    private function listDirectory(string $abs): ?array
    {
        $handle = @opendir($abs);

        if ($handle === false) {
            return null;
        }

        $names = [];

        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    $names[] = $entry;
                }
            }
        } finally {
            closedir($handle);
        }

        sort($names, SORT_STRING);

        return $names;
    }

    /** The SHA-256 of a row's content: stored, or read from its blob. */
    private function rowSha(File $row): ?string
    {
        if (is_string($row->sha256) && preg_match('/\A[0-9a-fA-F]{64}\z/', $row->sha256) === 1) {
            return strtolower($row->sha256);
        }

        if (! $this->blobs->isLocal() || (string) $row->disk_path === '') {
            return null;
        }

        try {
            return $this->blobs->sha256OfFile($this->blobs->absolutePath((string) $row->disk_path));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, int>  $st
     */
    private function writeOptions(array $st): WriteOptions
    {
        return new WriteOptions(
            modifiedAt: CarbonImmutable::createFromTimestamp((int) $st['mtime'], (string) config('app.timezone', 'UTC')),
            onConflict: $this->options->writePolicy(),
        );
    }

    /**
     * Whether $now is still the file $before described: same inode, size
     * and modification time.
     *
     * @param  array<string, int>  $before
     * @param  array<string, int>|false  $now
     */
    private function unchanged(array $before, array|false $now): bool
    {
        return $now !== false
            && $now['dev'] === $before['dev']
            && $now['ino'] === $before['ino']
            && $now['size'] === $before['size']
            && $now['mtime'] === $before['mtime'];
    }

    /**
     * Delete new blobs, but never one a row refers to.
     *
     * @param  list<string>  $paths
     */
    private function discardQuietly(array $paths): void
    {
        try {
            File::discardUnreferencedBlobs($paths);
        } catch (Throwable $e) {
            // Left as orphans for tidebox:fsck.
            report($e);
        }
    }

    private function absolute(string $rel): string
    {
        return $rel === '' ? $this->options->source : $this->options->source.'/'.$rel;
    }

    private function blobRoot(): string
    {
        return rtrim($this->blobs->disk()->path(''), '/');
    }

    /**
     * The directories a walk must never enter or touch anything inside of:
     * the blob root, the scratch directory, the thumbnail root and the
     * application. Returns their "dev:ino" (to know them under any path)
     * and their real paths (to refuse everything below them).
     *
     * @return array{0: array<string, true>, 1: list<string>}
     */
    private function forbiddenDirectories(): array
    {
        $paths = [base_path()];

        if ($this->blobs->isLocal()) {
            $paths[] = $this->blobRoot();
        }

        try {
            $paths[] = $this->blobs->tmpRoot();
        } catch (Throwable) {
            // Not configured: nothing to protect.
        }

        try {
            $thumbs = File::thumbStorage();

            if (method_exists($thumbs, 'path')) {
                $paths[] = rtrim($thumbs->path(''), '/');
            }
        } catch (Throwable) {
            // A remote thumbnail disk has no directory here.
        }

        $forbidden = [];
        $roots = [];

        foreach ($paths as $path) {
            $stat = @stat($path);

            if ($stat !== false) {
                $forbidden[$stat['dev'].':'.$stat['ino']] = true;
            }

            $real = realpath($path);

            if ($real !== false) {
                $roots[] = rtrim($real, '/');
            }

            // The configured spelling too, in case it is reached by it.
            if ($path !== '' && $path[0] === '/') {
                $roots[] = rtrim($path, '/');
            }
        }

        return [$forbidden, array_values(array_unique(array_filter($roots, fn (string $root) => $root !== '')))];
    }

    /** Whether $path is $directory or lies inside it. */
    private static function within(string $directory, string $path): bool
    {
        $directory = rtrim($directory, '/');

        return $directory === '' || $path === $directory || str_starts_with($path, $directory.'/');
    }

    /**
     * Check that the entry at $abs is still the one its directory listing
     * recorded in $recorded, and may be used: not a symbolic link, the same
     * kind, device and inode; its real path exactly where the walk put it
     * under the resolved source; nothing of it inside a protected root.
     * $rel is the path relative to the source ('' = derived from $abs).
     *
     * @param  array<string, int>  $recorded
     *
     * @throws SourceRefused
     */
    private function recheck(string $abs, string $rel, array $recorded, bool $directory): void
    {
        // Both caches: a stale realpath() entry of a swapped directory
        // would hide exactly what this looks for.
        clearstatcache(true);

        $now = @lstat($abs);

        if ($now === false) {
            throw new SourceRefused('it disappeared or cannot be examined any more');
        }

        $type = $now['mode'] & self::TYPE_MASK;

        if ($type === self::TYPE_LINK) {
            throw new SourceRefused('it became a symbolic link after its directory was listed');
        }

        if ($type !== ($directory ? self::TYPE_DIR : self::TYPE_FILE)) {
            throw new SourceRefused('it is no longer a '.($directory ? 'directory' : 'regular file'));
        }

        if ($now['dev'] !== $recorded['dev'] || $now['ino'] !== $recorded['ino']) {
            throw new SourceRefused('another '.($directory ? 'directory' : 'file').' took its name after its directory was listed');
        }

        if ($directory && isset($this->forbidden[$now['dev'].':'.$now['ino']])) {
            throw new SourceRefused('this directory belongs to the Tidebox store or application and is never imported');
        }

        $real = realpath($abs);

        if ($real === false) {
            throw new SourceRefused('its real path cannot be resolved');
        }

        $source = $this->options->source;

        if ($rel === '' && str_starts_with($abs, $source.'/')) {
            $rel = substr($abs, strlen($source) + 1);
        }

        $expected = $rel === '' ? $this->sourceReal : $this->sourceReal.'/'.$rel;

        if (! self::within($this->sourceReal, $real)) {
            throw new SourceRefused('its real path is outside the source directory');
        }

        if ($real !== $expected) {
            throw new SourceRefused('its real path is not where the walk found it (a directory on the way was replaced)');
        }

        foreach ($this->forbiddenRoots as $root) {
            if (self::within($root, $real)) {
                throw new SourceRefused('it is inside the Tidebox store or the application, which are never imported');
            }
        }
    }

    /**
     * The source file opened for reading after recheck(), with fstat() of
     * the open handle matching the recorded device and inode, so the bytes
     * read are those of the checked file whatever happens to the name.
     *
     * @param  array<string, int>  $st
     * @return resource
     *
     * @throws SourceRefused
     * @throws StorageWriteFailed
     */
    private function openSource(string $abs, array $st)
    {
        $this->recheck($abs, '', $st, false);

        $handle = @fopen($abs, 'rb');

        if ($handle === false) {
            throw new StorageWriteFailed('The file cannot be opened for reading.');
        }

        $opened = @fstat($handle);

        if ($opened === false
            || ($opened['mode'] & self::TYPE_MASK) !== self::TYPE_FILE
            || $opened['dev'] !== $st['dev']
            || $opened['ino'] !== $st['ino']) {
            fclose($handle);

            throw new SourceRefused('the file opened is not the one its directory listing recorded');
        }

        return $handle;
    }

    /**
     * SHA-256 of a source file, read through openSource().
     *
     * @param  array<string, int>  $st
     *
     * @throws SourceRefused
     * @throws StorageWriteFailed
     */
    private function hashSource(string $abs, array $st): string
    {
        $in = $this->openSource($abs, $st);

        try {
            $hash = hash_init('sha256');

            while (! feof($in)) {
                $block = fread($in, 1024 * 1024);

                if ($block === false) {
                    throw new StorageWriteFailed('Reading the file failed.');
                }

                hash_update($hash, $block);
            }

            return hash_final($hash);
        } finally {
            fclose($in);
        }
    }

    /**
     * Ask the kernel to put the file's bytes on the disk.
     *
     * @param  array<string, int>  $st
     */
    private function syncFile(string $abs, array $st): void
    {
        $handle = $this->openSource($abs, $st);

        try {
            if (! @fsync($handle)) {
                throw new StorageWriteFailed('The file cannot be synced to disk.');
            }
        } finally {
            fclose($handle);
        }
    }

    /** Make a new directory entry durable. Best effort. */
    private function syncDirectory(string $dir): void
    {
        $handle = @fopen($dir, 'r');

        if ($handle !== false) {
            @fsync($handle);
            fclose($handle);
        }
    }

    /** @return array<string, mixed> */
    private static function emptyStats(): array
    {
        return [
            'directories' => 0,
            'folders_created' => 0,
            'files' => 0,
            'bytes' => 0,
            'created' => 0,
            'replaced' => 0,
            'renamed' => 0,
            'unchanged' => 0,
            'bytes_new' => 0,
            'already' => 0,
            'conflicts' => 0,
            'type_conflicts' => 0,
            'excluded' => 0,
            'symlinks' => 0,
            'special' => 0,
            'names_changed' => 0,
            'windows_names' => 0,
            'max_children' => 0,
            'max_children_path' => '/',
            'linked' => 0,
            'copied' => 0,
            'sources_removed' => 0,
            'sources_left' => 0,
            'dirs_removed' => 0,
            'errors' => 0,
            'refused' => 0,
            'refused_paths' => [],
            'interrupted' => false,
            'linkable' => false,
            'fatal' => null,
        ];
    }
}
