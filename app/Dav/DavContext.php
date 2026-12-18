<?php

namespace App\Dav;

use App\Models\File;
use App\Models\User;
use App\Services\BlobStore;
use App\Support\QuotaGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Sabre\DAV\Exception\NotAuthenticated;
use Throwable;

/**
 * Everything the WebDAV nodes need to know about the request they serve,
 * so that no node reads global state (Auth::id(), request()):
 *
 *  - the account that signed in (set once authentication succeeded);
 *  - the HTTP method;
 *  - the modification time the client asked for (X-OC-Mtime on a PUT);
 *  - how many bytes the request body should have (PUT only);
 *  - the quota figures, counted at most once per request.
 *
 * One instance per request; nodes receive it through their constructor.
 */
class DavContext
{
    /** Latest timestamp every supported database stores (9999-12-31 23:59:59 UTC). */
    public const MAX_TIMESTAMP = 253402300799;

    private ?User $user = null;

    private readonly string $method;

    /** @var array{0: int, 1: int}|null */
    private ?array $quota = null;

    private bool $mtimeApplied = false;

    public function __construct(private readonly Request $request)
    {
        $this->method = strtoupper($request->getRealMethod());
    }

    public function request(): Request
    {
        return $this->request;
    }

    /** The HTTP method of the request, upper case. */
    public function method(): string
    {
        return $this->method;
    }

    public function setUser(User $user): void
    {
        $this->user = $user;
        $this->quota = null;
    }

    public function hasUser(): bool
    {
        return $this->user !== null;
    }

    /**
     * The account the request acts for.
     *
     * @throws NotAuthenticated when no account signed in (a node must never
     *                          run before authentication; this is the last guard)
     */
    public function user(): User
    {
        return $this->user ?? throw new NotAuthenticated('No account is signed in.');
    }

    public function userId(): int
    {
        return (int) $this->user()->getKey();
    }

    /**
     * How many bytes the body of this request should have: Content-Length,
     * or X-Expected-Entity-Length (what macOS Finder sends with a chunked
     * body). Only for PUT: on every other method the request's
     * Content-Length is the size of something else (the lock XML of a
     * LOCK, the query of a PROPFIND) and never the size of a file that a
     * node is asked to create, so it is null there.
     */
    public function expectedBodyLength(): ?int
    {
        if ($this->method !== 'PUT') {
            return null;
        }

        $length = $this->lengthHeader('Content-Length');
        $expected = $this->lengthHeader('X-Expected-Entity-Length');

        // Finder streams chunked and announces the size separately; a proxy
        // may have added "Content-Length: 0" to such a request.
        if ($expected !== null && $expected > 0 && ($length === null || $length === 0)) {
            return $expected;
        }

        return $length ?? $expected;
    }

    private function lengthHeader(string $name): ?int
    {
        $value = $this->request->headers->get($name);

        // At most 18 digits: always below PHP_INT_MAX, so it never overflows.
        if (is_string($value) && preg_match('/\A\s*(\d{1,18})\s*\z/', $value, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * The modification time the client asked for with X-OC-Mtime (seconds
     * since the epoch, fractions allowed), only on a PUT. Null when absent
     * or absurd: before 1970-01-02, after the year 9999, or more than a day
     * ahead of this server's clock (a wrong clock, not a modification time).
     */
    public function clientMtime(): ?CarbonImmutable
    {
        if ($this->method !== 'PUT') {
            return null;
        }

        $raw = $this->request->headers->get('X-OC-Mtime');

        if (! is_string($raw) || ! is_numeric(trim($raw))) {
            return null;
        }

        $seconds = (int) floor((float) trim($raw));

        if ($seconds < 86400 || $seconds > self::MAX_TIMESTAMP) {
            return null;
        }

        $time = CarbonImmutable::createFromTimestampUTC($seconds);

        return $time->greaterThan(now()->addDay()) ? null : $time;
    }

    /** Remember that a node stored the client's modification time. */
    public function markMtimeApplied(): void
    {
        $this->mtimeApplied = true;
    }

    public function mtimeApplied(): bool
    {
        return $this->mtimeApplied;
    }

    /**
     * Bytes used and bytes still available, as WebDAV reports them on
     * every folder. Counted once per request, however many folders a
     * PROPFIND lists:
     *
     *  - used: the cached storage usage (current content, versions, trash);
     *  - available: what is left of the quota (the account's own, and the
     *    server allocation shared by every account), capped by what is really
     *    free on the disk that holds the blobs minus the reserve the server
     *    keeps (tidebox.min_free_disk_bytes). With no limit at all it is
     *    the free disk space for an admin on a local disk; for a member
     *    (who is not told the server's free space) or on a remote disk
     *    nothing is known, and PHP_INT_MAX is reported.
     *
     * @return array{0: int, 1: int}
     */
    public function quota(): array
    {
        if ($this->quota !== null) {
            return $this->quota;
        }

        $used = File::storageUsed($this->userId());
        // The personal quota and the server allocation (QuotaGuard).
        $left = QuotaGuard::remaining($this->userId());
        $disk = $this->freeDiskBytes();

        $available = match (true) {
            $left !== null && $disk !== null => min($left, $disk),
            $left !== null => $left,
            // The raw free space of the server's disk is an admin's
            // business: a member without any limit gets the "unknown" value.
            $disk !== null && $this->user()->isAdmin() => $disk,
            default => PHP_INT_MAX,
        };

        return $this->quota = [$used, $available];
    }

    /** Forget the counted quota (after a write changed it). */
    public function forgetQuota(): void
    {
        $this->quota = null;
    }

    /**
     * Whether $bytes more fit on the blob disk without eating into the
     * reserve. True when the free space cannot be measured.
     */
    public function fitsOnDisk(int $bytes): bool
    {
        if ($bytes <= 0) {
            return true;
        }

        $free = $this->freeDiskBytes();

        return $free === null || $bytes <= $free;
    }

    /**
     * Free bytes on the filesystem of the blob store minus the reserve, or
     * null when the store is not a local disk or cannot be measured.
     */
    private function freeDiskBytes(): ?int
    {
        try {
            $blobs = app(BlobStore::class);

            if (! $blobs->isLocal()) {
                return null;
            }

            $root = rtrim($blobs->disk()->path(''), '/');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($root === '') {
            return null;
        }

        // On a fresh install the root may not exist yet: measure the
        // nearest existing parent, which is on the same filesystem.
        while (! is_dir($root) && dirname($root) !== $root) {
            $root = dirname($root);
        }

        $free = @disk_free_space($root);

        if ($free === false) {
            return null;
        }

        $reserve = max(0, (int) config('tidebox.min_free_disk_bytes'));

        return max(0, (int) $free - $reserve);
    }
}
