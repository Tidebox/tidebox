<?php

namespace App\Services\Backup;

/**
 * The folder backups work in (tidebox.backup.work_path, storage/app/backup):
 *
 *  - ssh/      the key Tidebox signs in to other servers with, and the
 *              known_hosts files of the servers the owner confirmed;
 *  - cache/    restic's cache (indexes and folder listings: makes runs
 *              faster, rebuilt when lost);
 *  - stage/    what a run adds to the snapshot besides the files: the
 *              database dump, server.json and the list of every account's
 *              files (catalog/, CatalogWriter);
 *  - snapshots/  the backups each destination holds, as last seen there
 *              (SnapshotList), for the page that recovers files;
 *  - recover/  opened lists of files, one per account and backup, removed
 *              after a day (FileRecovery);
 *  - tmp/      short-lived files (the key file of a restic command);
 *  - run.lock  held while a backup or check runs (flock: released by the
 *              kernel when the process dies, so a killed run never blocks
 *              the next one).
 *
 * Never part of a snapshot except stage/. Only the server's own user can
 * read it (0700).
 */
final class Workspace
{
    /** @return string the work folder, without a trailing slash, with its subfolders made */
    public static function ensure(): string
    {
        $root = self::root();

        foreach (['', '/ssh', '/cache', '/stage', '/snapshots', '/recover', '/tmp'] as $sub) {
            $dir = $root.$sub;

            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new ResticException(ResticException::FAILED, "The backup work folder {$dir} could not be created.");
            }
        }

        @chmod($root, 0700);
        @chmod($root.'/ssh', 0700);

        return $root;
    }

    public static function root(): string
    {
        return rtrim((string) config('tidebox.backup.work_path', storage_path('app/backup')), '/');
    }

    /**
     * Run $work while holding the backup lock; throws ResticException::BUSY
     * when another backup or check still holds it after $wait seconds.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  (callable(): void)|null  $waiting  called at every try while it waits; may throw to give up
     * @return T
     */
    public static function exclusively(callable $work, int $wait = 0, ?callable $waiting = null): mixed
    {
        $file = self::ensure().'/run.lock';
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            throw new ResticException(ResticException::FAILED, "The backup lock {$file} could not be opened.");
        }

        try {
            $until = time() + $wait;

            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (time() >= $until) {
                    throw new ResticException(ResticException::BUSY, 'Another backup is running on this server.');
                }

                if ($waiting !== null) {
                    $waiting();
                }

                sleep(2);
            }

            ftruncate($handle, 0);
            fwrite($handle, (string) getmypid());

            try {
                return $work();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /** Whether a backup or check holds the lock right now. */
    public static function busy(): bool
    {
        $file = self::root().'/run.lock';

        if (! is_file($file)) {
            return false;
        }

        $handle = @fopen($file, 'r');

        if ($handle === false) {
            return false;
        }

        try {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                flock($handle, LOCK_UN);

                return false;
            }

            return true;
        } finally {
            fclose($handle);
        }
    }

    /** Remove what the last run staged (call it holding the lock), and stale key files. */
    public static function clean(): void
    {
        self::emptyDirectory(self::root().'/stage');
        self::removeStaleKeyFiles();
    }

    /**
     * Key files that a killed command left behind. restic reads its key
     * file when it starts, so one older than ten minutes is never needed,
     * even by a command still running.
     */
    public static function removeStaleKeyFiles(): void
    {
        $tmp = self::root().'/tmp';

        foreach (@scandir($tmp) ?: [] as $entry) {
            $path = $tmp.'/'.$entry;

            if (str_starts_with($entry, 'key-') && is_file($path) && (int) @filemtime($path) < time() - 600) {
                @unlink($path);
            }
        }
    }

    private static function emptyDirectory(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (is_dir($path) && ! is_link($path)) {
                self::emptyDirectory($path);
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
    }
}
