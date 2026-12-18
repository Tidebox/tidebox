<?php

namespace App\Services\Duplicates;

use App\Models\File;
use App\Models\FileQuality;
use App\Services\BlobStore;
use App\Services\ThumbnailGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Measures how good a photo looks, without the optional ML service: how
 * sharp it is and how well it is exposed. Duplicates uses the result to
 * suggest the copy to keep and the best shot of a burst.
 *
 * The picture measured is the 2048 px preview when the photo has one, the
 * original when it is a small JPEG, PNG or WebP (no preview is made for
 * those), else the 480 px thumbnail. ffmpeg (locked down as for the
 * thumbnails, at the lowest priority) fits it in SIDE x SIDE px, turns
 * it grey and draws its Laplacian next to it; PHP then only counts pixel
 * values (count_chars), never loops over pixels:
 *
 *  - sharpness: the variance of the Laplacian in each block of a GRID x
 *    GRID grid, averaged over the sharpest quarter of the blocks, so a
 *    portrait with a soft background still counts as sharp and a shaken
 *    shot does not;
 *  - exposure: mean luminance, the share of pixels crushed to black or
 *    blown to white, and the contrast (luminance deviation).
 *
 * The score (0..100) weighs sharpness at 65 % and exposure at 35 %. It is
 * best at comparing shots of the same scene; across different scenes it
 * is only a hint (a foggy landscape has less detail than a street).
 */
class PhotoQuality
{
    /**
     * Every picture is fitted in a SIDE x SIDE box before it is measured,
     * smaller ones enlarged: a copy with fewer pixels then shows its lack of
     * detail instead of looking sharper for being small.
     */
    public const SIDE = 1024;

    /** The picture is cut in GRID x GRID blocks for the sharpness. */
    private const GRID = 8;

    /** Laplacian variance at or under which a photo has no detail (score 0). */
    private const SOFT = 15.0;

    /** Laplacian variance at or over which a photo is fully sharp (score 1). */
    private const SHARP = 1000.0;

    /** Under this sharpness a photo is called blurry. */
    public const BLURRY = 25.0;

    /** Grey values at or under this are crushed blacks, at or over 255 - this blown whites. */
    private const CLIP = 6;

    /** Bias the Laplacian is drawn around (0..255 grey). */
    private const BIAS = 128;

    /** Originals of these types at or under RENDITION_MIN_BYTES are measured directly. */
    private const DIRECT_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly BlobStore $blobs,
        private readonly ThumbnailGenerator $thumbnails,
    ) {}

    /**
     * Live photos whose quality is missing or stale and that have a
     * thumbnail (made together with the preview).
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
            ->whereNotNull('files.thumb_path')
            ->where('files.mime_type', 'like', 'image/%')
            ->whereNotExists(fn (QueryBuilder $q) => $q
                ->selectRaw('1')
                ->from('file_quality')
                ->whereColumn('file_quality.file_id', 'files.id')
                ->whereColumn('file_quality.source_path', 'files.disk_path')
                ->when($retryFailed, fn (QueryBuilder $q) => $q->whereNull('file_quality.error')));
    }

    /** Whether the measure can run at all (it needs ffmpeg). */
    public function available(): bool
    {
        return $this->thumbnails->binary('ffmpeg') !== null;
    }

    /**
     * Measures and stores the quality of a photo. Never throws for a photo
     * that cannot be read: the row then carries the error, and the photo
     * is not tried again until its content changes.
     */
    public function compute(File $file): ?FileQuality
    {
        if ($file->disk_path === null || ! str_starts_with(strtolower((string) $file->mime_type), 'image/')) {
            return null;
        }

        $values = ['source' => null, 'sharpness' => null, 'brightness' => null, 'dark' => null, 'bright' => null, 'contrast' => null, 'score' => null, 'error' => null];

        try {
            $values = [...$values, ...$this->measure($file)];
        } catch (Throwable $e) {
            $values['error'] = Str::limit($e->getMessage(), 250);
        }

        return FileQuality::query()->updateOrCreate(
            ['file_id' => $file->id],
            [
                ...$values,
                'user_id' => $file->user_id,
                'source_path' => $file->disk_path,
                'computed_at' => now(),
            ],
        );
    }

    /**
     * Labels for what is wrong with a photo, for the page: blurry, dark,
     * bright. Empty for a good photo or one not measured.
     *
     * @return list<string>
     */
    public static function flags(?object $row): array
    {
        if ($row === null || $row->score === null) {
            return [];
        }

        $flags = [];

        if ((float) $row->sharpness < self::BLURRY) {
            $flags[] = 'blurry';
        }

        if ((float) $row->brightness < 0.18 || (float) $row->dark > 0.3) {
            $flags[] = 'dark';
        } elseif ((float) $row->brightness > 0.85 || (float) $row->bright > 0.3) {
            $flags[] = 'bright';
        }

        return $flags;
    }

    /** Sharpness 0..1 on the scale the score uses. */
    public static function sharpnessScore(float $sharpness): float
    {
        if ($sharpness <= self::SOFT) {
            return 0.0;
        }

        return min(1.0, log10($sharpness / self::SOFT) / log10(self::SHARP / self::SOFT));
    }

    /** Exposure 0..1: 1 for a well exposed photo. */
    public static function exposureScore(float $brightness, float $dark, float $bright, float $contrast): float
    {
        $clamp = fn (float $v): float => max(0.0, min(1.0, $v));

        $score = 1.0
            - 0.6 * $clamp((abs($brightness - 0.5) - 0.2) / 0.3)
            - 0.5 * $clamp(($dark - 0.02) / 0.25)
            - 0.5 * $clamp(($bright - 0.02) / 0.25)
            - ($contrast < 0.08 ? 0.2 : 0.0);

        return $clamp($score);
    }

    // ── Measuring ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function measure(File $file): array
    {
        [$path, $source, $temporary] = $this->picture($file);

        try {
            [$width, $height, $grey, $laplacian] = $this->frames($path);
        } finally {
            if ($temporary) {
                @unlink($path);
            }
        }

        $pixels = $width * $height;
        [$mean, $variance, $histogram] = $this->stats($grey, 0);

        $dark = 0;
        $bright = 0;

        foreach ($histogram as $value => $count) {
            if ($value <= self::CLIP) {
                $dark += $count;
            } elseif ($value >= 255 - self::CLIP) {
                $bright += $count;
            }
        }

        $sharpness = $this->sharpness($laplacian, $width, $height);
        $brightness = $mean / 255;
        $darkShare = $dark / $pixels;
        $brightShare = $bright / $pixels;
        $contrast = sqrt(max(0.0, $variance)) / 128;

        $score = 0.65 * self::sharpnessScore($sharpness)
            + 0.35 * self::exposureScore($brightness, $darkShare, $brightShare, $contrast);

        return [
            'source' => $source,
            'sharpness' => round($sharpness, 2),
            'brightness' => round($brightness, 4),
            'dark' => round($darkShare, 4),
            'bright' => round($brightShare, 4),
            'contrast' => round($contrast, 4),
            'score' => (int) round(100 * $score),
        ];
    }

    /**
     * The variance of the Laplacian, block by block, averaged over the
     * sharpest quarter of the blocks.
     */
    private function sharpness(string $laplacian, int $width, int $height): float
    {
        $bw = intdiv($width, self::GRID);
        $bh = intdiv($height, self::GRID);

        if ($bw < 4 || $bh < 4) {
            return $this->stats($laplacian, self::BIAS)[1];
        }

        $blocks = [];

        for ($by = 0; $by < self::GRID; $by++) {
            for ($bx = 0; $bx < self::GRID; $bx++) {
                $block = '';

                for ($y = $by * $bh, $end = ($by + 1) * $bh; $y < $end; $y++) {
                    $block .= substr($laplacian, $y * $width + $bx * $bw, $bw);
                }

                $blocks[] = $this->stats($block, self::BIAS)[1];
            }
        }

        rsort($blocks);
        $top = array_slice($blocks, 0, max(1, intdiv(count($blocks), 4)));

        return array_sum($top) / count($top);
    }

    /**
     * Mean and variance of the bytes of $data, each read as value - $bias.
     *
     * @return array{0: float, 1: float, 2: array<int, int>}
     */
    private function stats(string $data, int $bias): array
    {
        $histogram = count_chars($data, 1);
        $n = strlen($data);

        if ($n === 0) {
            return [0.0, 0.0, []];
        }

        $sum = 0;
        $squares = 0;

        foreach ($histogram as $value => $count) {
            $x = $value - $bias;
            $sum += $x * $count;
            $squares += $x * $x * $count;
        }

        $mean = $sum / $n;

        return [$mean, $squares / $n - $mean * $mean, $histogram];
    }

    /**
     * The picture to measure: [local path, source, whether it is a scratch
     * copy to delete].
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function picture(File $file): array
    {
        $thumbs = File::thumbStorage();
        $rendition = $this->thumbnails->existingRendition($file);

        if ($rendition !== null) {
            return [$this->scratch((string) $thumbs->get($rendition)), 'preview', true];
        }

        $mime = strtolower((string) $file->mime_type);

        if (in_array($mime, self::DIRECT_MIMES, true) && (int) $file->size <= ThumbnailGenerator::RENDITION_MIN_BYTES) {
            if ($this->blobs->isLocal()) {
                $path = $this->blobs->absolutePath((string) $file->disk_path);
                clearstatcache(true, $path);

                if (is_file($path) && is_readable($path)) {
                    return [$path, 'original', false];
                }
            } else {
                $bytes = File::storage()->get((string) $file->disk_path);

                if (is_string($bytes) && $bytes !== '') {
                    return [$this->scratch($bytes), 'original', true];
                }
            }
        }

        $thumb = (string) $file->thumb_path;

        if ($thumb === '' || ! $thumbs->exists($thumb)) {
            throw new RuntimeException('No picture to measure yet.');
        }

        return [$this->scratch((string) $thumbs->get($thumb)), 'thumb', true];
    }

    private function scratch(string $bytes): string
    {
        $tmp = $this->blobs->tmpFile('quality');
        file_put_contents($tmp, $bytes);

        return $tmp;
    }

    /**
     * The grey picture and its Laplacian, one above the other, read back as
     * a PGM: [width, height, grey bytes, Laplacian bytes].
     *
     * @return array{0: int, 1: int, 2: string, 3: string}
     */
    private function frames(string $path): array
    {
        $ffmpeg = $this->thumbnails->binary('ffmpeg');

        if ($ffmpeg === null) {
            throw new RuntimeException('ffmpeg is not installed.');
        }

        $side = self::SIDE;
        $bias = self::BIAS;
        $filter = "[0:v:0]scale={$side}:{$side}:force_original_aspect_ratio=decrease:flags=area,"
            .'format=gray,split[grey][edges];'
            ."[edges]convolution=0m='0 1 0 1 -4 1 0 1 0':0rdiv=1:0bias={$bias}[laplacian];"
            .'[grey][laplacian]vstack';

        $output = $this->run([
            $ffmpeg, '-nostdin', '-hide_banner', '-v', 'error',
            '-protocol_whitelist', 'file',
            '-format_whitelist', implode(',', ThumbnailGenerator::IMAGE_FORMATS),
            '-i', 'file:'.$path,
            '-frames:v', '1',
            '-filter_complex', $filter,
            '-an', '-sn', '-dn',
            '-f', 'image2pipe',
            '-c:v', 'pgm',
            'pipe:1',
        ]);

        if (! preg_match('/\AP5\s+(\d+)\s+(\d+)\s+255\s/', $output, $header)) {
            throw new RuntimeException('ffmpeg returned no picture.');
        }

        $width = (int) $header[1];
        $height = intdiv((int) $header[2], 2);
        $data = substr($output, strlen($header[0]));

        if ($width < 8 || $height < 8 || strlen($data) !== 2 * $width * $height) {
            throw new RuntimeException('ffmpeg returned a picture of the wrong size.');
        }

        return [$width, $height, substr($data, 0, $width * $height), substr($data, $width * $height)];
    }

    /**
     * Runs ffmpeg at the lowest priority and returns what it wrote.
     *
     * @param  list<string>  $command
     */
    private function run(array $command): string
    {
        $timeout = max(5, (int) config('tidebox.thumbnails.timeout', 60));

        try {
            $result = Process::timeout($timeout)->run([...$this->nicePrefix(), ...$command]);
        } catch (ProcessTimedOutException) {
            throw new RuntimeException("ffmpeg took longer than {$timeout} s.");
        }

        if (! $result->successful()) {
            throw new RuntimeException('ffmpeg exited with code '.$result->exitCode().': '.Str::limit(trim($result->errorOutput()), 200));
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
}
