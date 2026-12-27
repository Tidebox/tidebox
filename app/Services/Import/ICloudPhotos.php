<?php

namespace App\Services\Import;

use Generator;

/**
 * The lists in an export of iCloud Photos (privacy.apple.com): CSV files
 * with what Apple knows about the photos next to them ("Photo Details.csv",
 * "Photo Details-1.csv"), with the names of the photos in an album
 * ("Albums/Holiday.csv"), and with those of the memories it makes by itself.
 *
 * Nobody documents the format, and people who describe theirs do not say
 * everything. So a list is told by its columns, and only where they are the
 * same for albums and memories by the folder it is in. What is not
 * understood is kept as the file it is.
 */
final class ICloudPhotos
{
    /** Larger ones are kept as files: at 200 bytes a photo this is 300,000 of them. */
    private const LIST_MAX = 64 * 1024 * 1024;

    /** What is known about the photos in the same folder. */
    public const DETAILS = 'details';

    /** The photos of an album. */
    public const ALBUM = 'album';

    /** Those of a memory. */
    public const MEMORY = 'memory';

    /** What "archived" is instead of true when nobody can tell whether the photo is hidden. */
    public const MAYBE = 'maybe';

    /** Where the photos go, by year, when the archive has no folder that names the service. */
    private const FOLDER = 'iCloud Photos';

    /** The longest row there is, in bytes: a small archive can hold one of many MB, and all of it in one cell or in millions. */
    private const ROW_MAX = 256 * 1024;

    /** Columns by their names, in small letters and without anything else. */
    private const COLUMNS = [
        'imgname' => 'name', 'imagename' => 'name', 'images' => 'name',
        'favorite' => 'favourite', 'favourite' => 'favourite',
        'hidden' => 'archived',
        'deleted' => 'trashed',
        'originalcreationdate' => 'taken',
    ];

    /** Others that are known, and of no use here. */
    private const OTHER_COLUMNS = ['filechecksum', 'viewcount', 'importdate', ''];

    /** How the names of the folder of the albums begin. */
    private const ALBUMS = '/\A(?:albums?|alben|albun[is]|albumy|albumit|albumok|albüm\p{L}*|álbum(?:es|s)?|álbuns|альбом\p{L}*|アルバム|相簿|相册|앨범)\z/iu';

    private const MEMORIES = '/\A(?:memories|ricordi|rückblicke|erinnerungen|souvenirs|recuerdos|herinneringen|memórias)\z/iu';

    private const TRASH = [
        'recently deleted', 'eliminati di recente', 'zuletzt gelöscht', 'supprimés récemment', 'récemment supprimés', 'suppressions récentes',
        'eliminado recientemente', 'eliminados recientemente', 'eliminado', 'recent verwijderd', 'onlangs verwijderd', 'apagados recentemente', 'apagados', 'excluídos recentemente',
    ];

    private const YES = ['yes', 'true', '1', 'sì', 'si', 'sí', 'oui', 'ja', 'sim', 'tak', 'ano', 'igen', 'evet', 'да', 'так', 'はい', '是', '예'];

    private const NO = ['no', 'false', '0', '', 'non', 'nein', 'nee', 'não', 'nej', 'nei', 'nie', 'ne', 'nem', 'hayır', 'нет', 'ні', 'いいえ', '否', '아니요'];

    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    public static function mayBeList(string $name, int $size): bool
    {
        return $size > 0 && preg_match('/\.csv\z/i', $name) === 1;
    }

    public static function isTooLong(int $size): bool
    {
        return $size > self::LIST_MAX;
    }

    /** Whether the file has to be a list with details: something is missing when it cannot be read as one. */
    public static function isNamedDetails(string $name): bool
    {
        return preg_match('/\Aphoto[ _-]?details/i', $name) === 1;
    }

    /** Whether this is of iCloud Drive, where every file has its place, and not of the photos. */
    public static function isDrive(string $path, string $archive = ''): bool
    {
        return preg_grep('/\Aicloud[ _-]*drive(?![\p{L}\d])/iu', [$path, $archive]) !== [];
    }

    /**
     * The path without what says which part of the export it is from:
     * "iCloud Photos Part 1 of 5/Photos/x" and "iCloud Photos Part 2 of
     * 5/Photos/y" were in one folder.
     */
    public static function merged(string $path): string
    {
        $parts = explode('/', $path, 2);

        if (preg_match('/\A(.*icloud.*?)[ _-]+(?:(?:part|parte|partie|teil|deel|del|część|часть)[ _-]+)?\d+[ _-]+\p{L}+[ _-]+\d+\z/iu', $parts[0], $m) === 1) {
            $parts[0] = $m[1];
        }

        return implode('/', $parts);
    }

    /** The folder of all photos ("iCloud Photos", however it is translated) for one at this path. */
    public static function root(string $path): string
    {
        $first = str_contains($path, '/') ? explode('/', self::merged($path), 2)[0] : '';

        return stripos($first, 'icloud') === false ? self::FOLDER : $first;
    }

    /** Whether the folder is the one of what was deleted, where its name is known. */
    public static function isTrash(string $path): bool
    {
        return array_intersect(explode('/', mb_strtolower($path)), self::TRASH) !== [];
    }

    /** What the names of a photo in a list and in the archive have in common: capital letters may differ. */
    public static function key(string $name): string
    {
        return sha1(mb_strtolower($name));
    }

    /**
     * What a CSV file is, from the folder it is in and its first line, and
     * how to read the rest of it with rows(); null when it is no such list.
     * "width" is the number of columns; "more" says that nobody knows one
     * of them, "rest" where the rows begin.
     *
     * @param  resource  $stream
     * @return array{type: string, delimiter: string, columns: array<string, int>, width: int, more: bool, rest: int}|null
     */
    public static function open($stream, string $path): ?array
    {
        $folders = array_slice(explode('/', $path), 0, -1);
        rewind($stream);
        $first = (string) fread($stream, 1024);
        $start = str_starts_with($first, "\xEF\xBB\xBF") ? 3 : 0;

        // Names in another encoding would match nothing.
        if (str_contains($first, "\0")) {
            return null;
        }

        foreach ([',', ';', "\t"] as $delimiter) {
            [$columns, $more, $titles, $rest] = [[], false, [], $start];

            try {
                foreach (self::records($stream, $delimiter, $start) as $rest => $titles) {
                    break;
                }
            } catch (ArchiveException) {
                return null;
            }

            foreach ($titles as $index => $title) {
                $title = (string) preg_replace('/[^\p{L}\d]/u', '', mb_strtolower(mb_scrub((string) $title)));
                $column = self::COLUMNS[$title] ?? null;

                if ($column !== null) {
                    $columns[$column] ??= $index;
                } else {
                    $more = $more || ! in_array($title, self::OTHER_COLUMNS, true);
                }
            }

            if (isset($columns['name'])) {
                $type = match (true) {
                    preg_grep(self::MEMORIES, $folders) !== [] => self::MEMORY,
                    count($columns) > 1 => self::DETAILS,
                    preg_grep(self::ALBUMS, $folders) !== [] => self::ALBUM,
                    default => null,
                };

                return $type === null ? null : ['type' => $type, 'delimiter' => $delimiter, 'columns' => $columns, 'width' => count($titles), 'more' => $more, 'rest' => $rest];
            }
        }

        return null;
    }

    /**
     * The rows of a list that open() has read the first line of: the name
     * of the photo and what is known about it (taken: seconds since 1970;
     * favourite, archived for "hidden", trashed: only when they are true;
     * archived may be MAYBE). "unclear" says that there is something in it
     * nobody can read.
     *
     * @param  resource  $stream
     * @param  array{type: string, delimiter: string, columns: array<string, int>, width: int, more: bool, rest: int}  $list
     * @return Generator<int, array{name: string, facts: array<string, int|true|string>, unclear: bool}|null> by the place after the row; null for one without a name
     *
     * @throws ArchiveException when a row is longer than any
     */
    public static function rows($stream, array $list): Generator
    {
        foreach (self::records($stream, $list['delimiter'], $list['rest']) as $at => $cells) {
            [$name, $taken, $flags, $unclear] = self::row($cells, $list['columns'], count($cells) - $list['width']);

            if ($name === null) {
                yield $at => null;

                continue;
            }

            $facts = $taken === null ? [] : ['taken' => $taken];

            foreach ($flags as $flag => $is) {
                if ($is !== false) {
                    $facts[$flag] = $is;
                }
            }

            yield $at => ['name' => $name, 'facts' => $facts, 'unclear' => $unclear];
        }
    }

    /**
     * The records of a CSV file from a place in it on, each with the place
     * after it. fgetcsv() would read one of any length into memory, so it is
     * only given a piece of the file at a time.
     *
     * @param  resource  $stream
     * @return Generator<int, list<string|null>>
     *
     * @throws ArchiveException
     */
    private static function records($stream, string $delimiter, int $from): Generator
    {
        $size = (int) fstat($stream)['size'];

        while ($from < $size) {
            fseek($stream, $from);
            $piece = fopen('php://memory', 'w+b');
            $length = (int) stream_copy_to_stream($stream, $piece, self::ROW_MAX);
            $last = $from + $length >= $size;
            $read = 0;
            rewind($piece);

            while (($cells = fgetcsv($piece, null, $delimiter, '"', '')) !== false) {
                $end = (int) ftell($piece);

                if ($end >= $length && ! $last) {
                    // It may go on after the piece: again, from its beginning.
                    break;
                }

                $read = $end;

                yield $from + $end => $cells;
            }

            fclose($piece);

            if ($last) {
                return;
            }

            if ($read === 0) {
                throw new ArchiveException(ArchiveException::TOO_MANY, 'A row is longer than any list has.');
            }

            $from += $read;
        }
    }

    /**
     * One row. The date has a comma: without quotes it is in two cells or
     * more, and what comes after it that much further on. Where the date
     * cannot be read that is found out from the flags.
     *
     * @param  list<string|null>  $cells
     * @param  array<string, int>  $columns
     * @param  int  $extra  cells more than there are titles
     * @return array{0: ?string, 1: ?int, 2: array<string, bool|string>, 3: bool} name, date, flags, whether it is unclear
     */
    private static function row(array $cells, array $columns, int $extra): array
    {
        $at = $columns['taken'] ?? PHP_INT_MAX;
        $written = trim((string) ($cells[$at] ?? ''));
        $taken = self::time($written);
        $shifts = [0];

        if ($taken === null && $written !== '' && ! str_contains($written, ',')) {
            $shifts = range(0, min(3, max(0, $extra)));

            for ($shift = 1; $taken === null && $shift <= max(1, end($shifts)); $shift++) {
                $taken = self::time(implode(',', array_slice($cells, $at, $shift + 1)));
                $shifts = $taken === null ? $shifts : [$shift];
            }
        }

        $cell = static fn (string $column, int $shift): string => isset($columns[$column])
            ? trim((string) ($cells[$columns[$column] + ($columns[$column] > $at ? $shift : 0)] ?? '')) : '';
        $read = [];

        foreach ($shifts as $shift) {
            foreach (['favourite', 'archived', 'trashed'] as $flag) {
                $said = mb_strtolower($cell($flag, $shift));
                $read[$shift][$flag] = in_array($said, self::YES, true) ? true : (in_array($said, self::NO, true) ? false : null);
            }
        }

        $read = array_filter($read, static fn (array $flags): bool => ! in_array(null, $flags, true)) ?: $read;
        $flags = [];
        $unclear = $written !== '' && $taken === null;

        foreach (['favourite', 'archived', 'trashed'] as $flag) {
            $said = array_column($read, $flag);
            $sure = count(array_keys($said, $said[0], true)) === count($said) && $said[0] !== null;
            $flags[$flag] = $sure ? $said[0] : ($flag === 'archived' ? self::MAYBE : false);
            $unclear = $unclear || ! $sure;
        }

        return [self::name($cell('name', array_key_last($read))), $taken, $flags, $unclear];
    }

    /**
     * Names a photo without information may have been made from, in small
     * letters: that of the picture for the video of a live photo, of the
     * edited photo for "IMG_1_Original.HEIC", of the original for
     * "IMG_E1.JPG".
     *
     * @return list<string>
     */
    public static function madeFrom(string $name): array
    {
        [$stem, $extension] = self::split($name);
        $moving = in_array($extension, ['.mov', '.mp4'], true);
        $stills = ['.heic', '.heif', '.jpg', '.jpeg', '.png', '.dng'];
        $names = [];

        foreach ([
            $moving ? $stem : null,
            preg_match('/\A(.+?)[ _-]original\z/u', $stem, $m) === 1 ? $m[1] : null,
            preg_match('/\Aimg_e(\d+)\z/', $stem, $m) === 1 ? 'img_'.$m[1] : null,
        ] as $of) {
            foreach ($of === null ? [] : [$extension, ...$stills] as $its) {
                $names[] = $of.$its;
            }
        }

        return array_values(array_diff(array_unique($names), [mb_strtolower($name)]));
    }

    /** The name several photos had before they were numbered ("IMG_1.JPG" for "IMG_1-2.JPG" and "IMG_1 (2).JPG"), or null. */
    public static function withoutNumber(string $name): ?string
    {
        return preg_match('/\A(.+?)(?:-\d{1,4}| ?\(\d{1,4}\))(\.[^.]*)?\z/u', $name, $m) === 1 ? $m[1].($m[2] ?? '') : null;
    }

    /** @return array{0: string, 1: string} in small letters */
    private static function split(string $name): array
    {
        $name = mb_strtolower($name);
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
    }

    /** The name as the files of an archive have it. */
    private static function name(string $raw): ?string
    {
        $raw = trim($raw);
        $slash = strrpos($raw, '/');

        return $raw === '' ? null : ArchiveLayout::cleanName($slash === false ? $raw : substr($raw, $slash + 1));
    }

    /**
     * Seconds since 1970 for a date like "Sunday August 13,2023 4:01 PM
     * GMT"; also for a few that are as clear. Null for any other: it is
     * better not to know a date than to have a wrong one (is 3/4/2023 in
     * March or in April?).
     */
    private static function time(string $text): ?int
    {
        $text = trim((string) preg_replace('/[\s\x{A0}\x{2009}\x{202F}]+/u', ' ', $text));
        $clock = '(?:,? at|,)? ?(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)? ?([AP]M)?(?: ?(?:GMT|UTC|Z|[+-]00:?00))?';

        if (preg_match('/\A(?:\p{L}+,? )?(\p{L}+)\.? (\d{1,2}),? ?(\d{4})'.$clock.'\z/iu', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[3], self::month($m[1]), (int) $m[2]];
        } elseif (preg_match('/\A(?:\p{L}+,? )?(\d{1,2})\.? (\p{L}+)\.?,? ?(\d{4})'.$clock.'\z/iu', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[3], self::month($m[2]), (int) $m[1]];
        } elseif (preg_match('/\A(\d{4})-(\d{2})-(\d{2})[T ]'.$clock.'\z/iu', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        [$hour, $minute, $second, $half] = [(int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), strtoupper($m[7] ?? '')];

        // Year 1 is how "not known" is written, too.
        if ($month === null || $year < 1800 || ! checkdate($month, $day, $year) || $minute > 59 || $second > 59 || ($half === '' ? $hour > 23 : $hour < 1 || $hour > 12)) {
            return null;
        }

        if ($half !== '') {
            $hour = $hour % 12 + ($half === 'PM' ? 12 : 0);
        }

        return GooglePhotos::plausible((int) gmmktime($hour, $minute, $second, $month, $day, $year));
    }

    /** By its English name, or the first three letters of it at least. */
    private static function month(string $name): ?int
    {
        foreach (strlen($name) < 3 ? [] : self::MONTHS as $index => $month) {
            if (str_starts_with($month, strtolower($name))) {
                return $index + 1;
            }
        }

        return null;
    }
}
