<?php

namespace App\Http\Responses;

use App\Models\File;
use App\Support\InlineSafety;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The one way stored bytes leave the application over HTTP: the owner's
 * stream, download and thumbnail, public share links and old versions.
 *
 * Every response supports byte ranges (video seeking, resumed downloads),
 * conditional requests (304 on a matching validator) and HEAD, and carries
 * the headers of App\Support\InlineSafety, so no call site can serve
 * uploaded content in a way that lets it run in the application's origin.
 *
 * A disk backed by the local filesystem is answered with Symfony's
 * BinaryFileResponse, which sends the file, answers HEAD and can hand the
 * body to the web server (see tidebox.x_sendfile). Any other disk is
 * streamed through PHP. Both branches select the bytes of a Range request
 * with the same parser, so they answer alike.
 */
final class BlobResponder
{
    public const DEFAULT_CACHE_CONTROL = 'private, no-cache';

    /** Read size while discarding the start of a stream that cannot seek. */
    private const SKIP_BLOCK = 1024 * 1024;

    /** Read size while sending content. */
    private const COPY_BLOCK = 256 * 1024;

    /**
     * @param  string  $diskPath  path of the blob, relative to the disk root
     * @param  string  $name  file name shown to the client
     * @param  array{
     *     mime?: string|null,
     *     disposition?: string|null,
     *     etag?: string|null,
     *     lastModified?: DateTimeInterface|null,
     *     cacheControl?: string|null,
     *     disk?: Filesystem|string|null,
     * }  $opts  mime: the stored type; disposition: 'inline' (default) or
     *           'attachment'; etag: validator of the content, quoted or not;
     *           lastModified: when the content last changed; cacheControl:
     *           defaults to 'private, no-cache'; disk: a filesystem or the
     *           name of one, defaults to the blob disk.
     */
    public static function make(Request $request, string $diskPath, string $name, array $opts = []): Response
    {
        $disk = self::disk($opts['disk'] ?? null);

        // Paths come from the database, never from the client; a value that
        // could leave the disk root is still refused.
        if ($diskPath === '' || str_contains($diskPath, "\0") || in_array('..', explode('/', str_replace('\\', '/', $diskPath)), true)) {
            abort(404);
        }

        $attachment = ($opts['disposition'] ?? 'inline') === 'attachment';

        $headers = $attachment
            ? InlineSafety::forAttachment($opts['mime'] ?? null, $name)
            : InlineSafety::headersFor($opts['mime'] ?? null, $name);

        $etag = self::normaliseEtag($opts['etag'] ?? null);
        $lastModified = ($opts['lastModified'] ?? null) instanceof DateTimeInterface ? $opts['lastModified'] : null;
        $cacheControl = trim((string) ($opts['cacheControl'] ?? '')) ?: self::DEFAULT_CACHE_CONTROL;

        // A transfer lasts as long as the client's connection allows.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $local = self::localPath($disk, $diskPath);

        $response = $local !== null
            ? self::fromLocalFile($local)
            : new StreamedResponse(static function (): void {});

        $response->headers->add($headers);
        $response->headers->set('Cache-Control', $cacheControl);

        if ($etag !== null) {
            $response->setEtag($etag);
        }

        if ($lastModified !== null) {
            $response->setLastModified($lastModified);
        }

        if ($local !== null) {
            // Range, If-Range, 416 and HEAD are decided in prepare(), which
            // the framework calls before the response is sent; a matching
            // validator turns the response into a 304 right here.
            $response->isNotModified($request);

            return $response;
        }

        return self::streamed($request, $disk, $diskPath, $response);
    }

    /** A quoted validator for content identified by the given string. */
    public static function etagFor(string $identity): string
    {
        return '"'.md5($identity).'"';
    }

    /**
     * The byte window a Range header selects in content of $size bytes.
     *
     * @return array{0: int, 1: int}|false|null [first, last] (inclusive);
     *                                          false when the range cannot
     *                                          be satisfied (416); null when
     *                                          there is no usable range and
     *                                          the whole content is sent
     */
    public static function parseRange(?string $header, int $size): array|false|null
    {
        $header = trim((string) $header);

        if (strncasecmp($header, 'bytes=', 6) !== 0) {
            return null;
        }

        // Several ranges would need a multipart body: the whole content is
        // a valid answer to them.
        if (preg_match('/^(\d{0,18})\s*-\s*(\d{0,18})$/', trim(substr($header, 6)), $m) !== 1) {
            return null;
        }

        [, $first, $last] = $m;

        if ($first === '' && $last === '') {
            return null;
        }

        if ($first === '') {
            // Suffix: the last N bytes; longer than the content means all of it.
            $suffix = (int) $last;

            if ($suffix === 0 || $size === 0) {
                return false;
            }

            return [max(0, $size - $suffix), $size - 1];
        }

        $start = (int) $first;

        if ($last !== '' && (int) $last < $start) {
            return null;
        }

        if ($start >= $size) {
            // "From the start" of an empty file is simply the empty file.
            return $size === 0 && $start === 0 ? null : false;
        }

        $end = $last === '' ? $size - 1 : min((int) $last, $size - 1);

        return [$start, $end];
    }

    /**
     * Copy $length bytes of $source, starting $offset bytes from its
     * current position, into $sink. A source that can seek is positioned
     * directly; any other is read and discarded up to the offset.
     *
     * @param  resource  $source
     * @param  resource  $sink
     * @param  (callable(): bool)|null  $aborted  asked after every block; true stops the copy
     * @return int bytes written
     */
    public static function copyRange($source, $sink, int $offset, int $length, ?callable $aborted = null): int
    {
        if ($length <= 0 || ! self::skip($source, max(0, $offset), $aborted)) {
            return 0;
        }

        $written = 0;
        $emptyReads = 0;

        while ($written < $length) {
            $data = fread($source, min(self::COPY_BLOCK, $length - $written));

            if ($data === false) {
                break;
            }

            if ($data === '') {
                // End of the content, or a source that stopped delivering.
                if (feof($source) || ++$emptyReads >= 5) {
                    break;
                }

                continue;
            }

            $emptyReads = 0;

            while ($data !== '') {
                $bytes = fwrite($sink, $data);

                if ($bytes === false || $bytes === 0) {
                    return $written;
                }

                $written += $bytes;
                $data = substr($data, $bytes);
            }

            if ($aborted !== null && $aborted()) {
                break;
            }
        }

        return $written;
    }

    /**
     * @param  resource  $source
     * @param  (callable(): bool)|null  $aborted
     */
    private static function skip($source, int $offset, ?callable $aborted): bool
    {
        if ($offset === 0) {
            return true;
        }

        $seekable = (bool) (stream_get_meta_data($source)['seekable'] ?? false);

        if ($seekable && @fseek($source, $offset, SEEK_CUR) === 0) {
            return true;
        }

        $remaining = $offset;
        $emptyReads = 0;

        while ($remaining > 0) {
            $data = fread($source, min(self::SKIP_BLOCK, $remaining));

            if ($data === false) {
                return false;
            }

            if ($data === '') {
                if (feof($source) || ++$emptyReads >= 5) {
                    return false;
                }

                continue;
            }

            $emptyReads = 0;
            $remaining -= strlen($data);

            if ($aborted !== null && $aborted()) {
                return false;
            }
        }

        return true;
    }

    private static function disk(Filesystem|string|null $disk): Filesystem
    {
        if ($disk instanceof Filesystem) {
            return $disk;
        }

        return is_string($disk) && $disk !== '' ? Storage::disk($disk) : File::storage();
    }

    /**
     * The absolute path of the blob when the disk is the local filesystem,
     * null for every other kind of disk. Decided by the adapter, not by the
     * name of the disk.
     */
    private static function localPath(Filesystem $disk, string $diskPath): ?string
    {
        if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return null;
        }

        $path = $disk->path($diskPath);

        if (! is_file($path) || ! is_readable($path)) {
            abort(404);
        }

        return $path;
    }

    private static function fromLocalFile(string $path): BinaryFileResponse
    {
        // Not public, no automatic validators: the caller's ETag and date
        // describe the content, the file's own would change on a restore.
        $response = new class($path, 200, [], false, null, false, false) extends BinaryFileResponse
        {
            /**
             * The parent sends the file, answers HEAD and hands the body to
             * the web server when that is configured. Which bytes a Range
             * header selects is decided here instead, with the parser the
             * streamed branch uses, because the parent's reading differs
             * from RFC 9110 at the edges: it resends a complete file when
             * asked for what follows its last byte (a resumed download that
             * had already finished), refuses a suffix longer than the file,
             * and announces the full length on a 416 that has no body.
             */
            public function prepare(SymfonyRequest $request): static
            {
                parent::prepare($request);

                if (
                    ! $request->isMethod('GET')
                    || ! $request->headers->has('Range')
                    || ! in_array($this->getStatusCode(), [200, 206, 416], true)
                    // No body from PHP: the web server serves the range.
                    || $this->maxlen === 0
                ) {
                    return $this;
                }

                $size = $this->file->getSize();

                if (! is_int($size)) {
                    return $this;
                }

                $range = BlobResponder::requestedRange($request, $this, $size);

                if ($range === false) {
                    $this->setStatusCode(416);
                    $this->headers->set('Content-Range', sprintf('bytes */%d', $size));
                    $this->headers->set('Content-Length', '0');

                    return $this;
                }

                if ($range === null) {
                    $this->setStatusCode(200);
                    $this->offset = 0;
                    $this->maxlen = -1;
                    $this->headers->remove('Content-Range');
                    $this->headers->set('Content-Length', (string) $size);

                    return $this;
                }

                [$first, $last] = $range;

                $this->setStatusCode(206);
                $this->offset = $first;
                $this->maxlen = $last - $first + 1;
                $this->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $first, $last, $size));
                $this->headers->set('Content-Length', (string) $this->maxlen);

                return $this;
            }
        };

        $response->setChunkSize(self::COPY_BLOCK);

        return $response;
    }

    /**
     * Finish a response for a disk that is not the local filesystem: the
     * same status codes and headers as the local branch, the body read from
     * the disk's stream.
     */
    private static function streamed(Request $request, Filesystem $disk, string $diskPath, StreamedResponse $response): StreamedResponse
    {
        if (! $disk->exists($diskPath)) {
            abort(404);
        }

        $size = max(0, (int) $disk->size($diskPath));

        $response->headers->set('Accept-Ranges', $request->isMethodSafe() ? 'bytes' : 'none');
        $response->headers->set('Content-Length', (string) $size);

        if ($response->isNotModified($request)) {
            return $response;
        }

        $range = $request->isMethod('GET') ? self::requestedRange($request, $response, $size) : null;

        if ($range === false) {
            $response->setStatusCode(416);
            $response->headers->set('Content-Range', sprintf('bytes */%d', $size));
            $response->headers->set('Content-Length', '0');

            return $response;
        }

        $offset = 0;
        $length = $size;

        if (is_array($range)) {
            [$offset, $last] = $range;
            $length = $last - $offset + 1;

            $response->setStatusCode(206);
            $response->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $offset, $last, $size));
            $response->headers->set('Content-Length', (string) $length);
        }

        if ($length === 0 || ! $request->isMethod('GET')) {
            return $response;
        }

        // Opened now, so a blob that cannot be read is an error page and
        // not a response cut off after its headers.
        try {
            $stream = $disk->readStream($diskPath);
        } catch (Throwable $e) {
            report($e);
            $stream = null;
        }

        if (! is_resource($stream)) {
            abort(404);
        }

        $response->setCallback(static function () use ($stream, $offset, $length): void {
            $out = fopen('php://output', 'wb');

            try {
                // The loop notices a closed connection itself and stops.
                ignore_user_abort(true);

                if ($out !== false) {
                    self::copyRange($stream, $out, $offset, $length, static fn (): bool => connection_aborted() !== 0);
                }
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                }

                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        });

        return $response;
    }

    /**
     * The usable range of a request against a response that already carries
     * its validators: null when there is none, or when If-Range names a
     * validator that no longer matches (the client then gets the whole
     * current content); false when it cannot be satisfied. Shared by the
     * local and the streamed branch.
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function requestedRange(Request $request, Response $response, int $size): array|false|null
    {
        if (! $request->headers->has('Range')) {
            return null;
        }

        if ($request->headers->has('If-Range')) {
            $ifRange = trim((string) $request->headers->get('If-Range'));
            $etag = $response->getEtag();
            $lastModified = $response->headers->get('Last-Modified');

            $current = ($etag !== null && $ifRange === $etag)
                || ($lastModified !== null && $ifRange === $lastModified);

            if (! $current) {
                return null;
            }
        }

        return self::parseRange($request->headers->get('Range'), $size);
    }

    /** The validator without quotes or weak prefix; null when there is none. */
    private static function normaliseEtag(?string $etag): ?string
    {
        if ($etag === null) {
            return null;
        }

        $etag = trim($etag);

        if (strncmp($etag, 'W/', 2) === 0) {
            $etag = substr($etag, 2);
        }

        $etag = str_replace('"', '', $etag);

        return $etag === '' ? null : $etag;
    }
}
