<?php

namespace App\Services\Duplicates;

use App\Models\File;
use App\Models\FileFingerprint;
use App\Services\BlobStore;
use App\Services\ThumbnailGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Normalizer;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use ZipArchive;

/**
 * Computes the fingerprints (App\Models\FileFingerprint) the duplicate
 * finder groups files by, besides their SHA-256:
 *
 *  - photos: perceptual hashes of the thumbnail, so they wait for it;
 *  - videos: the dHash of five frames at 10-90 % of the video, so they wait
 *    for the media inspection that reads the length;
 *  - PDF and DOCX: the SHA-256 of their text, lower case, accents and
 *    punctuation folded, so the same text saved twice matches.
 *
 * Every converter runs as for the thumbnails: ffmpeg locked down to local
 * files and a list of demuxers, at the lowest priority, with a timeout.
 * A file that cannot be read still gets a row (with the error), so it is
 * not tried again until its content changes.
 */
class Fingerprinter
{
    /** Where the video frames are taken, as fractions of its length. */
    public const VIDEO_POINTS = [0.1, 0.3, 0.5, 0.7, 0.9];

    /** Below this many characters a text is too short to identify a document. */
    public const MIN_TEXT = 200;

    /** pdftotext reads at most this many pages. */
    private const PDF_PAGES = 100;

    /** Most bytes of a DOCX body read. */
    private const DOCX_MAX_BYTES = 20 * 1024 * 1024;

    public const PDF_MIMES = ['application/pdf', 'application/x-pdf'];

    public const DOCX_MIMES = ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'];

    public function __construct(
        private BlobStore $blobs,
        private ThumbnailGenerator $thumbnails,
    ) {}

    /** The kind of fingerprint a file gets, or null when it gets none. */
    public static function kindOf(File $file): ?string
    {
        $mime = strtolower((string) $file->mime_type);

        return match (true) {
            str_starts_with($mime, 'image/') => FileFingerprint::KIND_IMAGE,
            str_starts_with($mime, 'video/') => FileFingerprint::KIND_VIDEO,
            in_array($mime, [...self::PDF_MIMES, ...self::DOCX_MIMES], true) => FileFingerprint::KIND_DOCUMENT,
            default => null,
        };
    }

    /**
     * Live files whose fingerprint is missing or stale, and ready for one:
     * photos with a thumbnail, videos with a known length, PDF and DOCX.
     *
     * @return Builder<File>
     */
    public function pendingQuery(?int $userId = null, bool $retryFailed = false): Builder
    {
        return File::query()
            ->when($userId !== null, fn (Builder $q) => $q->where('files.user_id', $userId))
            ->where('files.type', 'file')
            ->notTrashed()
            ->whereNotNull('files.disk_path')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('files.mime_type', 'like', 'image/%')->whereNotNull('files.thumb_path'))
                ->orWhere(fn (Builder $q) => $q
                    ->where('files.mime_type', 'like', 'video/%')
                    ->whereHas('mediaMeta', fn (Builder $m) => $m->where('duration', '>', 0)))
                ->orWhereIn('files.mime_type', [...self::PDF_MIMES, ...self::DOCX_MIMES]))
            ->whereNotExists(fn (QueryBuilder $q) => $q
                ->selectRaw('1')
                ->from('file_fingerprints')
                ->whereColumn('file_fingerprints.file_id', 'files.id')
                ->whereColumn('file_fingerprints.source_path', 'files.disk_path')
                ->when($retryFailed, fn (QueryBuilder $q) => $q->whereNull('file_fingerprints.error')));
    }

    /** Whether the tools some fingerprints need are installed. */
    public function available(string $kind): bool
    {
        return match ($kind) {
            FileFingerprint::KIND_IMAGE, FileFingerprint::KIND_VIDEO => $this->thumbnails->binary('ffmpeg') !== null,
            FileFingerprint::KIND_DOCUMENT => true,
            default => false,
        };
    }

    /**
     * Computes and stores the fingerprint of a file. Never throws for a
     * file that cannot be read: the row then carries the error.
     */
    public function compute(File $file): ?FileFingerprint
    {
        $kind = self::kindOf($file);

        if ($kind === null || $file->disk_path === null) {
            return null;
        }

        $values = ['dhash' => null, 'phash' => null, 'pixels' => null, 'frames' => null, 'duration' => null, 'text_hash' => null, 'text_length' => null, 'error' => null];

        try {
            $values = [...$values, ...match ($kind) {
                FileFingerprint::KIND_IMAGE => $this->image($file),
                FileFingerprint::KIND_VIDEO => $this->video($file),
                default => $this->document($file),
            }];
        } catch (Throwable $e) {
            $values['error'] = Str::limit($e->getMessage(), 250);
        }

        return FileFingerprint::query()->updateOrCreate(
            ['file_id' => $file->id],
            [
                ...$values,
                'user_id' => $file->user_id,
                'kind' => $kind,
                'source_path' => $file->disk_path,
                'computed_at' => now(),
            ],
        );
    }

    // ── Photos ───────────────────────────────────────────────────────────────

    /** @return array{dhash: string, phash: string, pixels: string} */
    private function image(File $file): array
    {
        $thumb = (string) $file->thumb_path;

        if ($thumb === '') {
            throw new RuntimeException('No thumbnail yet.');
        }

        $disk = File::thumbStorage();

        if (! $disk->exists($thumb)) {
            throw new RuntimeException('The thumbnail is missing.');
        }

        $tmp = $this->blobs->tmpFile('fingerprint');

        try {
            file_put_contents($tmp, (string) $disk->get($thumb));

            $grey = $this->greyFrame($tmp, ThumbnailGenerator::IMAGE_FORMATS);

            return [...PerceptualHash::fromGrey($grey), 'pixels' => base64_encode($grey)];
        } finally {
            @unlink($tmp);
        }
    }

    // ── Videos ───────────────────────────────────────────────────────────────

    /** @return array{frames: list<string|null>, duration: float} */
    private function video(File $file): array
    {
        $duration = (float) ($file->mediaMeta()->value('duration') ?? 0);

        if ($duration <= 0) {
            throw new RuntimeException('The length of the video is not known yet.');
        }

        return $this->withSource($file, function (string $source) use ($duration): array {
            $frames = [];

            foreach (self::VIDEO_POINTS as $point) {
                try {
                    $frames[] = PerceptualHash::dhashOf(
                        $this->greyFrame($source, ThumbnailGenerator::VIDEO_FORMATS, $duration * $point)
                    );
                } catch (Throwable) {
                    $frames[] = null;
                }
            }

            if (count(array_filter($frames)) < 3) {
                throw new RuntimeException('Too few frames could be read.');
            }

            return ['frames' => $frames, 'duration' => $duration];
        });
    }

    // ── Documents ────────────────────────────────────────────────────────────

    /** @return array{text_hash: string|null, text_length: int} */
    private function document(File $file): array
    {
        $mime = strtolower((string) $file->mime_type);

        $text = $this->withSource($file, fn (string $source): string => in_array($mime, self::PDF_MIMES, true)
            ? $this->pdfText($source)
            : $this->docxText($source));

        $normal = self::normaliseText($text);
        $length = mb_strlen($normal);

        return [
            'text_hash' => $length >= self::MIN_TEXT ? hash('sha256', $normal) : null,
            'text_length' => $length,
        ];
    }

    /** Lower case, accents and punctuation folded, single spaces. */
    public static function normaliseText(string $text): string
    {
        if (class_exists(Normalizer::class)) {
            $text = (string) Normalizer::normalize($text, Normalizer::FORM_KD);
            $text = (string) preg_replace('/\p{Mn}+/u', '', $text);
        }

        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim($text);
    }

    private function pdfText(string $source): string
    {
        $binary = $this->thumbnails->binary('pdftotext');

        if ($binary === null) {
            throw new RuntimeException('pdftotext is not installed.');
        }

        return $this->run([$binary, '-q', '-enc', 'UTF-8', '-l', (string) self::PDF_PAGES, $source, '-']);
    }

    private function docxText(string $source): string
    {
        $zip = new ZipArchive;

        if ($zip->open($source, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The document cannot be opened.');
        }

        try {
            $stat = $zip->statName('word/document.xml');

            if ($stat === false) {
                throw new RuntimeException('The document has no text part.');
            }

            if ((int) $stat['size'] > self::DOCX_MAX_BYTES) {
                throw new RuntimeException('The document is too large to read.');
            }

            $xml = (string) $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }

        // Paragraph and line ends become spaces, then the tags go.
        $xml = (string) preg_replace('#</w:p>|<w:br\b[^>]*/>|<w:tab\b[^>]*/>#', ' ', $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    // ── Tools ────────────────────────────────────────────────────────────────

    /**
     * One frame of the input, SIDE x SIDE grey bytes.
     *
     * @param  list<string>  $formats  demuxers ffmpeg may use
     */
    private function greyFrame(string $source, array $formats, ?float $seek = null): string
    {
        $ffmpeg = $this->thumbnails->binary('ffmpeg');

        if ($ffmpeg === null) {
            throw new RuntimeException('ffmpeg is not installed.');
        }

        $side = PerceptualHash::SIDE;
        $args = [$ffmpeg, '-nostdin', '-hide_banner', '-v', 'error', '-protocol_whitelist', 'file', '-format_whitelist', implode(',', $formats)];

        if ($seek !== null && $seek > 0) {
            array_push($args, '-ss', sprintf('%.3F', $seek));
        }

        $pixels = $this->run([
            ...$args,
            '-i', 'file:'.$source,
            '-map', '0:v:0',
            '-frames:v', '1',
            '-vf', "scale={$side}:{$side}:flags=area,format=gray",
            '-an', '-sn', '-dn',
            '-f', 'rawvideo',
            '-pix_fmt', 'gray',
            'pipe:1',
        ]);

        if (strlen($pixels) !== $side * $side) {
            throw new RuntimeException('ffmpeg returned no frame.');
        }

        return $pixels;
    }

    /**
     * Runs a converter at the lowest priority and returns what it wrote.
     *
     * @param  list<string>  $command
     */
    private function run(array $command): string
    {
        $timeout = max(5, (int) config('tidebox.thumbnails.timeout', 60));

        try {
            $result = Process::timeout($timeout)->run([...$this->nicePrefix(), ...$command]);
        } catch (ProcessTimedOutException) {
            throw new RuntimeException("The converter took longer than {$timeout} s.");
        }

        if (! $result->successful()) {
            throw new RuntimeException('The converter exited with code '.$result->exitCode().': '.Str::limit(trim($result->errorOutput()), 200));
        }

        return $result->output();
    }

    /** @return list<string> */
    private function nicePrefix(): array
    {
        $nice = (int) config('tidebox.thumbnails.nice', 19);

        if ($nice <= 0) {
            return [];
        }

        $binary = (new ExecutableFinder)->find('nice', null, ['/usr/bin', '/bin']);

        return $binary === null ? [] : [$binary, '-n', (string) min(19, $nice)];
    }

    /**
     * Runs $callback with a local path to the file's content: the blob
     * itself on a local store, else a temporary copy (up to
     * ThumbnailGenerator::REMOTE_COPY_MAX).
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    private function withSource(File $file, callable $callback): mixed
    {
        $diskPath = (string) $file->disk_path;

        if ($this->blobs->isLocal()) {
            $path = $this->blobs->absolutePath($diskPath);
            clearstatcache(true, $path);

            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('The content is missing from the blob store.');
            }

            return $callback($path);
        }

        $disk = File::storage();

        if ((int) $disk->size($diskPath) > ThumbnailGenerator::REMOTE_COPY_MAX) {
            throw new RuntimeException('The content is too large to copy from a remote blob store.');
        }

        $tmp = $this->blobs->tmpFile('fingerprint');

        try {
            $in = $disk->readStream($diskPath);
            $out = @fopen($tmp, 'wb');

            if (! is_resource($in) || $out === false) {
                throw new RuntimeException('The content could not be read.');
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
}
