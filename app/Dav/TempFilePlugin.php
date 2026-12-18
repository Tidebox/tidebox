<?php

namespace App\Dav;

use App\Support\FileName;
use Closure;
use FilesystemIterator;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\DAV\ICollection;
use Sabre\DAV\TemporaryFileFilterPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

use function Sabre\Uri\split;

/**
 * Keeps the metadata litter of desktop clients out of the file tree:
 * a file whose name matches one of PATTERNS is stored in a separate
 * directory (tidebox.dav.temp_path), answered from there by GET, PUT,
 * PROPFIND and DELETE, never listed in a folder, never counted in the
 * quota, and removed by tidebox:prune-dav once nobody wrote it for a
 * day.
 *
 * sabre's own list is REPLACED, not extended. Its defaults also matched
 * ordinary files: '/^.(.*).swp$/' takes any name of four or more
 * characters ending in "swp" (notes.swp), '/^\.dat(.*)$/' takes .data and
 * .database.yml, and the unescaped dots in the .DS_Store, desktop.ini and
 * Thumbs.db patterns match other names too. A real file caught by them
 * would live only in the temp directory and be deleted after a day.
 * The list here is anchored and escaped; Vim swap files, .dat*,
 * desktop.ini and Thumbs.db are ordinary files.
 *
 * Guards against swallowing a real file:
 *
 *  - an item that already exists in the tree under such a name (imported,
 *    uploaded in the browser, or made by COPY/MOVE, which this filter
 *    does not intercept) is always served from the tree;
 *  - each account has its own directory (sabre would share one between
 *    every account, keyed by the path alone);
 *  - a LOCK on a name that is already a temp file does not empty it
 *    (sabre creates the file of a LOCK with an empty body).
 *
 * Guards against using the temp directory as storage outside the quota:
 *
 *  - a name is a temp file only when its parent is an existing folder of
 *    the account's tree; otherwise the request goes to the tree, which
 *    answers 404 or 409 as for any other name;
 *  - one temp file holds at most tidebox.dav.temp_max_file_bytes
 *    (64 MB unless configured, never more than HARD_MAX_BYTES);
 *  - an account keeps at most tidebox.dav.temp_max_bytes (200 MB) in at
 *    most tidebox.dav.temp_max_files (1000) temp files. A write that
 *    would go past either answers 507 Insufficient Storage and stores
 *    nothing. Part files of writes in progress count against the bytes.
 *
 * A temp file body is written to a part file that is renamed into place
 * only once complete and checked against the account's limits, so an
 * interrupted or refused upload never leaves half a file behind. The final
 * check and the rename run under a per-account lock (USAGE_LOCK in the
 * account's directory), so two writes at the same time cannot both pass
 * the limits.
 */
class TempFilePlugin extends TemporaryFileFilterPlugin
{
    /**
     * macOS AppleDouble files ("._photo.jpg"), Finder folder settings,
     * Microsoft Office owner files ("~$report.docx") and LibreOffice lock
     * files (".~lock.report.odt#").
     *
     * @var list<string>
     */
    public const PATTERNS = [
        '/^\._/',
        '/^\.DS_Store$/',
        '/^~\$/',
        '/^\.~lock\..*#$/',
    ];

    /**
     * Largest temp file accepted unless tidebox.dav.temp_max_file_bytes
     * says otherwise (AppleDouble files carry resource forks).
     */
    public const MAX_BYTES = 64 * 1024 * 1024;

    /** The single-file size no configuration can raise the limit above. */
    public const HARD_MAX_BYTES = 100 * 1024 * 1024;

    /** Default total of an account's temp files (bytes). */
    public const DEFAULT_TOTAL_BYTES = 200 * 1024 * 1024;

    /** Default number of temp files an account may keep. */
    public const DEFAULT_TOTAL_FILES = 1000;

    /** The lock file of an account's directory (not matched by FILE_PATTERN). */
    public const USAGE_LOCK = '.usage.lock';

    /** How long a write waits for the account's lock before giving up. */
    private const LOCK_WAIT_SECONDS = 20;

    /** Names of the files this plugin writes, including part files. */
    public const FILE_PATTERN = '/^sabredav_[0-9a-f]{32}\.tempfile(\.part-[0-9a-f]{16})?$/';

    /**
     * @param  Closure(): int  $userId  the signed-in account
     */
    public function __construct(private readonly Closure $userId)
    {
        // sabre's constructor is not called on purpose: it creates its
        // directory right away and fails the whole request when it cannot.
        // Here the directory is made on first use (getDataDir()), so a
        // missing or read-only temp path only affects the metadata files.
        $this->temporaryFilePatterns = self::PATTERNS;
    }

    /**
     * Where temp files are kept: tidebox.dav.temp_path, or a directory
     * in the application's storage when it is not set.
     */
    public static function baseDirectory(): string
    {
        $configured = config('tidebox.dav.temp_path');

        $path = is_string($configured) && trim($configured) !== ''
            ? $configured
            : storage_path('app/dav-temp');

        return rtrim($path, '/');
    }

    /** Largest single temp file, in bytes (configured, at most HARD_MAX_BYTES). */
    public static function maxFileBytes(): int
    {
        return min(self::HARD_MAX_BYTES, self::configuredInt('temp_max_file_bytes', self::MAX_BYTES));
    }

    /** Largest total of one account's temp files, in bytes. */
    public static function maxTotalBytes(): int
    {
        return self::configuredInt('temp_max_bytes', self::DEFAULT_TOTAL_BYTES);
    }

    /** Most temp files one account may keep. */
    public static function maxFiles(): int
    {
        return self::configuredInt('temp_max_files', self::DEFAULT_TOTAL_FILES);
    }

    /**
     * A whole, non-negative number from tidebox.dav.<key>, or the
     * default when it is missing or not such a number.
     */
    private static function configuredInt(string $key, int $default): int
    {
        $value = config('tidebox.dav.'.$key);

        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && preg_match('/\A\s*\d+\s*\z/', $value) === 1) {
            return (int) trim($value);
        }

        return $default;
    }

    /** True for a name that this plugin keeps out of the tree. */
    public static function matches(string $name): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * sabre 4 stops the request when a beforeMethod listener returns false
     * and sends nothing (Server::invokeMethod() returns before its own
     * sendResponse()): the answer the filter prepared would be lost and
     * the client would get no response. It is sent here.
     *
     * @return bool|null
     */
    public function beforeMethod(RequestInterface $request, ResponseInterface $response)
    {
        $result = parent::beforeMethod($request, $response);

        if ($result === false) {
            $this->server->sapi->sendResponse($response);

            return false;
        }

        return null;
    }

    /**
     * @param  string  $path
     * @return bool|string
     */
    protected function isTempFile($path)
    {
        $path = (string) $path;
        [$parent, $name] = split($path);

        if ($name === null || $name === '' || ! self::matches($name)) {
            return false;
        }

        // A real item of that name wins: it is served and changed as usual.
        if ($this->server->tree->nodeExists($path)) {
            return false;
        }

        // Only next to a folder that exists in the account's tree: a temp
        // name under a missing path is answered by the tree (404, or 409
        // for a PUT), so the temp directory cannot hold files at paths
        // that do not exist.
        if (! $this->parentIsFolder((string) $parent)) {
            return false;
        }

        return $this->getDataDir().'/sabredav_'.md5(trim(FileName::normalize($path), '/')).'.tempfile';
    }

    /** Whether $parent (relative to /dav/, '' = the root) is a folder of the tree. */
    private function parentIsFolder(string $parent): bool
    {
        $parent = trim($parent, '/');

        if ($parent === '') {
            return true;
        }

        try {
            return $this->server->tree->getNodeForPath($parent) instanceof ICollection;
        } catch (DavException) {
            // Not found, or not reachable for this account.
            return false;
        }
    }

    /**
     * One directory per account, created on first use.
     *
     * @return string
     */
    protected function getDataDir()
    {
        $dir = self::baseDirectory().'/u'.($this->userId)();

        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new InsufficientStorage('The temporary file directory cannot be created.');
        }

        return $dir;
    }

    /**
     * @param  string  $tempLocation
     * @return bool
     */
    public function httpPut(RequestInterface $request, ResponseInterface $hR, $tempLocation)
    {
        $hR->setHeader('X-Sabre-Temp', 'true');

        $newFile = ! file_exists($tempLocation);

        if (! $newFile && $request->getHeader('If-None-Match')) {
            throw new PreconditionFailed('The resource already exists, and an If-None-Match header was supplied');
        }

        $declared = $request->getHeader('Content-Length');
        $declared = is_string($declared) && preg_match('/\A\s*\d+\s*\z/', $declared) === 1 ? (int) trim($declared) : null;

        $this->store($tempLocation, $request->getBody(), $declared);

        $hR->setHeader('Content-Length', '0');
        $hR->setStatus($newFile ? 201 : 204);

        return false;
    }

    /**
     * The file of a LOCK on a new name (an empty body). A temp file that is
     * already there keeps its content.
     *
     * @param  string  $uri
     * @param  resource  $data
     * @param  bool  $modified
     * @return bool|null
     */
    public function beforeCreateFile($uri, $data, ICollection $parent, $modified)
    {
        $tempPath = $this->isTempFile($uri);

        if (! is_string($tempPath)) {
            return null;
        }

        $this->server->httpResponse->setHeader('X-Sabre-Temp', 'true');

        if (! file_exists($tempPath)) {
            $this->store($tempPath, $data);
        }

        return false;
    }

    /**
     * What an account's temp directory holds, leaving out the names in
     * $except: the bytes of every temp and part file, and the number of
     * temp files (part files are writes in progress or left by a write
     * that died; they count against the bytes, not the files).
     *
     * @param  list<string>  $except  base names not counted
     * @return array{bytes: int, files: int}
     */
    public static function usage(string $directory, array $except = []): array
    {
        $bytes = 0;
        $files = 0;

        if (! is_dir($directory)) {
            return ['bytes' => 0, 'files' => 0];
        }

        $skip = array_flip($except);

        try {
            foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var SplFileInfo $entry */
                $name = $entry->getFilename();

                if (isset($skip[$name]) || preg_match(self::FILE_PATTERN, $name, $match) !== 1) {
                    continue;
                }

                if ($entry->isLink() || ! $entry->isFile()) {
                    continue;
                }

                clearstatcache(true, $entry->getPathname());
                $size = @filesize($entry->getPathname());
                $bytes += $size === false ? 0 : $size;

                if (! isset($match[1]) || $match[1] === '') {
                    $files++;
                }
            }
        } catch (UnexpectedValueException) {
            // The directory went away while it was read: nothing is in it.
        }

        return ['bytes' => $bytes, 'files' => $files];
    }

    /**
     * Copies the body into a part file next to the target and, once it is
     * complete and within the account's limits, renames it into place.
     *
     * @param  resource|string|null  $body
     * @param  int|null  $declared  the Content-Length of the request, when sent
     *
     * @throws InsufficientStorage
     * @throws ServiceUnavailable
     */
    private function store(string $target, mixed $body, ?int $declared = null): void
    {
        $directory = dirname($target);
        $targetName = basename($target);
        $maxFile = self::maxFileBytes();
        $maxTotal = self::maxTotalBytes();

        // A first look before a byte is read, so a client that announces a
        // body too large is refused at once.
        $usage = self::usage($directory, [$targetName]);
        $this->checkFileCount($target, $usage['files']);

        if ($declared !== null && $declared > $maxFile) {
            throw $this->tooLarge($maxFile);
        }

        $room = max(0, $maxTotal - $usage['bytes']);

        if ($declared !== null && $declared > $room) {
            throw $this->accountFull($maxTotal);
        }

        $limit = min($maxFile, $room);
        $partName = $targetName.'.part-'.bin2hex(random_bytes(8));
        $part = $directory.'/'.$partName;
        $out = @fopen($part, 'xb');

        if ($out === false) {
            throw new InsufficientStorage('The temporary file could not be written.');
        }

        $complete = false;

        try {
            $written = 0;

            if (is_resource($body)) {
                while (! feof($body)) {
                    $chunk = fread($body, 1024 * 1024);

                    if ($chunk === false) {
                        break;
                    }

                    $written += strlen($chunk);

                    if ($written > $limit) {
                        throw $written > $maxFile ? $this->tooLarge($maxFile) : $this->accountFull($maxTotal);
                    }

                    if ($chunk !== '' && fwrite($out, $chunk) !== strlen($chunk)) {
                        throw new InsufficientStorage('The temporary file could not be written.');
                    }
                }
            } elseif (is_string($body) && $body !== '') {
                $written = strlen($body);

                if ($written > $limit) {
                    throw $written > $maxFile ? $this->tooLarge($maxFile) : $this->accountFull($maxTotal);
                }

                if (fwrite($out, $body) !== $written) {
                    throw new InsufficientStorage('The temporary file could not be written.');
                }
            }

            if (! fclose($out)) {
                $out = null;

                throw new InsufficientStorage('The temporary file could not be written.');
            }

            $out = null;

            // The final check: other writes may have finished meanwhile.
            $this->withUsageLock($directory, function () use ($directory, $target, $targetName, $partName, $part, $written, $maxTotal): void {
                $usage = self::usage($directory, [$targetName, $partName]);
                $this->checkFileCount($target, $usage['files']);

                if ($maxTotal < $usage['bytes'] + $written) {
                    throw $this->accountFull($maxTotal);
                }

                if (! @rename($part, $target)) {
                    throw new InsufficientStorage('The temporary file could not be written.');
                }
            });

            $complete = true;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }

            if (! $complete) {
                try {
                    @unlink($part);
                } catch (Throwable) {
                    // Left for tidebox:prune-dav.
                }
            }
        }
    }

    /**
     * A new temp file must leave the account within its number of files;
     * replacing one that exists adds none.
     *
     * @throws InsufficientStorage
     */
    private function checkFileCount(string $target, int $others): void
    {
        clearstatcache(true, $target);

        if (! file_exists($target) && $others >= self::maxFiles()) {
            throw new InsufficientStorage('Too many temporary files are stored for this account ('.self::maxFiles().' at most). Nothing was stored.');
        }
    }

    private function tooLarge(int $maxFile): InsufficientStorage
    {
        return new InsufficientStorage('Files of this kind are limited to '.self::megabytes($maxFile).'. Nothing was stored.');
    }

    private function accountFull(int $maxTotal): InsufficientStorage
    {
        return new InsufficientStorage('The temporary files of this account are limited to '.self::megabytes($maxTotal).' in all. Nothing was stored.');
    }

    private static function megabytes(int $bytes): string
    {
        if ($bytes < 1024 * 1024) {
            return number_format($bytes).' bytes';
        }

        $mb = $bytes / (1024 * 1024);

        return ($mb === floor($mb) ? number_format($mb) : number_format($mb, 1)).' MB';
    }

    /**
     * Run $callback holding the account's exclusive lock, waiting at most
     * LOCK_WAIT_SECONDS for it.
     *
     * @param  Closure(): void  $callback
     *
     * @throws InsufficientStorage when the lock file cannot be opened
     * @throws ServiceUnavailable when the lock stays taken
     */
    private function withUsageLock(string $directory, Closure $callback): void
    {
        $handle = @fopen($directory.'/'.self::USAGE_LOCK, 'c');

        if ($handle === false) {
            throw new InsufficientStorage('The temporary file could not be written.');
        }

        try {
            $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;

            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new ServiceUnavailable('Another write of this account is in progress. Try again.');
                }

                usleep(100_000);
            }

            try {
                $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
