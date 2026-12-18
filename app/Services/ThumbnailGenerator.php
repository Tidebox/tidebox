<?php

namespace App\Services;

use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\ThumbnailFailed;
use App\Models\File;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Server-side thumbnails (480 px) of images, videos and PDFs, and the
 * mid-size preview rendition (2048 px WebP) of large images.
 *
 * Everything runs off-request (App\Jobs\GenerateThumbnail and the
 * tidebox:thumbs command), at the lowest CPU priority, with a timeout,
 * and with ffmpeg locked down for untrusted input: it may only read local
 * files (-protocol_whitelist file) and only through the demuxers listed
 * below (-format_whitelist), so a playlist or a concat script that someone
 * named "holiday.mp4" cannot make it open other files of the machine.
 *
 * Where things go:
 *
 *  - thumbnails: "cloudspace/{uid}/thumbs/{random}.webp" (".jpg" for PDF)
 *    on File::thumbStorage(), referenced by files.thumb_path; a new
 *    thumbnail always gets a new path, so the path identifies it;
 *  - renditions: "previews/{uid}/{2 hex}/{blob basename}.webp" on the same
 *    disk, derived from the blob path. A blob never changes, so the
 *    rendition changes exactly when the content does and needs no column.
 *    "{...}.none" next to it records that the blob gets no rendition (it
 *    is small enough, or making one failed), so the nightly backfill does
 *    not look at it again.
 *
 * Failures that belong to the content (the converter exits non-zero, times
 * out, writes nothing usable) are ThumbnailFailed and mark the row
 * (files.thumb_failed_at). Failures of the machine (a disk that cannot be
 * written) are thrown as they are and leave the row pending.
 */
class ThumbnailGenerator
{
    public const KIND_IMAGE = 'image';

    public const KIND_VIDEO = 'video';

    public const KIND_PDF = 'pdf';

    /** Long edge of a preview rendition. */
    public const RENDITION_EDGE = 2048;

    /**
     * Images at or below this size never get a rendition: whatever their
     * dimensions, the original is already cheap to show.
     */
    public const RENDITION_MIN_BYTES = 512 * 1024;

    public const THUMB_QUALITY = 78;

    public const RENDITION_QUALITY = 82;

    /** Largest content copied to a scratch file when the blob disk is not local. */
    public const REMOTE_COPY_MAX = 64 * 1024 * 1024;

    /** Larger images are refused instead of being decoded (memory). */
    public const MAX_PIXELS = 100_000_000;

    /** An output smaller than this is an empty image (a video seek past the end). */
    private const MIN_OUTPUT_BYTES = 100;

    /** Where in a video the thumbnail is taken first, in seconds. */
    private const VIDEO_SEEK = 3;

    /**
     * Demuxers ffmpeg may use for an image. image2 is the demuxer ffmpeg
     * picks for a path that ends in an image extension (blobs stored before
     * the random names had none); the blob paths never contain % or glob
     * characters, so it reads only the one file. mov reads AVIF.
     */
    public const IMAGE_FORMATS = [
        'image2', 'jpeg_pipe', 'png_pipe', 'webp_pipe', 'gif', 'gif_pipe',
        'bmp_pipe', 'tiff_pipe', 'mov',
    ];

    /** Demuxers ffmpeg may use for a video (names from `ffmpeg -demuxers`, 6.1). */
    public const VIDEO_FORMATS = [
        'mov', 'matroska', 'avi', 'mpegts', 'mpeg', 'ogg', 'asf', 'flv',
    ];

    private const IMAGE_MIMES = [
        'image/jpeg', 'image/pjpeg', 'image/jpg', 'image/png', 'image/apng',
        'image/webp', 'image/gif', 'image/bmp', 'image/x-bmp', 'image/x-ms-bmp',
        'image/tiff', 'image/avif',
    ];

    private const IMAGE_EXTENSIONS = [
        'jpg', 'jpeg', 'jpe', 'jfif', 'png', 'apng', 'webp', 'gif', 'bmp',
        'tif', 'tiff', 'avif',
    ];

    /** Animated formats: a still rendition would lose the animation. */
    private const NO_RENDITION_MIMES = ['image/gif', 'image/apng'];

    private const NO_RENDITION_EXTENSIONS = ['gif', 'apng'];

    /** ".ts" is left out on purpose: far more of them are TypeScript. */
    private const VIDEO_EXTENSIONS = [
        'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'avi', 'ogv', 'wmv', 'asf',
        'flv', 'mpg', 'mpeg', 'mpe', 'mts', 'm2ts', '3gp', '3g2', 'vob',
    ];

    private const PDF_MIMES = ['application/pdf', 'application/x-pdf'];

    /** Never thumbnailed, whatever the type says: browsers cannot show them either. */
    private const EXCLUDED_MIMES = [
        'image/svg+xml', 'image/heic', 'image/heif', 'image/heic-sequence',
        'image/heif-sequence',
    ];

    private const EXCLUDED_EXTENSIONS = ['svg', 'svgz', 'heic', 'heif', 'hif'];

    /** Lists of other files: never a video, whatever the name says. */
    private const PLAYLIST_MIMES = [
        'application/vnd.apple.mpegurl', 'application/x-mpegurl',
        'audio/mpegurl', 'audio/x-mpegurl', 'video/x-mpegurl',
        'application/dash+xml', 'audio/x-scpls', 'application/xspf+xml',
        'application/vnd.ms-wpl', 'application/sdp',
    ];

    private const PLAYLIST_EXTENSIONS = [
        'm3u', 'm3u8', 'pls', 'xspf', 'mpd', 'wpl', 'ffconcat', 'concat',
        'sdp', 'cue', 'txt',
    ];

    /** Types that say nothing about the content: the extension decides. */
    private const GENERIC_MIMES = [
        '', 'application/octet-stream', 'binary/octet-stream',
        'application/x-empty', 'inode/x-empty', 'application/unknown',
    ];

    /** Containers that may or may not hold video: the extension decides. */
    private const AMBIGUOUS_MIMES = [
        'application/ogg', 'application/mp4', 'application/x-matroska',
        'application/vnd.rn-realmedia',
    ];

    /** Depth of withoutJobs() calls in progress. */
    private static int $suppressed = 0;

    /** @var array<string, string|null> resolved executables by configured name */
    private static array $binaries = [];

    public function __construct(private BlobStore $blobs) {}

    // ── Switches ────────────────────────────────────────────────────────────

    public static function enabled(): bool
    {
        return (bool) config('tidebox.thumbnails.enabled', true);
    }

    /**
     * Run $callback without queueing thumbnail jobs for the rows it writes
     * (a bulk import fills them afterwards with tidebox:thumbs).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutJobs(callable $callback): mixed
    {
        self::$suppressed++;

        try {
            return $callback();
        } finally {
            self::$suppressed--;
        }
    }

    public static function jobsSuppressed(): bool
    {
        return self::$suppressed > 0;
    }

    /** Thumbnail long edge in pixels (tidebox.thumbnails.size). */
    public static function thumbSize(): int
    {
        return max(32, min(2048, (int) config('tidebox.thumbnails.size', 480)));
    }

    // ── Classification ──────────────────────────────────────────────────────

    /**
     * What kind of thumbnail the content can get: 'image', 'video', 'pdf',
     * or null for none (folders, SVG and HEIC/HEIF, playlists, anything
     * else). The stored type decides; the extension only when the type is
     * generic.
     */
    public function kind(File $file): ?string
    {
        if ($file->isFolder() || ! $file->disk_path) {
            return null;
        }

        return self::kindOf($file->mime_type, $file->name);
    }

    public static function kindOf(?string $mime, string $name): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (in_array($mime, self::PLAYLIST_MIMES, true) || in_array($extension, self::PLAYLIST_EXTENSIONS, true)) {
            return null;
        }

        if (in_array($mime, self::EXCLUDED_MIMES, true) || in_array($extension, self::EXCLUDED_EXTENSIONS, true)) {
            return null;
        }

        if (in_array($mime, self::IMAGE_MIMES, true)) {
            return self::KIND_IMAGE;
        }

        if (str_starts_with($mime, 'video/')) {
            return self::KIND_VIDEO;
        }

        if (in_array($mime, self::PDF_MIMES, true)) {
            return self::KIND_PDF;
        }

        if (! in_array($mime, self::GENERIC_MIMES, true) && ! in_array($mime, self::AMBIGUOUS_MIMES, true)) {
            return null;
        }

        return match (true) {
            in_array($extension, self::IMAGE_EXTENSIONS, true) && in_array($mime, self::GENERIC_MIMES, true) => self::KIND_IMAGE,
            in_array($extension, self::VIDEO_EXTENSIONS, true) => self::KIND_VIDEO,
            $extension === 'pdf' && in_array($mime, self::GENERIC_MIMES, true) => self::KIND_PDF,
            default => null,
        };
    }

    /** Whether the tool for this kind is installed right now. */
    public function available(string $kind): bool
    {
        return match ($kind) {
            self::KIND_IMAGE, self::KIND_VIDEO => $this->binary('ffmpeg') !== null,
            self::KIND_PDF => $this->binary('pdftoppm') !== null,
            default => false,
        };
    }

    /**
     * The executable configured under tidebox.thumbnails.{tool}: an
     * absolute path that must be executable, or a name looked up in PATH.
     */
    public function binary(string $tool): ?string
    {
        $configured = trim((string) config("tidebox.thumbnails.{$tool}", $tool));

        if ($configured === '') {
            return null;
        }

        if (array_key_exists($configured, self::$binaries)) {
            return self::$binaries[$configured];
        }

        if (str_contains($configured, '/')) {
            $found = is_file($configured) && is_executable($configured) ? $configured : null;
        } else {
            $found = (new ExecutableFinder)->find($configured, null, ['/usr/local/bin', '/usr/bin', '/bin']);
        }

        return self::$binaries[$configured] = $found;
    }

    /** Forget resolved executables (after installing a tool in a long-running worker). */
    public static function forgetBinaries(): void
    {
        self::$binaries = [];
    }

    // ── Renditions ──────────────────────────────────────────────────────────

    /** Where the rendition of a blob of that user lives on the thumbnail disk. */
    public static function renditionPathFor(int|string $userId, string $diskPath): string
    {
        $base = basename(str_replace('\\', '/', $diskPath));
        $base = ltrim((string) preg_replace('/[^A-Za-z0-9._-]/', '_', $base), '.');

        if ($base === '') {
            $base = md5($diskPath);
        }

        return sprintf('previews/%d/%s/%s.webp', (int) $userId, substr(md5($base), 0, 2), $base);
    }

    /** The marker recording that a blob gets no rendition. */
    public static function noRenditionMarkerFor(int|string $userId, string $diskPath): string
    {
        return substr(self::renditionPathFor($userId, $diskPath), 0, -strlen('.webp')).'.none';
    }

    /** The rendition path of the current content, null for a row without content. */
    public static function renditionPath(File $file): ?string
    {
        return $file->disk_path ? self::renditionPathFor((int) $file->user_id, $file->disk_path) : null;
    }

    /** The rendition of the current content, when one has been written. */
    public function existingRendition(File $file): ?string
    {
        $path = self::renditionPath($file);

        if ($path === null) {
            return null;
        }

        try {
            return File::thumbStorage()->exists($path) ? $path : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether the content may get a rendition at all (a still image above
     * RENDITION_MIN_BYTES), without looking at the disk.
     */
    public function mayHaveRendition(File $file): bool
    {
        if ($this->kind($file) !== self::KIND_IMAGE || (int) $file->size <= self::RENDITION_MIN_BYTES) {
            return false;
        }

        $mime = strtolower((string) $file->mime_type);
        $extension = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));

        return ! in_array($mime, self::NO_RENDITION_MIMES, true)
            && ! in_array($extension, self::NO_RENDITION_EXTENSIONS, true);
    }

    /**
     * Whether a rendition should still be attempted: possible, not written
     * yet, and not already given up on (unless $retry).
     */
    public function needsRendition(File $file, bool $retry = false): bool
    {
        if (! $this->mayHaveRendition($file)) {
            return false;
        }

        $disk = File::thumbStorage();

        try {
            if ($disk->exists(self::renditionPathFor((int) $file->user_id, $file->disk_path))) {
                return false;
            }

            return $retry || ! $disk->exists(self::noRenditionMarkerFor((int) $file->user_id, $file->disk_path));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Delete the rendition (and the marker) of a blob that is no longer
     * the content of any file.
     */
    public static function deleteRenditionOf(int|string $userId, string $diskPath): void
    {
        $disk = File::thumbStorage();

        foreach ([self::renditionPathFor($userId, $diskPath), self::noRenditionMarkerFor($userId, $diskPath)] as $path) {
            try {
                $disk->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    // ── Generation ──────────────────────────────────────────────────────────

    /**
     * Make what the file is missing: its thumbnail, and for a large image
     * its rendition. Safe to run at any time and more than once: a result
     * is only attached while the row still holds the same content and no
     * thumbnail (compare-and-set), otherwise it is thrown away.
     *
     * @param  bool  $retry  also when a previous attempt failed
     * @param  bool  $replace  make a new thumbnail even when one exists
     * @return array{thumb: string, rendition: string} what happened:
     *                                                 thumb: created | failed | exists | skipped (failed before) |
     *                                                 pending (tool missing) | unsupported | stale (content changed);
     *                                                 rendition: created | failed | none (not needed) | exists | skipped
     *
     * @throws StorageWriteFailed when the thumbnail disk cannot be written
     */
    public function process(File $file, bool $retry = false, bool $replace = false): array
    {
        $result = ['thumb' => 'unsupported', 'rendition' => 'skipped'];
        $kind = $this->kind($file);

        if ($kind === null) {
            return $result;
        }

        if (! $this->available($kind)) {
            $result['thumb'] = 'pending';

            return $result;
        }

        $diskPath = (string) $file->disk_path;
        $oldThumb = $file->thumb_path;

        $wantThumb = $replace || ($oldThumb === null && ($retry || $file->thumb_failed_at === null));
        $wantRendition = $kind === self::KIND_IMAGE && $this->needsRendition($file, $retry || $replace);

        if (! $wantThumb) {
            $result['thumb'] = $oldThumb !== null ? 'exists' : 'skipped';
        }

        if ($kind === self::KIND_IMAGE && ! $wantRendition) {
            $result['rendition'] = $this->existingRendition($file) !== null ? 'exists' : 'none';
        }

        if (! $wantThumb && ! $wantRendition) {
            return $result;
        }

        try {
            $this->withSource($file, function (string $source) use ($file, $kind, $diskPath, $oldThumb, $wantThumb, $wantRendition, &$result): void {
                if ($kind === self::KIND_IMAGE) {
                    $this->assertDecodable($source);
                }

                if ($wantThumb) {
                    $result['thumb'] = $this->makeThumbnail($file, $kind, $source, $diskPath, $oldThumb);
                }

                if ($wantRendition) {
                    $result['rendition'] = $this->makeRendition($file, $source, $diskPath);
                }
            });
        } catch (ThumbnailFailed $e) {
            // The content cannot be read or decoded at all.
            if ($wantThumb && $oldThumb === null) {
                $result['thumb'] = $this->markFailed($file, $diskPath, $e) ? 'failed' : 'stale';
            }

            if ($wantRendition) {
                $this->markNoRendition($file, $diskPath);
                $result['rendition'] = 'failed';
            }
        }

        return $result;
    }

    /**
     * Make a thumbnail of the content and store it on the thumbnail disk.
     * Nothing is attached to the row; process() does that.
     *
     * @return string the path on File::thumbStorage()
     *
     * @throws ThumbnailFailed
     * @throws StorageWriteFailed
     */
    public function generate(File $file): string
    {
        $kind = $this->kind($file);

        if ($kind === null) {
            throw ThumbnailFailed::because('This type of file gets no thumbnail.');
        }

        if (! $this->available($kind)) {
            throw ThumbnailFailed::because("The tool for {$kind} thumbnails is not installed.");
        }

        return $this->withSource($file, function (string $source) use ($file, $kind): string {
            if ($kind === self::KIND_IMAGE) {
                $this->assertDecodable($source);
            }

            return $this->renderAndStoreThumbnail($file, $kind, $source);
        });
    }

    /**
     * @return string created | failed | stale
     */
    private function makeThumbnail(File $file, string $kind, string $source, string $diskPath, ?string $oldThumb): string
    {
        try {
            $stored = $this->renderAndStoreThumbnail($file, $kind, $source);
        } catch (ThumbnailFailed $e) {
            if ($oldThumb !== null) {
                // A replacement that failed keeps the thumbnail there was.
                Log::info('Thumbnail regeneration failed; the previous one is kept.', ['file' => $file->id, 'reason' => $e->getMessage()]);

                return 'failed';
            }

            return $this->markFailed($file, $diskPath, $e) ? 'failed' : 'stale';
        }

        $query = File::query()
            ->whereKey($file->getKey())
            ->where('disk_path', $diskPath);

        $oldThumb === null
            ? $query->whereNull('thumb_path')
            : $query->where('thumb_path', $oldThumb);

        // Query builder: no model events and no updated_at bump, the
        // content did not change.
        $attached = $query->toBase()->update(['thumb_path' => $stored, 'thumb_failed_at' => null]) === 1;

        if (! $attached) {
            // The content changed or another run was faster: this one is
            // of no use to anybody.
            $this->deleteThumbIfUnused($stored);

            return 'stale';
        }

        $file->forceFill(['thumb_path' => $stored, 'thumb_failed_at' => null])->syncOriginalAttributes(['thumb_path', 'thumb_failed_at']);

        if ($oldThumb !== null && $oldThumb !== $stored) {
            DB::afterCommit(fn () => $this->deleteThumbIfUnused($oldThumb));
        }

        return 'created';
    }

    /**
     * @return string created | none | failed
     */
    private function makeRendition(File $file, string $source, string $diskPath): string
    {
        $size = @getimagesize($source);

        if (! is_array($size) || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            // Unknown dimensions (a format PHP cannot measure): the
            // original is shown, as for any other image.
            $this->markNoRendition($file, $diskPath);

            return 'none';
        }

        if (max((int) $size[0], (int) $size[1]) <= self::RENDITION_EDGE) {
            $this->markNoRendition($file, $diskPath);

            return 'none';
        }

        $target = self::renditionPathFor((int) $file->user_id, $diskPath);
        $tmp = $this->blobs->tmpFile('preview');

        try {
            $this->runFfmpegImage($source, $tmp, self::RENDITION_EDGE, self::RENDITION_QUALITY);
            $this->assertOutput($tmp, self::RENDITION_EDGE);
            $this->store($tmp, $target);
        } catch (ThumbnailFailed $e) {
            Log::info('Preview rendition failed.', ['file' => $file->id, 'reason' => $e->getMessage()]);
            $this->markNoRendition($file, $diskPath);

            return 'failed';
        } finally {
            @unlink($tmp);
        }

        // The content changed while the rendition was made: the listener
        // that cleans up after a change may already have run.
        $current = File::query()->whereKey($file->getKey())->value('disk_path');

        if ($current !== $diskPath) {
            self::deleteRenditionOf((int) $file->user_id, $diskPath);

            return 'failed';
        }

        try {
            File::thumbStorage()->delete(self::noRenditionMarkerFor((int) $file->user_id, $diskPath));
        } catch (Throwable) {
            // A leftover marker is harmless: the rendition is looked for first.
        }

        return 'created';
    }

    /**
     * @throws ThumbnailFailed
     * @throws StorageWriteFailed
     */
    private function renderAndStoreThumbnail(File $file, string $kind, string $source): string
    {
        $edge = self::thumbSize();
        $tmp = $this->blobs->tmpFile('thumb');

        try {
            $extension = match ($kind) {
                self::KIND_PDF => $this->renderPdf($source, $tmp, $edge),
                self::KIND_VIDEO => $this->renderVideo($source, $tmp, $edge),
                default => $this->renderImage($source, $tmp, $edge),
            };

            $path = sprintf('cloudspace/%d/thumbs/%s.%s', (int) $file->user_id, Str::random(40), $extension);
            $this->store($tmp, $path);

            return $path;
        } finally {
            @unlink($tmp);
        }
    }

    /** @return string extension of the output */
    private function renderImage(string $source, string $out, int $edge): string
    {
        $this->runFfmpegImage($source, $out, $edge, self::THUMB_QUALITY);
        $this->assertOutput($out, $edge);

        return 'webp';
    }

    /**
     * A representative frame a few seconds in; for a clip shorter than
     * that (an empty output), the start.
     *
     * @return string extension of the output
     */
    private function renderVideo(string $source, string $out, int $edge): string
    {
        try {
            $this->runFfmpegVideo($source, $out, $edge, self::VIDEO_SEEK);
            $this->assertOutput($out, $edge);

            return 'webp';
        } catch (ThumbnailFailed) {
            @file_put_contents($out, '');
        }

        $this->runFfmpegVideo($source, $out, $edge, 0);
        $this->assertOutput($out, $edge);

        return 'webp';
    }

    /** @return string extension of the output */
    private function renderPdf(string $source, string $out, int $edge): string
    {
        // pdftoppm appends ".jpg" to the output root it is given.
        $root = $out.'-pdf';
        $written = $root.'.jpg';

        try {
            $this->run([
                $this->binary('pdftoppm'),
                '-f', '1', '-l', '1',
                '-singlefile',
                '-scale-to', (string) $edge,
                '-jpeg', '-jpegopt', 'quality=80',
                $source,
                $root,
            ]);

            if (! is_file($written) || ! @rename($written, $out)) {
                throw ThumbnailFailed::because('pdftoppm wrote no image.');
            }
        } finally {
            @unlink($written);
        }

        $this->assertOutput($out, $edge);

        return 'jpg';
    }

    private function runFfmpegImage(string $source, string $out, int $edge, int $quality): void
    {
        $this->run([
            ...$this->ffmpegInput($source, self::IMAGE_FORMATS),
            '-map', '0:v:0',
            '-frames:v', '1',
            '-vf', $this->scaleFilter($edge),
            '-an', '-sn', '-dn',
            '-c:v', 'libwebp',
            '-quality', (string) $quality,
            '-f', 'webp',
            '-y', $out,
        ]);
    }

    private function runFfmpegVideo(string $source, string $out, int $edge, int $seek): void
    {
        $this->run([
            ...$this->ffmpegInput($source, self::VIDEO_FORMATS, $seek),
            '-map', '0:v:0',
            '-frames:v', '1',
            '-vf', 'thumbnail=24,'.$this->scaleFilter($edge),
            '-an', '-sn', '-dn',
            '-c:v', 'libwebp',
            '-quality', (string) self::THUMB_QUALITY,
            '-f', 'webp',
            '-y', $out,
        ]);
    }

    /**
     * The hardened start of every ffmpeg command line.
     *
     * @param  list<string>  $formats
     * @return list<string>
     */
    private function ffmpegInput(string $source, array $formats, ?int $seek = null): array
    {
        $args = [
            (string) $this->binary('ffmpeg'),
            '-nostdin',
            '-hide_banner',
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-format_whitelist', implode(',', $formats),
        ];

        if ($seek !== null && $seek > 0) {
            $args[] = '-ss';
            $args[] = (string) $seek;
        }

        // "file:" keeps a path that starts with a dash or holds a colon
        // from being read as an option or another protocol.
        return [...$args, '-i', 'file:'.$source];
    }

    /** Fit within edge x edge, never enlarge, keep the aspect ratio. */
    private function scaleFilter(int $edge): string
    {
        return "scale=w='min({$edge},iw)':h='min({$edge},ih)':force_original_aspect_ratio=decrease";
    }

    /**
     * Run a converter at the lowest priority with the configured timeout.
     *
     * @param  list<string|null>  $command
     *
     * @throws ThumbnailFailed
     */
    private function run(array $command): void
    {
        if (in_array(null, $command, true)) {
            throw ThumbnailFailed::because('The converter is not installed.');
        }

        $timeout = max(5, (int) config('tidebox.thumbnails.timeout', 60));

        try {
            $result = Process::timeout($timeout)->run([...$this->nicePrefix(), ...$command]);
        } catch (ProcessTimedOutException) {
            throw ThumbnailFailed::because("The converter took longer than {$timeout} s.");
        } catch (Throwable $e) {
            throw ThumbnailFailed::because('The converter could not be started: '.$e->getMessage());
        }

        if (! $result->successful()) {
            $error = trim(Str::limit(trim($result->errorOutput()), 500));

            throw ThumbnailFailed::because('The converter exited with code '.$result->exitCode().($error !== '' ? ": {$error}" : '.'));
        }
    }

    /** @return list<string> */
    private function nicePrefix(): array
    {
        $nice = (int) config('tidebox.thumbnails.nice', 19);

        if ($nice <= 0) {
            return [];
        }

        $binary = self::$binaries['nice'] ??= (new ExecutableFinder)->find('nice', null, ['/usr/bin', '/bin']);

        return $binary === null ? [] : [$binary, '-n', (string) min(19, $nice)];
    }

    /**
     * The output exists, is not an empty frame and is an image within the
     * requested box.
     *
     * @throws ThumbnailFailed
     */
    private function assertOutput(string $path, int $edge): void
    {
        clearstatcache(true, $path);

        $bytes = is_file($path) ? (int) filesize($path) : 0;

        if ($bytes < self::MIN_OUTPUT_BYTES) {
            throw ThumbnailFailed::because('The converter wrote no usable image.');
        }

        $size = @getimagesize($path);

        if (! is_array($size) || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            throw ThumbnailFailed::because('The converter wrote something that is not an image.');
        }

        // One pixel of tolerance for rounding.
        if (max((int) $size[0], (int) $size[1]) > $edge + 1) {
            throw ThumbnailFailed::because('The converter wrote an image larger than asked.');
        }
    }

    /**
     * Refuse images whose decoded size would use too much memory. An image
     * PHP cannot measure is left to ffmpeg.
     *
     * @throws ThumbnailFailed
     */
    private function assertDecodable(string $source): void
    {
        $size = @getimagesize($source);

        if (is_array($size) && (int) $size[0] * (int) $size[1] > self::MAX_PIXELS) {
            throw ThumbnailFailed::because(sprintf('The image has %d x %d pixels, more than the generator decodes.', $size[0], $size[1]));
        }
    }

    // ── Storage ─────────────────────────────────────────────────────────────

    /**
     * Call $callback with a local path to the content: the blob itself on a
     * local disk, a scratch copy (deleted afterwards) on any other.
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     *
     * @throws ThumbnailFailed when the content is missing or too large to copy
     */
    private function withSource(File $file, callable $callback): mixed
    {
        $diskPath = (string) $file->disk_path;

        if ($this->blobs->isLocal()) {
            try {
                $path = $this->blobs->absolutePath($diskPath);
            } catch (Throwable $e) {
                throw ThumbnailFailed::because('The blob path is not valid: '.$e->getMessage());
            }

            clearstatcache(true, $path);

            if (! is_file($path) || ! is_readable($path)) {
                throw ThumbnailFailed::because('The content is missing from the blob store.');
            }

            return $callback($path);
        }

        $disk = File::storage();

        try {
            $size = (int) $disk->size($diskPath);
        } catch (Throwable) {
            throw ThumbnailFailed::because('The content is missing from the blob store.');
        }

        if ($size > self::REMOTE_COPY_MAX) {
            throw ThumbnailFailed::because('The content is too large to copy from a remote blob store.');
        }

        $tmp = $this->blobs->tmpFile('source');

        try {
            $in = $disk->readStream($diskPath);
            $out = @fopen($tmp, 'wb');

            if (! is_resource($in) || $out === false) {
                throw ThumbnailFailed::because('The content could not be read.');
            }

            try {
                stream_copy_to_stream($in, $out);
            } finally {
                fclose($out);
                fclose($in);
            }

            return $callback($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Put a finished output in place on the thumbnail disk. On a local disk
     * it appears at its path in one rename, so a request never reads half
     * of it.
     *
     * @throws StorageWriteFailed
     */
    private function store(string $tmp, string $path): void
    {
        $disk = File::thumbStorage();

        if ($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $target = $disk->path($path);
            $dir = dirname($target);

            try {
                $disk->makeDirectory(dirname($path));
            } catch (Throwable $e) {
                throw new StorageWriteFailed("Cannot create the directory {$dir}.", $e);
            }

            $part = $dir.'/.'.basename($target).'.'.Str::random(8).'.part';

            if (! @copy($tmp, $part)) {
                @unlink($part);

                throw new StorageWriteFailed("Cannot write {$part}.");
            }

            @chmod($part, 0666 & ~umask());

            if (! @rename($part, $target)) {
                @unlink($part);

                throw new StorageWriteFailed("Cannot move a thumbnail into {$target}.");
            }

            return;
        }

        $in = @fopen($tmp, 'rb');

        if ($in === false) {
            throw new StorageWriteFailed("Cannot read {$tmp}.");
        }

        try {
            if ($disk->writeStream($path, $in) === false) {
                throw new StorageWriteFailed("The thumbnail disk refused {$path}.");
            }
        } catch (StorageWriteFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new StorageWriteFailed("Cannot store {$path}: {$e->getMessage()}", $e);
        } finally {
            fclose($in);
        }
    }

    /**
     * Record a failed thumbnail on the row, if it still holds the content
     * that failed and has no thumbnail.
     */
    private function markFailed(File $file, string $diskPath, ThumbnailFailed $e): bool
    {
        Log::info('Thumbnail failed.', ['file' => $file->id, 'reason' => $e->getMessage()]);

        $now = now();

        $marked = File::query()
            ->whereKey($file->getKey())
            ->where('disk_path', $diskPath)
            ->whereNull('thumb_path')
            ->toBase()
            ->update(['thumb_failed_at' => $now]) === 1;

        if ($marked) {
            $file->forceFill(['thumb_failed_at' => $now])->syncOriginalAttributes(['thumb_failed_at']);
        }

        return $marked;
    }

    private function markNoRendition(File $file, string $diskPath): void
    {
        try {
            File::thumbStorage()->put(self::noRenditionMarkerFor((int) $file->user_id, $diskPath), '');
        } catch (Throwable $e) {
            // Without the marker the backfill only looks at it again.
            report($e);
        }
    }

    /** Delete a thumbnail file that no row refers to. */
    private function deleteThumbIfUnused(string $path): void
    {
        try {
            if (File::query()->where('thumb_path', $path)->exists()) {
                return;
            }

            File::thumbStorage()->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
