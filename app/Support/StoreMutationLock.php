<?php

namespace App\Support;

use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Services\BlobStore;
use LogicException;

/**
 * The 'cloudspace:store-mutation' lock between the code that adds blobs to
 * the store and the code that deletes blobs nothing refers to.
 *
 * Writers (uploads, the editor, WebDAV, the importer, the copy job) hold it
 * SHARED from the moment a blob lands in the store until the row that
 * refers to it is committed: many writers run at once. Deleting orphans
 * (tidebox:fsck --delete-orphans) holds it EXCLUSIVELY, so it can never
 * see a blob in the short window where it exists but no committed row
 * mentions it yet.
 *
 * A cache lock cannot be shared, so this is an flock() on a file in the
 * scratch directory (tidebox.tmp_path), which every process of the
 * application on this machine sees. The kernel drops the lock when the
 * process dies, so a crash never leaves it stuck.
 *
 * Re-entrant within one process: a writer that calls another writer while
 * it holds the lock does not take it twice.
 */
final class StoreMutationLock
{
    public const NAME = 'cloudspace:store-mutation';

    private const FILE = '.store-mutation.lock';

    /** How many shared holders of this process are inside shared(). */
    private static int $sharedDepth = 0;

    private static bool $exclusiveHeld = false;

    /**
     * Run $callback while holding the lock shared. Waits up to $timeout
     * seconds while an orphan sweep holds it exclusively.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws StoreUnavailable when the lock cannot be had in time
     * @throws StorageWriteFailed when the lock file cannot be opened
     */
    public static function shared(callable $callback, int $timeout = 120): mixed
    {
        if (self::$exclusiveHeld || self::$sharedDepth > 0) {
            self::$sharedDepth++;

            try {
                return $callback();
            } finally {
                self::$sharedDepth--;
            }
        }

        $handle = self::acquire(LOCK_SH, $timeout);
        self::$sharedDepth = 1;

        try {
            return $callback();
        } finally {
            self::$sharedDepth = 0;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Run $callback while holding the lock exclusively (no writer is
     * between storing a blob and committing its row). Waits up to $timeout
     * seconds for running writers to finish.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws StoreUnavailable when the lock cannot be had in time
     * @throws StorageWriteFailed when the lock file cannot be opened
     */
    public static function exclusive(callable $callback, int $timeout = 600): mixed
    {
        if (self::$sharedDepth > 0) {
            throw new LogicException('The store-mutation lock cannot be upgraded from shared to exclusive.');
        }

        if (self::$exclusiveHeld) {
            return $callback();
        }

        $handle = self::acquire(LOCK_EX, $timeout);
        self::$exclusiveHeld = true;

        try {
            return $callback();
        } finally {
            self::$exclusiveHeld = false;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return resource
     */
    private static function acquire(int $mode, int $timeout)
    {
        $path = app(BlobStore::class)->tmpRoot();

        if (! is_dir($path) && ! @mkdir($path, 0750, true) && ! is_dir($path)) {
            throw new StorageWriteFailed("Cannot create the directory {$path}.");
        }

        $file = $path.'/'.self::FILE;
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            throw new StorageWriteFailed("Cannot open the lock file {$file}.");
        }

        $deadline = microtime(true) + max(0, $timeout);

        while (! flock($handle, $mode | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                throw new StoreUnavailable('store_busy');
            }

            usleep(200_000);
        }

        return $handle;
    }
}
