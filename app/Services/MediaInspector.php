<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Reads what a photo or video says about itself: dimensions, orientation,
 * camera and lens, exposure, position, duration and codec, and works out
 * its media_kind (docs/photo-metadata.md). Images are read with ext-exif
 * and getimagesize() plus a look at the first bytes (XMP markers,
 * animation chunks); videos, and images PHP cannot size (HEIC), with
 * ffprobe (tidebox.ffprobe).
 *
 * Never throws: whatever cannot be read is null. The result has the
 * columns of media_metadata (without file_id, source_path and places).
 */
class MediaInspector
{
    private const FFPROBE_TIMEOUT = 15;

    /** Bytes read from the start of a file to look for XMP and animation markers. */
    private const HEAD_BYTES = 262144;

    /** Camera raw formats by extension (the mime type of a raw file is often generic). */
    public const RAW_EXTENSIONS = [
        'cr2', 'cr3', 'crw', 'nef', 'nrw', 'arw', 'srf', 'sr2', 'dng', 'orf', 'rw2', 'raf',
        'pef', 'srw', '3fr', 'erf', 'kdc', 'mos', 'mrw', 'x3f', 'rwl', 'iiq', 'raw',
    ];

    /** Screen sizes (short side x long side) of common phones, tablets and monitors. */
    private const SCREEN_SIZES = [
        '640x1136', '750x1334', '1080x1920', '1242x2208', '1125x2436', '828x1792', '1242x2688',
        '1170x2532', '1284x2778', '1179x2556', '1290x2796', '1206x2622', '1320x2868', '1080x2340',
        '720x1280', '720x1440', '720x1520', '720x1560', '720x1600', '720x1612', '1080x2160', '1080x2220',
        '1080x2244', '1080x2246', '1080x2248', '1080x2256', '1080x2280', '1080x2310', '1080x2316',
        '1080x2376', '1080x2400', '1080x2408', '1080x2412', '1080x2436', '1080x2460', '1440x2560',
        '1440x2880', '1440x2960', '1440x3040', '1440x3088', '1440x3120', '1440x3168', '1440x3200',
        '1536x2048', '1668x2224', '1668x2388', '1640x2360', '1488x2266', '2048x2732', '1620x2160',
        '1600x2560', '1200x1920', '800x1280', '1752x2800', '1848x2960',
        '720x1280', '768x1366', '900x1440', '864x1536', '900x1600', '1050x1680', '1080x1920',
        '1200x1920', '1440x2560', '1600x2560', '1800x2880', '1964x3024', '2234x3456', '2160x3840',
        '1824x2736', '1504x2256', '800x1280', '1920x3072', '1912x2940', '2224x3420', '1080x2560',
        '1440x3440', '1600x3840', '1080x1440', '1600x2400', '2000x3000', '1280x2048',
    ];

    /**
     * Everything that can be read from a file.
     *
     * @param  string  $name  the file name (screenshot and scan hints, raw extensions)
     * @param  string|null  $folder  the name of the folder it is in (a "Screenshots" folder)
     * @return array<string, mixed>
     */
    public function inspect(string $absolutePath, ?string $mime, string $name, ?string $folder = null): array
    {
        $mime = strtolower((string) $mime);
        $info = self::blank();

        try {
            if ($absolutePath !== '' && is_file($absolutePath) && is_readable($absolutePath)) {
                if (str_starts_with($mime, 'video/')) {
                    $info = [...$info, ...$this->fromFfprobe($absolutePath, true)];
                } elseif (str_starts_with($mime, 'image/')) {
                    $raw = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::RAW_EXTENSIONS, true) || $this->isRawMime($mime);
                    $info = [...$info, ...$this->fromImage($absolutePath, $mime, $raw)];
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        $info['media_kind'] = $this->kind($info, $mime, $name, $folder);
        unset($info['_xmp'], $info['_animated'], $info['_software']);

        return $info;
    }

    /** @return array<string, mixed> */
    public static function blank(): array
    {
        return [
            'width' => null, 'height' => null, 'orientation' => null,
            'camera_make' => null, 'camera_model' => null, 'lens' => null,
            'focal_length' => null, 'aperture' => null, 'exposure_time' => null, 'iso' => null, 'flash' => null,
            'gps_lat' => null, 'gps_lng' => null, 'gps_alt' => null,
            'duration' => null, 'video_codec' => null,
            'media_kind' => 'photo',
            '_xmp' => [], '_animated' => false, '_software' => null,
        ];
    }

    /**
     * The media kind, by the rules of docs/photo-metadata.md.
     *
     * @param  array<string, mixed>  $info
     */
    public function kind(array $info, string $mime, string $name, ?string $folder): string
    {
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (in_array($extension, self::RAW_EXTENSIONS, true) || $this->isRawMime($mime)) {
            return 'raw';
        }

        if ($info['_animated'] ?? false) {
            return 'animated';
        }

        $hasCamera = ($info['camera_make'] ?? null) !== null || ($info['camera_model'] ?? null) !== null;
        $width = (int) ($info['width'] ?? 0);
        $height = (int) ($info['height'] ?? 0);
        $xmp = (array) ($info['_xmp'] ?? []);

        if (! $hasCamera) {
            $hint = '/screen[ _\-]?shot|schermata|bildschirmfoto|captura de pantalla|capture d.(é|e)cran|scherm(af)?beeld|スクリーンショット|снимок экрана/iu';

            if (preg_match($hint, $name) === 1 || ($folder !== null && preg_match($hint, $folder) === 1)) {
                return 'screenshot';
            }

            if (in_array($mime, ['image/png', 'image/webp'], true) && $this->isScreenSize($width, $height)) {
                return 'screenshot';
            }
        }

        $lens = (string) ($info['lens'] ?? '');

        if ($lens !== '' && preg_match('/\bfront\b|facetime|selfie/i', $lens) === 1) {
            return 'selfie';
        }

        $long = max($width, $height);
        $short = min($width, $height);

        if (in_array('panorama', $xmp, true) || ($short > 0 && $long >= 2000 && $long / $short >= 2.2)) {
            return 'panorama';
        }

        if (in_array('motion', $xmp, true)) {
            return 'live';
        }

        $scan = '/scan|scansion|camscanner|genius ?scan|scanbot|office ?lens|microsoft ?lens/i';

        foreach ([$name, (string) ($info['_software'] ?? ''), (string) ($info['camera_model'] ?? '')] as $text) {
            if ($text !== '' && preg_match($scan, $text) === 1) {
                return 'scan';
            }
        }

        return 'photo';
    }

    private function isRawMime(string $mime): bool
    {
        return in_array($mime, ['image/x-adobe-dng', 'image/dng', 'image/x-dcraw', 'image/x-raw'], true)
            || preg_match('#^image/x-(canon|nikon|sony|olympus|panasonic|fuji|pentax|samsung|sigma|kodak|minolta|leaf|hasselblad|phaseone|epson|leica)-#', $mime) === 1;
    }

    private function isScreenSize(int $width, int $height): bool
    {
        if ($width <= 0 || $height <= 0) {
            return false;
        }

        $key = min($width, $height).'x'.max($width, $height);

        return in_array($key, self::SCREEN_SIZES, true);
    }

    // ── Images ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function fromImage(string $path, string $mime, bool $raw): array
    {
        $info = [];

        if (str_starts_with($mime, 'image/svg')) {
            return $info;
        }

        $size = @getimagesize($path);

        if (is_array($size) && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0) {
            $info['width'] = (int) $size[0];
            $info['height'] = (int) $size[1];
        }

        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($path, null, false);

            if (is_array($exif)) {
                $info = [...$info, ...$this->fromExif($exif, isset($info['width']) && ! $raw)];
            }
        }

        $head = $this->head($path);
        $info['_xmp'] = $this->xmpHints($head);
        $info['_animated'] = $this->isAnimated($path, $head);

        // HEIC/AVIF on a PHP that cannot size them: ffprobe can.
        if (! isset($info['width'])) {
            $probe = $this->fromFfprobe($path, false);

            foreach (['width', 'height'] as $key) {
                if (($probe[$key] ?? null) !== null) {
                    $info[$key] = $probe[$key];
                }
            }
        }

        return $info;
    }

    /**
     * @param  array<string, mixed>  $exif  exif_read_data() without sections
     * @return array<string, mixed>
     */
    private function fromExif(array $exif, bool $sized): array
    {
        $info = [];

        // A raw file's first image is often a small preview: the EXIF
        // pixel dimensions describe the photo itself. Elsewhere they may
        // be stale (an editor that resized the picture), so the measured
        // size wins.
        $exifWidth = $this->int($exif['ExifImageWidth'] ?? null);
        $exifHeight = $this->int($exif['ExifImageLength'] ?? null);

        if ($exifWidth !== null && $exifHeight !== null && $exifWidth > 0 && $exifHeight > 0 && ! $sized) {
            $info['width'] = $exifWidth;
            $info['height'] = $exifHeight;
        }

        $orientation = $this->int($exif['Orientation'] ?? null);
        $info['orientation'] = $orientation !== null && $orientation >= 1 && $orientation <= 8 ? $orientation : null;

        [$make, $model] = $this->camera($this->text($exif['Make'] ?? null), $this->text($exif['Model'] ?? null));
        $info['camera_make'] = $make;
        $info['camera_model'] = $model;
        $info['lens'] = $this->clip($this->text($exif['LensModel'] ?? $exif['UndefinedTag:0xA434'] ?? null), 128);
        $info['_software'] = $this->text($exif['Software'] ?? null);

        $focal = $this->rational($exif['FocalLength'] ?? null);
        $info['focal_length'] = $focal !== null && $focal > 0 && $focal < 5000 ? round($focal, 2) : null;

        $aperture = $this->rational($exif['FNumber'] ?? null);

        if ($aperture === null && ($apex = $this->rational($exif['ApertureValue'] ?? null)) !== null && $apex < 30) {
            $aperture = 2 ** ($apex / 2);
        }

        $info['aperture'] = $aperture !== null && $aperture > 0 && $aperture < 256 ? round($aperture, 1) : null;

        $exposure = $this->rational($exif['ExposureTime'] ?? null);
        $info['exposure_time'] = $exposure !== null && $exposure > 0 && $exposure < 100000 ? $exposure : null;

        $iso = $this->int($exif['ISOSpeedRatings'] ?? $exif['PhotographicSensitivity'] ?? null);
        $info['iso'] = $iso !== null && $iso > 0 && $iso < 10000000 ? $iso : null;

        $flash = $this->int($exif['Flash'] ?? null);
        $info['flash'] = $flash === null ? null : ($flash & 1) === 1;

        $lat = $this->coordinate($exif['GPSLatitude'] ?? null, $exif['GPSLatitudeRef'] ?? null);
        $lng = $this->coordinate($exif['GPSLongitude'] ?? null, $exif['GPSLongitudeRef'] ?? null);

        if ($this->validPosition($lat, $lng)) {
            $info['gps_lat'] = round($lat, 7);
            $info['gps_lng'] = round($lng, 7);

            $alt = $this->rational($exif['GPSAltitude'] ?? null);

            if ($alt !== null && abs($alt) < 100000) {
                $ref = $exif['GPSAltitudeRef'] ?? null;
                $below = $ref === 1 || $ref === '1' || $ref === "\x01";
                $info['gps_alt'] = round($below ? -$alt : $alt, 1);
            }
        }

        return $info;
    }

    /**
     * Make and model as a person would read them: "NIKON CORPORATION" is
     * "NIKON", and the model does not repeat the make ("Canon EOS R6" made
     * by "Canon" is "EOS R6").
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function camera(?string $make, ?string $model): array
    {
        if ($make !== null) {
            $make = trim((string) preg_replace('/[\s,]+(corporation|corp\.?|co\.?,? ?ltd\.?|imaging corp\.?|optical co\.?,? ?ltd\.?|company|inc\.?|electronics)$/i', '', $make));
            $make = trim((string) preg_replace('/\s+(imaging|optical|digital solutions)$/i', '', $make));
            $make = $make === '' ? null : $make;
        }

        if ($model !== null && $make !== null) {
            $first = strtok($make, ' ');

            foreach (array_unique([$make, (string) $first]) as $prefix) {
                if ($prefix !== '' && stripos($model, $prefix.' ') === 0) {
                    $model = trim(substr($model, strlen($prefix)));

                    break;
                }
            }
        }

        return [$this->clip($make, 64), $this->clip($model === '' ? null : $model, 96)];
    }

    // ── Videos (and images ffprobe can read) ────────────────────────────

    /** @return array<string, mixed> */
    private function fromFfprobe(string $path, bool $video): array
    {
        $ffprobe = config('tidebox.ffprobe');

        if (! is_string($ffprobe) || trim($ffprobe) === '') {
            return [];
        }

        try {
            $result = Process::timeout(self::FFPROBE_TIMEOUT)->run([
                $ffprobe,
                '-v', 'error',
                '-protocol_whitelist', 'file',
                '-print_format', 'json',
                '-show_format',
                '-show_streams',
                $path,
            ]);
        } catch (Throwable) {
            return [];
        }

        if (! $result->successful()) {
            return [];
        }

        $json = json_decode($result->output(), true);

        if (! is_array($json)) {
            return [];
        }

        $streams = is_array($json['streams'] ?? null) ? $json['streams'] : [];
        $format = is_array($json['format'] ?? null) ? $json['format'] : [];
        $picture = null;

        // The largest video stream (a HEIC grid lists its tiles too).
        foreach ($streams as $stream) {
            if (! is_array($stream) || ($stream['codec_type'] ?? null) !== 'video') {
                continue;
            }

            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];

            if ($video && ($disposition['attached_pic'] ?? 0) == 1) {
                continue;
            }

            if ($picture === null || ((int) ($stream['width'] ?? 0)) * ((int) ($stream['height'] ?? 0))
                > ((int) ($picture['width'] ?? 0)) * ((int) ($picture['height'] ?? 0))) {
                $picture = $stream;
            }
        }

        $info = [];

        if ($picture !== null) {
            $width = (int) ($picture['width'] ?? 0);
            $height = (int) ($picture['height'] ?? 0);

            if ($width > 0 && $height > 0) {
                $info['width'] = $width;
                $info['height'] = $height;
            }

            if ($video) {
                $info['video_codec'] = $this->clip($this->text($picture['codec_name'] ?? null), 32);

                // A phone held upright records landscape frames and a
                // rotation; stored as the EXIF orientation that means the same.
                $rotation = $this->rotation($picture);
                $info['orientation'] = match ($rotation) {
                    90 => 6,
                    180 => 3,
                    270 => 8,
                    default => null,
                };
            }
        }

        if (! $video) {
            return $info;
        }

        $duration = is_numeric($format['duration'] ?? null) ? (float) $format['duration'] : null;

        if ($duration === null && $picture !== null && is_numeric($picture['duration'] ?? null)) {
            $duration = (float) $picture['duration'];
        }

        $info['duration'] = $duration !== null && $duration > 0 && $duration < 1e7 ? round($duration, 3) : null;

        $tags = [];

        foreach ([is_array($format['tags'] ?? null) ? $format['tags'] : [], ...array_map(
            fn ($s) => is_array($s) && is_array($s['tags'] ?? null) ? $s['tags'] : [],
            $streams,
        )] as $set) {
            foreach ($set as $key => $value) {
                $tags[strtolower((string) $key)] ??= $value;
            }
        }

        [$make, $model] = $this->camera(
            $this->text($tags['com.apple.quicktime.make'] ?? $tags['com.android.manufacturer'] ?? $tags['make'] ?? null),
            $this->text($tags['com.apple.quicktime.model'] ?? $tags['com.android.model'] ?? $tags['model'] ?? null),
        );
        $info['camera_make'] = $make;
        $info['camera_model'] = $model;

        $location = $this->text($tags['com.apple.quicktime.location.iso6709'] ?? $tags['location'] ?? $tags['location-eng'] ?? null);

        if ($location !== null && ($position = $this->iso6709($location)) !== null) {
            [$info['gps_lat'], $info['gps_lng'], $info['gps_alt']] = $position;
        }

        return $info;
    }

    /** @param array<string, mixed> $stream */
    private function rotation(array $stream): int
    {
        $rotation = null;

        if (is_numeric($stream['tags']['rotate'] ?? null)) {
            $rotation = (int) $stream['tags']['rotate'];
        }

        foreach (is_array($stream['side_data_list'] ?? null) ? $stream['side_data_list'] : [] as $side) {
            if (is_array($side) && is_numeric($side['rotation'] ?? null)) {
                // The display matrix turns the other way round.
                $rotation = -(int) $side['rotation'];
            }
        }

        return (((int) $rotation) % 360 + 360) % 360;
    }

    /**
     * "+45.4642+009.1900+120.000/" (ISO 6709, as phones write it) to
     * [lat, lng, alt].
     *
     * @return array{0: float, 1: float, 2: ?float}|null
     */
    public function iso6709(string $value): ?array
    {
        if (preg_match('/^([+\-]\d+(?:\.\d+)?)([+\-]\d+(?:\.\d+)?)([+\-]\d+(?:\.\d+)?)?/', trim($value), $m) !== 1) {
            return null;
        }

        $lat = (float) $m[1];
        $lng = (float) $m[2];

        if (! $this->validPosition($lat, $lng)) {
            return null;
        }

        $alt = isset($m[3]) && $m[3] !== '' ? round((float) $m[3], 1) : null;

        return [round($lat, 7), round($lng, 7), $alt !== null && abs($alt) < 100000 ? $alt : null];
    }

    // ── Bytes ───────────────────────────────────────────────────────────

    private function head(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        $data = (string) fread($handle, self::HEAD_BYTES);
        fclose($handle);

        return $data;
    }

    /**
     * Markers in the XMP packet: a motion photo (Google, Samsung) or a
     * panorama.
     *
     * @return list<string>
     */
    private function xmpHints(string $head): array
    {
        $hints = [];

        if (preg_match('/MotionPhoto|MicroVideo|MotionPhoto_Data/', $head) === 1) {
            $hints[] = 'motion';
        }

        if (preg_match('/UsePanoramaViewer[^>]{0,8}True|ProjectionType[^a-z]{0,8}equirectangular|PanoramaCaptured/i', $head) === 1) {
            $hints[] = 'panorama';
        }

        return $hints;
    }

    /** A GIF with more than one frame, an animated WebP or an APNG. */
    private function isAnimated(string $path, string $head): bool
    {
        if (str_starts_with($head, 'GIF8')) {
            // Every frame starts with a graphic control extension; read a
            // bounded part of the file.
            $handle = @fopen($path, 'rb');

            if ($handle === false) {
                return false;
            }

            $frames = 0;
            $carry = '';

            while (! feof($handle) && $frames < 2 && ftell($handle) < 8 * 1024 * 1024) {
                $chunk = $carry.fread($handle, 65536);
                $frames += substr_count($chunk, "\x21\xF9\x04");
                // A marker split between two reads is counted once.
                $carry = substr($chunk, -2);
                $frames -= substr_count($carry, "\x21\xF9\x04");
            }

            fclose($handle);

            return $frames >= 2;
        }

        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return substr($head, 12, 4) === 'VP8X' && (ord($head[20] ?? "\0") & 0x02) === 0x02;
        }

        if (str_starts_with($head, "\x89PNG")) {
            $idat = strpos($head, 'IDAT');
            $actl = strpos($head, 'acTL');

            return $actl !== false && ($idat === false || $actl < $idat);
        }

        return false;
    }

    // ── Values ──────────────────────────────────────────────────────────

    private function validPosition(?float $lat, ?float $lng): bool
    {
        return $lat !== null && $lng !== null && is_finite($lat) && is_finite($lng)
            && abs($lat) <= 90 && abs($lng) <= 180
            // 0,0 is what a receiver without a fix writes.
            && ! (abs($lat) < 1e-6 && abs($lng) < 1e-6);
    }

    /** Degrees, minutes, seconds (rationals) and N/S/E/W to signed degrees. */
    private function coordinate(mixed $parts, mixed $ref): ?float
    {
        if (! is_array($parts) || count($parts) < 1) {
            return null;
        }

        $values = array_values($parts);
        $degrees = $this->rational($values[0] ?? null);
        $minutes = $this->rational($values[1] ?? '0/1') ?? 0.0;
        $seconds = $this->rational($values[2] ?? '0/1') ?? 0.0;

        if ($degrees === null) {
            return null;
        }

        $value = $degrees + $minutes / 60 + $seconds / 3600;
        $ref = strtoupper(trim((string) (is_array($ref) ? ($ref[0] ?? '') : $ref)));

        return in_array($ref, ['S', 'W'], true) ? -$value : $value;
    }

    /** "1/125", "18/10", "4.25" or a number; null for 0-denominators and garbage. */
    private function rational(mixed $value): ?float
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value, " \0");

        if (preg_match('/^(-?\d+(?:\.\d+)?)\/(\d+(?:\.\d+)?)$/', $value, $m) === 1) {
            return (float) $m[2] == 0.0 ? null : (float) $m[1] / (float) $m[2];
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function int(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if (is_int($value)) {
            return $value;
        }

        $number = $this->rational($value);

        return $number === null ? null : (int) round($number);
    }

    private function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim(str_replace("\0", '', $value));

        if ($value === '' || ! mb_check_encoding($value, 'UTF-8')) {
            $value = $value === '' ? '' : (string) mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }

        $value = trim((string) preg_replace('/[\p{Cc}]+/u', ' ', $value));

        return $value === '' ? null : $value;
    }

    private function clip(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }
}
