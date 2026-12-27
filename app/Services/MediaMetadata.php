<?php

namespace App\Services;

use App\Models\File;
use App\Models\MediaFacts;
use App\Support\FileKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Capture dates of photos and videos.
 *
 * Invariant kept by App\Listeners\SetTakenAt and tidebox:media-scan:
 * files.taken_at is set exactly for gallery media (type 'file', mime type
 * image/* or video/*). Its value is the date written in the content's
 * metadata when it can be read, else the one another service gave with the
 * file (media_facts, written by an import), else the content's modification
 * time, else the row's creation time (or now). A service's date more than a
 * day away from the content's wins: somebody corrected it there.
 *
 * Images are read with ext-exif (JPEG and TIFF-based formats, raw camera
 * files included); other image formats (PNG, WebP, HEIC on this PHP) have
 * no readable date and fall back to the modification time. Videos are read
 * with ffprobe (tidebox.ffprobe, null disables it).
 *
 * Reading never throws: a missing tool, an unreadable or corrupt file or a
 * nonsense date all mean "no date" (null).
 */
class MediaMetadata
{
    /** Longest an ffprobe run may take, in seconds. */
    private const FFPROBE_TIMEOUT = 10;

    /** Earliest accepted date: older values are camera defaults or zero epochs (1904, 1970). */
    private const EARLIEST = '1971-01-01 00:00:00';

    /**
     * EXIF tags in order of preference: when the picture was taken, when it
     * was digitised (scans), when the file was last written by the camera
     * or an editor. Each comes with its EXIF 2.31 offset tag; PHP builds
     * that do not know the offset tags name them UndefinedTag:0x90xx.
     */
    private const EXIF_DATES = [
        'DateTimeOriginal' => ['OffsetTimeOriginal', 'UndefinedTag:0x9011'],
        'DateTimeDigitized' => ['OffsetTimeDigitized', 'UndefinedTag:0x9012'],
        'DateTime' => ['OffsetTime', 'UndefinedTag:0x9010'],
    ];

    /**
     * Video tags in order of preference. Apple's creationdate carries the
     * local offset of the phone and survives edits; creation_time is UTC by
     * the QuickTime/MP4 specification.
     */
    private const VIDEO_TAGS = [
        'com.apple.quicktime.creationdate',
        'creation_time',
    ];

    public function __construct(private readonly BlobStore $blobs) {}

    /**
     * Whether a row is gallery media, the rows that carry a capture date:
     * files whose stored mime type is in the image or video family of
     * App\Support\FileKind. The extension is not looked at, so the rule
     * agrees with File::scopeMedia.
     */
    public static function isMedia(?string $type, ?string $mime): bool
    {
        if ($type !== 'file' || $mime === null || $mime === '') {
            return false;
        }

        $mime = strtolower($mime);

        foreach (self::mimePrefixes() as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mime families of gallery media ("image/", "video/").
     *
     * @return list<string>
     */
    public static function mimePrefixes(): array
    {
        return array_values(array_unique([
            ...FileKind::MAP['image']['mime_prefixes'],
            ...FileKind::MAP['video']['mime_prefixes'],
        ]));
    }

    /**
     * The value files.taken_at must hold for this row, by the invariant
     * above: null for anything that is not gallery media.
     */
    public function captureDate(File $file): ?CarbonImmutable
    {
        if (! self::isMedia($file->type, $file->mime_type)) {
            return null;
        }

        return $this->knownDate($file, $file->exists ? MediaFacts::of($file) : null) ?? $this->fallbackDate($file);
    }

    /** The date of a stored file by its content and by what came with it, or null. */
    public function knownDate(File $file, ?MediaFacts $facts): ?CarbonImmutable
    {
        return self::preferred($this->takenAtOfFile($file), $facts?->taken_at, $facts?->isAbout($file->disk_path) ?? true);
    }

    /**
     * Which of two dates a photo has: the one in its content, unless there
     * is none or the service it came from has one more than a day away. (Up
     * to a day may be the time zone, which most cameras do not write.) Of
     * other content than the one it came with ($same false) the service
     * only fills the gap.
     */
    public static function preferred(?CarbonInterface $inside, ?CarbonInterface $given, bool $same = true): ?CarbonImmutable
    {
        $date = $inside === null || ($same && $given !== null && abs($given->getTimestamp() - $inside->getTimestamp()) > 86400)
            ? $given ?? $inside
            : $inside;

        return $date === null ? null : CarbonImmutable::instance($date)->utc();
    }

    /**
     * The date read from the content of a stored file, or null when it has
     * none, its blob is missing, or the blob store is not on this machine.
     */
    public function takenAtOfFile(File $file): ?CarbonImmutable
    {
        $path = $file->disk_path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            if (! $this->blobs->isLocal()) {
                return null;
            }

            $absolute = $this->blobs->absolutePath($path);
        } catch (Throwable) {
            return null;
        }

        return $this->takenAt($absolute, $file->mime_type);
    }

    /**
     * When the content was last modified, else when the row was created,
     * else now: the date of media whose content says nothing.
     */
    public function fallbackDate(File $file): CarbonImmutable
    {
        $date = $file->modified_at ?? $file->created_at;

        return $date instanceof CarbonInterface
            ? CarbonImmutable::instance($date)->utc()
            : CarbonImmutable::now('UTC');
    }

    /**
     * The capture date (UTC) written in a media file, or null.
     */
    public function takenAt(string $absolutePath, ?string $mime): ?CarbonImmutable
    {
        try {
            if ($absolutePath === '' || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
                return null;
            }

            $mime = strtolower((string) $mime);

            if (str_starts_with($mime, 'image/')) {
                return $this->fromExif($absolutePath, $mime);
            }

            if (str_starts_with($mime, 'video/')) {
                return $this->fromFfprobe($absolutePath);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * Parse a date as cameras and containers write it and return it in UTC
     * when it is plausible: "2019:07:14 15:30:00" (EXIF),
     * "2019-07-14T13:30:00.000000Z" (ffprobe), "2019-07-14T15:30:00+0200"
     * (Apple). A value without an offset is wall-clock time in $zone, or in
     * $offset ("+02:00") when the file recorded one.
     */
    public function parseDate(string $value, ?string $offset = null, ?string $zone = null): ?CarbonImmutable
    {
        $value = trim(str_replace("\0", '', $value));

        $pattern = '/^(\d{4})[:\-\/.](\d{1,2})[:\-\/.](\d{1,2})(?:[T ]+(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?(?:[.,]\d+)?)?\s*(Z|[+\-]\d{2}(?::?\d{2})?)?$/i';

        if (! preg_match($pattern, $value, $m)) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $hour = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
        $minute = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 0;
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $timezone = $this->timezone($m[7] ?? null)
            ?? $this->timezone($offset)
            ?? $this->mediaTimezone($zone);

        try {
            $date = CarbonImmutable::create($year, $month, $day, $hour, $minute, $second, $timezone);
        } catch (Throwable) {
            return null;
        }

        if (! $date instanceof CarbonImmutable) {
            return null;
        }

        $date = $date->utc();

        if ($date->lt(CarbonImmutable::parse(self::EARLIEST, 'UTC')) || $date->gt(CarbonImmutable::now('UTC')->addDay())) {
            return null;
        }

        return $date;
    }

    private function fromExif(string $path, string $mime): ?CarbonImmutable
    {
        // SVG is text and never carries EXIF.
        if (str_starts_with($mime, 'image/svg') || ! function_exists('exif_read_data')) {
            return null;
        }

        // exif_read_data warns on anything it cannot parse (unsupported
        // formats included); a warning is just "no date" here.
        $data = @exif_read_data($path, null, false);

        if (! is_array($data)) {
            return null;
        }

        foreach (self::EXIF_DATES as $tag => $offsetTags) {
            $value = $this->firstString($data[$tag] ?? null);

            if ($value === null) {
                continue;
            }

            $offset = null;

            foreach ($offsetTags as $offsetTag) {
                $offset = $this->firstString($data[$offsetTag] ?? null);

                if ($offset !== null) {
                    break;
                }
            }

            $date = $this->parseDate($value, $offset);

            if ($date !== null) {
                return $date;
            }
        }

        return null;
    }

    private function fromFfprobe(string $path): ?CarbonImmutable
    {
        $ffprobe = config('tidebox.ffprobe');

        if (! is_string($ffprobe) || trim($ffprobe) === '') {
            return null;
        }

        try {
            $result = Process::timeout(self::FFPROBE_TIMEOUT)->run([
                $ffprobe,
                '-v', 'error',
                // Read the file itself only: a crafted container must not
                // make ffprobe open URLs or other files.
                '-protocol_whitelist', 'file',
                '-print_format', 'json',
                '-show_entries', 'format_tags:stream_tags',
                $path,
            ]);
        } catch (Throwable) {
            // Missing binary, timeout, or the process could not start.
            return null;
        }

        if (! $result->successful()) {
            return null;
        }

        $json = json_decode($result->output(), true);

        if (! is_array($json)) {
            return null;
        }

        $formatTags = $this->lowerKeys($json['format']['tags'] ?? null);
        $streamTags = array_map(
            fn ($stream) => $this->lowerKeys(is_array($stream) ? ($stream['tags'] ?? null) : null),
            is_array($json['streams'] ?? null) ? $json['streams'] : [],
        );

        foreach (self::VIDEO_TAGS as $tag) {
            foreach ([$formatTags, ...$streamTags] as $tags) {
                $value = $this->firstString($tags[$tag] ?? null);

                if ($value === null) {
                    continue;
                }

                $date = $this->parseDate($value);

                if ($date !== null) {
                    return $date;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function lowerKeys(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $lowered = [];

        foreach ($tags as $key => $value) {
            $lowered[strtolower((string) $key)] ??= $value;
        }

        return $lowered;
    }

    /** A non-empty string, or the first one of a list (a tag repeated in several IFDs). */
    private function firstString(mixed $value): ?string
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item) && trim($item, " \0") !== '') {
                    return $item;
                }
            }

            return null;
        }

        return is_string($value) && trim($value, " \0") !== '' ? $value : null;
    }

    /** A DateTimeZone for "Z", "+02:00", "+0200" or "+02", else null. */
    private function timezone(?string $offset): ?DateTimeZone
    {
        $offset = trim((string) $offset, " \0");

        if ($offset === '') {
            return null;
        }

        if (strtoupper($offset) === 'Z') {
            return new DateTimeZone('UTC');
        }

        if (! preg_match('/^([+\-])(\d{2}):?(\d{2})?$/', $offset, $m)) {
            return null;
        }

        $hours = (int) $m[2];
        $minutes = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 0;

        if ($hours > 14 || $minutes > 59) {
            return null;
        }

        try {
            return new DateTimeZone(sprintf('%s%02d:%02d', $m[1], $hours, $minutes));
        } catch (Throwable) {
            return null;
        }
    }

    /** tidebox.media_timezone, or UTC when it is missing or not a valid zone. */
    private function mediaTimezone(?string $zone = null): DateTimeZone
    {
        $zone ??= config('tidebox.media_timezone');

        try {
            return new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}
