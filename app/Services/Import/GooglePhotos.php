<?php

namespace App\Services\Import;

use App\Support\FileName;
use DateTimeImmutable;

/**
 * The information files of a Google Photos export (Takeout): a small JSON
 * next to each photo ("IMG_1.jpg.supplemental-metadata.json", before
 * "IMG_1.jpg.json") and one in the folder of each album.
 *
 * Nobody documents the format, names are translated and shortened, and both
 * changed over time. So what a file is, is told by what it says, never by
 * its name.
 */
final class GooglePhotos
{
    /** Larger ones hold something else, and are kept as files. */
    public const INFO_MAX = 1024 * 1024;

    public const PHOTO = 'photo';

    public const ALBUM = 'album';

    private const DESCRIPTION_MAX = 10000;

    /** Names of the folder of a year where they are known; %Y is the year. */
    private const YEAR_NAMES = [
        'photos from %Y', 'foto dal %Y', 'foto da %Y', 'foto del %Y', 'fotos von %Y', 'fotos aus %Y',
        'fotos de %Y', 'fotos del %Y', 'photos de %Y', 'photos du %Y', "foto's uit %Y", "foto's van %Y",
    ];

    public static function mayBeInformation(string $name, int $size): bool
    {
        return $size > 0 && $size <= self::INFO_MAX && preg_match('/\.json\z/i', $name) === 1;
    }

    /**
     * What an information file says, or null when it is something else.
     *
     * About a photo: title (its name before the export), taken (seconds
     * since 1970), lat, lng, alt, description, favourite, archived, trashed.
     * About an album: title. Only what is known is in the result.
     *
     * @return array<string, mixed>|null with "type", PHOTO or ALBUM
     */
    public static function read(string $json): ?array
    {
        if (str_starts_with($json, "\xEF\xBB\xBF")) {
            $json = substr($json, 3);
        }

        $data = json_decode($json, true, 32, JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_array($data) || $data === [] || array_is_list($data)) {
            return null;
        }

        if (is_array($data['photoTakenTime'] ?? null)) {
            return self::photo($data);
        }

        // Older exports wrap the information of an album.
        $album = is_array($data['albumData'] ?? null) ? $data['albumData'] : $data;

        return self::isAlbum($album) ? ['type' => self::ALBUM, ...self::known(['title' => self::title($album['title'] ?? null)])] : null;
    }

    /** What two information files about the same photo have in common, in its year and in its albums. */
    public static function key(array $facts): string
    {
        return sha1(($facts['title'] ?? '')."\n".($facts['taken'] ?? ''));
    }

    /** Whether the name is one that folders of a year (or a day, in old exports) have. */
    public static function isYear(string $name): bool
    {
        if (self::isDay($name)) {
            return true;
        }

        $pattern = self::yearPattern($name);

        return $pattern !== null && in_array(str_replace('’', "'", $pattern), self::YEAR_NAMES, true);
    }

    /** Old exports have a folder for each day. */
    public static function isDay(string $name): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}(?: #\d+)?\z/', $name) === 1;
    }

    /** "Photos from 2019" => "photos from %Y"; null without exactly one year in the name. */
    public static function yearPattern(string $name): ?string
    {
        $pattern = preg_replace('/(?<!\d)(?:18|19|20)\d{2}(?!\d)/', '%Y', mb_strtolower(trim($name)), -1, $count);

        return $count === 1 ? $pattern : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function photo(array $data): array
    {
        $place = self::place($data['geoData'] ?? null) ?? self::place($data['geoDataExif'] ?? null) ?? [];

        return ['type' => self::PHOTO, ...self::known([
            'title' => self::title($data['title'] ?? null),
            'taken' => self::time($data['photoTakenTime']),
            ...$place,
            'description' => self::text($data['description'] ?? null, self::DESCRIPTION_MAX),
            'favourite' => self::flag($data['favorited'] ?? null),
            // What is in the locked folder is hidden from the photos too.
            'archived' => self::flag($data['archived'] ?? null) ?? self::flag($data['inLockedFolder'] ?? null),
            'trashed' => self::flag($data['trashed'] ?? null),
        ])];
    }

    /** @param  array<string, mixed>  $data */
    private static function isAlbum(array $data): bool
    {
        if (! is_string($data['title'] ?? null) || isset($data['textContent']) || isset($data['listContent'])) {
            return false;
        }

        return isset($data['access']) || isset($data['enrichments']) || is_array($data['date'] ?? null)
            || array_diff(array_keys($data), ['title', 'description']) === [];
    }

    /** Seconds since 1970; null when missing or impossible. Old pictures have dates before 1970. */
    private static function time(array $time): ?int
    {
        $value = $time['timestamp'] ?? null;

        if (! is_int($value) && ! (is_string($value) && preg_match('/\A-?\d{1,12}\z/', $value) === 1)) {
            return null;
        }

        return self::plausible((int) $value);
    }

    /** The time itself when a picture can have been taken then: 0 is how "not known" is written, by Apple too. */
    public static function plausible(int $time): ?int
    {
        return $time !== 0 && $time > (new DateTimeImmutable('1800-01-01 UTC'))->getTimestamp() && $time < time() + 86400 ? $time : null;
    }

    /** @return array{lat: float, lng: float, alt: ?float}|null */
    private static function place(mixed $geo): ?array
    {
        if (! is_array($geo) || ! is_numeric($geo['latitude'] ?? null) || ! is_numeric($geo['longitude'] ?? null)) {
            return null;
        }

        [$lat, $lng] = [(float) $geo['latitude'], (float) $geo['longitude']];

        // 0, 0 is how a photo without a place is written.
        if (abs($lat) > 90 || abs($lng) > 180 || (abs($lat) < 1e-6 && abs($lng) < 1e-6)) {
            return null;
        }

        $alt = is_numeric($geo['altitude'] ?? null) ? (float) $geo['altitude'] : 0.0;

        return ['lat' => $lat, 'lng' => $lng, 'alt' => $alt !== 0.0 && abs($alt) < 100000 ? $alt : null];
    }

    private static function flag(mixed $value): ?bool
    {
        return $value === true ? true : null;
    }

    private static function title(mixed $value): ?string
    {
        $title = self::text($value, 1000);

        return $title === null ? null : FileName::normalize($title);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(str_replace("\0", '', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function known(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }
}
