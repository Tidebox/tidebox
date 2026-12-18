<?php

namespace App\Dav;

use App\Support\FileName;
use Closure;
use Illuminate\Support\Facades\DB;
use Sabre\DAV\Locks\Backend\AbstractBackend;
use Sabre\DAV\Locks\Backend\PDO as PdoBackend;
use Sabre\DAV\Locks\LockInfo;

/**
 * WebDAV locks in the dav_locks table, through sabre's own PDO backend on
 * the application's database connection.
 *
 * sabre keys a lock by the path inside the WebDAV tree only. In Tidebox
 * every account has its own tree under /dav, so "/dav/report.docx" of one
 * account and of another are different files. The backend therefore
 * stores every path with the account in front ("u12/report.docx") and
 * hands sabre back the plain path, so a lock never reaches into another
 * account's files.
 *
 * Paths are stored in Unicode NFC, like file names: macOS sends
 * decomposed names, Windows and Linux composed ones, and both spell the
 * same file.
 *
 * The timeout is fixed at 30 minutes by sabre's backend (the client's
 * Timeout header is not honoured): a client that crashed leaves its lock
 * for at most that long.
 */
class LockBackend extends AbstractBackend
{
    public const TABLE = 'dav_locks';

    private ?PdoBackend $inner = null;

    /**
     * @param  Closure(): int  $userId  the signed-in account; only asked once
     *                                  sabre needs a lock, which is always
     *                                  after authentication
     */
    public function __construct(private readonly Closure $userId) {}

    /**
     * @param  string  $uri
     * @param  bool  $returnChildLocks
     * @return list<LockInfo>
     */
    public function getLocks($uri, $returnChildLocks): array
    {
        $locks = $this->inner()->getLocks($this->stored((string) $uri), (bool) $returnChildLocks);

        $own = [];

        foreach ($locks as $lock) {
            $path = $this->plain((string) $lock->uri);

            // Every query starts with this account's prefix and a "/", so a
            // row of another account cannot come back; checked anyway.
            if ($path === null) {
                continue;
            }

            $lock->uri = $path;
            $own[] = $lock;
        }

        return $own;
    }

    /**
     * @param  string  $uri
     */
    public function lock($uri, LockInfo $lockInfo): bool
    {
        $uri = (string) $uri;
        $result = $this->inner()->lock($this->stored($uri), $lockInfo);

        // sabre answers the LOCK with this object (lockroot): the path the
        // client knows, not the stored one.
        $lockInfo->uri = FileName::normalize($uri);

        return (bool) $result;
    }

    /**
     * Removes the lock by its own path. sabre passes the request path,
     * which is a child of the locked folder when a depth-infinity lock is
     * released through a file inside it, or when a deleted folder takes
     * the locks of its children along (sabre's PDO backend would delete
     * nothing in both cases and leave the lock behind).
     *
     * @param  string  $uri
     */
    public function unlock($uri, LockInfo $lockInfo): bool
    {
        $path = is_string($lockInfo->uri) ? $lockInfo->uri : (string) $uri;

        return $this->inner()->unlock($this->stored($path), $lockInfo);
    }

    /** "u<id>" for the root of the account's tree, "u<id>/<path>" below it. */
    private function stored(string $uri): string
    {
        $uri = trim(FileName::normalize($uri), '/');

        return $uri === '' ? $this->prefix() : $this->prefix().'/'.$uri;
    }

    /** The path inside the account's tree, or null for another account's row. */
    private function plain(string $stored): ?string
    {
        $prefix = $this->prefix();

        if ($stored === $prefix) {
            return '';
        }

        return str_starts_with($stored, $prefix.'/') ? substr($stored, strlen($prefix) + 1) : null;
    }

    private function prefix(): string
    {
        return 'u'.($this->userId)();
    }

    private function inner(): PdoBackend
    {
        if ($this->inner === null) {
            $connection = DB::connection();
            $this->inner = new PdoBackend($connection->getPdo());
            $this->inner->tableName = $connection->getTablePrefix().self::TABLE;
        }

        return $this->inner;
    }
}
