<?php

namespace App\Dav;

use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Support\FileName;
use App\Support\InlineSafety;
use Carbon\CarbonImmutable;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\DAV\PropPatch;
use Throwable;

use function Sabre\HTTP\parseDate;

/**
 * Small pieces shared by the WebDAV nodes.
 */
class DavHelper
{
    /**
     * The columns a node needs. Listings select only these, so a folder
     * with thousands of children stays small in memory.
     */
    public const NODE_COLUMNS = [
        'id',
        'user_id',
        'parent_id',
        'name',
        'type',
        'mime_type',
        'size',
        'disk_path',
        'sha256',
        'modified_at',
        'coalescable',
        'is_trashed',
        'created_at',
        'updated_at',
    ];

    /** Properties that set the content date of a node. */
    public const MTIME_PROPERTIES = [
        '{DAV:}lastmodified',
        '{urn:schemas-microsoft-com:}Win32LastModifiedTime',
    ];

    /** Properties Windows writes after an upload; accepted and ignored. */
    public const IGNORED_PROPERTIES = [
        '{urn:schemas-microsoft-com:}Win32CreationTime',
        '{urn:schemas-microsoft-com:}Win32LastAccessTime',
        '{urn:schemas-microsoft-com:}Win32FileAttributes',
    ];

    /** The single validator of the content (see File::etag()). */
    public static function etag(File $file): string
    {
        return $file->etag();
    }

    /**
     * The stored type as a header value: a well-formed media type, or
     * application/octet-stream when the stored value is empty or malformed.
     */
    public static function contentType(?string $mime): string
    {
        $type = InlineSafety::baseType($mime);

        return $type === '' ? 'application/octet-stream' : $type;
    }

    /**
     * The forms a requested name may be stored under: as sent, and in NFC
     * (macOS sends decomposed names; Tidebox stores composed ones).
     * Empty when no item can have that name, so no query is needed (and
     * invalid UTF-8 or a NUL byte never reaches PostgreSQL, which raises).
     *
     * @return list<string>
     */
    public static function lookupNames(mixed $name): array
    {
        if (! is_string($name) || $name === '' || ! mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0")) {
            return [];
        }

        $names = array_values(array_unique([$name, FileName::normalize($name)]));

        return array_values(array_filter(
            $names,
            fn (string $candidate) => mb_strlen($candidate, 'UTF-8') <= FileName::MAX_LENGTH,
        ));
    }

    /**
     * Of several rows found for lookupNames(), the one the client meant:
     * the exact spelling first, then the NFC form.
     *
     * @param  iterable<File>  $rows
     */
    public static function pickByName(iterable $rows, string $requested): ?File
    {
        $exact = null;
        $other = null;

        foreach ($rows as $row) {
            if ($row->name === $requested) {
                $exact ??= $row;
            } else {
                $other ??= $row;
            }
        }

        return $exact ?? $other;
    }

    /**
     * A name ready to be stored (NFC, validated), or 400 Bad Request.
     *
     * @throws BadRequest
     */
    public static function cleanName(mixed $name): string
    {
        try {
            return FileName::clean(is_string($name) ? $name : '');
        } catch (InvalidFileName $e) {
            throw self::invalidName($e);
        }
    }

    /**
     * The request body (or the content of a COPY source) as a readable
     * stream: sabre hands over a stream, a string or nothing.
     *
     * @param  resource|string|null  $data
     * @return resource
     *
     * @throws BadRequest
     */
    public static function bodyStream(mixed $data)
    {
        if (is_resource($data)) {
            return $data;
        }

        if ($data !== null && ! is_string($data)) {
            throw new BadRequest('The request body cannot be read.');
        }

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new DavException('Cannot open a temporary stream.');
        }

        fwrite($stream, (string) $data);
        rewind($stream);

        return $stream;
    }

    /**
     * A point in time from a WebDAV property value: seconds since the
     * epoch, an HTTP date ("Tue, 14 Nov 2023 22:13:20 GMT", what Windows
     * sends in Win32LastModifiedTime) or an ISO 8601 date. Null when the
     * value is none of these or lies outside 1970-01-02 .. 9999-12-31.
     */
    public static function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $seconds = null;

        if (is_numeric($value)) {
            $seconds = (int) floor((float) $value);
        } else {
            $http = parseDate($value);

            if ($http instanceof \DateTime) {
                $seconds = $http->getTimestamp();
            } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?\z/i', $value) === 1) {
                try {
                    $seconds = CarbonImmutable::parse($value, 'UTC')->getTimestamp();
                } catch (Throwable) {
                    return null;
                }
            }
        }

        if ($seconds === null || $seconds < 86400 || $seconds > DavContext::MAX_TIMESTAMP) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC($seconds);
    }

    /**
     * Run a write of the file tree and turn the application's domain
     * exceptions into the WebDAV errors clients understand. sabre's own
     * exceptions pass through untouched.
     *
     *   invalid name                      400 Bad Request
     *   incomplete body                   400 Bad Request (nothing stored)
     *   name taken / blocked              409 Conflict
     *   folder into its own subtree       409 Conflict
     *   item or folder gone               404 Not Found
     *   quota exceeded, disk full         507 Insufficient Storage
     *   storage not mounted, store busy   503 Service Unavailable
     *   write to the storage failed       500
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws DavException
     */
    public static function translate(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (DavException $e) {
            throw $e;
        } catch (InvalidFileName $e) {
            throw self::invalidName($e);
        } catch (IncompleteUpload $e) {
            throw new BadRequest("The request body was incomplete: {$e->receivedBytes} of {$e->expectedBytes} bytes arrived. Nothing was stored.");
        } catch (NameConflict|PathBlocked|MoveConflicts) {
            throw new Conflict('An item with this name already exists in the folder.');
        } catch (TreeCycle) {
            throw new Conflict('A folder cannot be moved or copied into itself or into one of its subfolders.');
        } catch (InvalidParent|InvalidSource) {
            throw new NotFound('The item or its folder no longer exists.');
        } catch (QuotaExceeded) {
            throw new InsufficientStorage('Storage quota exceeded. Nothing was stored.');
        } catch (DiskFull) {
            throw new InsufficientStorage('There is not enough free space on the server. Nothing was stored.');
        } catch (CopyFailed $e) {
            throw match ($e->reason) {
                CopyFailed::QUOTA => new InsufficientStorage('Storage quota exceeded. Nothing was copied.'),
                CopyFailed::NO_SPACE => new InsufficientStorage('There is not enough free space on the server. Nothing was copied.'),
                CopyFailed::STORE_BUSY => new ServiceUnavailable('The storage is busy with maintenance. Try again later.'),
                default => self::reported($e, new DavException('The copy could not be made. Nothing was copied.')),
            };
        } catch (StoreUnavailable $e) {
            if ($e->reason !== 'store_busy') {
                report($e);
            }

            throw new ServiceUnavailable('The storage is not available right now. Try again later.');
        } catch (StorageWriteFailed $e) {
            report($e);

            throw new DavException('The file could not be written to the storage.');
        }
    }

    /** Report the cause and hand back the answer for the client. */
    private static function reported(Throwable $cause, DavException $answer): DavException
    {
        report($cause);

        return $answer;
    }

    private static function invalidName(InvalidFileName $e): BadRequest
    {
        return new BadRequest('This name cannot be used: '.$e->reason.'.');
    }

    /**
     * PROPPATCH of a node: {DAV:}lastmodified and Win32LastModifiedTime set
     * the content date (modified_at); Win32CreationTime, Win32LastAccessTime
     * and Win32FileAttributes, which Windows sends after every upload, are
     * accepted and ignored. Every other property is left to the server,
     * which answers 403 for it. On the root there is no row: the date is
     * accepted and ignored too.
     *
     * @param  File|null  $model  the node's row (updated in memory as well)
     */
    public static function patchProperties(PropPatch $propPatch, ?File $model, DavContext $context): void
    {
        $propPatch->handle(self::IGNORED_PROPERTIES, fn () => true);

        foreach (self::MTIME_PROPERTIES as $property) {
            $propPatch->handle($property, function (mixed $value) use ($model, $context): bool|int {
                $time = self::parseTime($value);

                if ($time === null) {
                    // 409: the value is not a date this server can store.
                    return 409;
                }

                if ($model === null) {
                    return true;
                }

                $row = File::query()
                    ->whereKey($model->getKey())
                    ->where('user_id', $context->userId())
                    ->notTrashed()
                    ->first();

                if ($row === null) {
                    return 404;
                }

                $row->modified_at = $time;
                $row->save();

                $model->modified_at = $row->modified_at;
                $model->syncOriginalAttribute('modified_at');

                return true;
            });
        }
    }

    /**
     * The dead properties a node reports. Only asked with an empty list (a
     * COPY carrying the properties of its source over): the content date
     * travels with the copy. A PROPFIND gets nothing from here, so no
     * property is added to an allprop answer.
     *
     * @param  array<int, string>  $requested
     * @return array<string, string>
     */
    public static function deadProperties(array $requested, ?File $model): array
    {
        if ($requested !== [] || $model?->modified_at === null) {
            return [];
        }

        return ['{DAV:}lastmodified' => (string) $model->modified_at->getTimestamp()];
    }
}
