<?php

namespace App\Services\Import;

use App\Models\Import;
use App\Services\FileTree;
use App\Services\TreeImporter;
use App\Support\FileName;
use App\Support\UniqueName;

/**
 * Where an entry of an archive goes below the folder of its import, and
 * what is left out: what each source puts around the person's own files,
 * and the leftovers of operating systems.
 */
final class ArchiveLayout
{
    /** Folders that only mean something to the program that made the archive. */
    private const NOISE = ['__MACOSX'];

    /** Bytes of a path, as on most systems. */
    private const PATH_MAX = 4096;

    /**
     * The path of an entry below the import's folder, every part of it a
     * valid name; null for what is left out, "" for the import's folder itself.
     *
     * @throws ArchiveException unsafe_path or too_deep
     */
    public static function place(string $source, string $raw, int $above = 0): ?string
    {
        // An absolute path, or one with a drive, means the same without.
        $raw = (string) preg_replace('#\A[A-Za-z]:(?=/)#', '', $raw);
        $parts = [];

        foreach (explode('/', $raw) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                throw new ArchiveException(ArchiveException::UNSAFE, 'The path leads out of the archive.');
            }

            if (in_array($part, self::NOISE, true) || TreeImporter::isExcluded($part, $raw)) {
                return null;
            }

            $parts[] = self::name($part);
        }

        if ($source === Import::GOOGLE) {
            // Everything is in a folder "Takeout", next to a page that lists it.
            if (($parts[0] ?? null) === 'Takeout') {
                array_shift($parts);
            }

            if ($parts === ['archive_browser.html']) {
                return null;
            }
        }

        if ($parts === []) {
            return '';
        }

        if (count($parts) + $above > FileTree::MAX_PATH_SEGMENTS) {
            throw new ArchiveException(ArchiveException::TOO_DEEP, 'Too many folders inside one another.');
        }

        $path = implode('/', $parts);

        if (strlen($path) > self::PATH_MAX) {
            throw new ArchiveException(ArchiveException::TOO_DEEP, 'The path is too long.');
        }

        return $path;
    }

    /**
     * Whether a photo at this place belongs to a photo library, where the
     * same picture is wanted once. In a folder of documents every file has
     * its place, whatever else holds the same content. $archive is the name
     * of the archive.
     */
    public static function isLibrary(string $source, string $path, string $archive): bool
    {
        return match ($source) {
            Import::GOOGLE => ! str_starts_with($path, 'Drive/'),
            Import::ICLOUD => ! ICloudPhotos::isDrive($path, $archive),
            default => true,
        };
    }

    /**
     * The service that made archives with these names, when they say so.
     * Imported as any other ZIP they would lose their dates and albums.
     *
     * @param  iterable<string>  $names
     */
    public static function madeBy(iterable $names): ?string
    {
        foreach ($names as $name) {
            if (preg_match('/\Atakeout-\d{8}T\d{6}Z/i', $name) === 1) {
                return Import::GOOGLE;
            }

            // "iCloud Photos Part 1 of 3.zip", in the language of the account.
            if (stripos($name, 'icloud') !== false) {
                return Import::ICLOUD;
            }
        }

        return null;
    }

    /**
     * Archives by the export they are parts of, which its date in their
     * names tells ("takeout-20240131T101112Z-001.zip"); all as one when that
     * is missing somewhere.
     *
     * @param  iterable<int, string>  $names  by id
     * @return list<list<int>>
     */
    public static function exports(iterable $names): array
    {
        $exports = $all = [];

        foreach ($names as $id => $name) {
            $all[] = $id;
            $exports[preg_match('/\Atakeout-\d{8}T\d{6}Z/i', $name, $m) === 1 ? strtolower($m[0]) : ''][] = $id;
        }

        return isset($exports['']) ? [$all] : array_values($exports);
    }

    /**
     * The parts that seem to be missing from a set of archives, by the
     * numbers in their names ("takeout-...-003.zip", "Part 2 of 5.zip";
     * in those of iCloud the words are translated).
     *
     * @param  iterable<string>  $names
     * @return list<string>
     */
    public static function missingParts(iterable $names): array
    {
        $sets = [];

        foreach ($names as $name) {
            if (preg_match('/\A(takeout-.*-)(\d{3})\.zip\z/iu', $name, $m) === 1) {
                $sets[str_replace('%', '%%', $m[1]).'%03d.zip'][(int) $m[2]] = null;
            } elseif (preg_match('/\A(.*\bpart )(\d+)( of )(\d+)(.*)\z/iu', $name, $m) === 1
                || (preg_match('/\A(?=.*icloud)(.*?[ _-])(\d{1,3})([ _-]\p{L}+[ _-])(\d{1,3})(\D*)\z/iu', $name, $m) === 1 && (int) $m[2] <= (int) $m[4])) {
                $sets[str_replace('%', '%%', $m[1]).'%d'.str_replace('%', '%%', $m[3].$m[4].$m[5])][(int) $m[2]] = (int) $m[4];
            }
        }

        $missing = [];

        foreach ($sets as $pattern => $numbers) {
            // The highest number seen, or the one the name promises.
            $last = min(1000, max([...array_keys($numbers), ...array_filter($numbers)]));

            for ($number = 1; $number <= $last; $number++) {
                if (! array_key_exists($number, $numbers)) {
                    $missing[] = sprintf($pattern, $number);
                }
            }
        }

        return $missing;
    }

    /** The name a file with this one in an archive gets; null when it can have none. */
    public static function cleanName(string $raw): ?string
    {
        try {
            return self::name($raw);
        } catch (ArchiveException) {
            return null;
        }
    }

    /** A valid name made of what the archive says, as close to it as possible. */
    private static function name(string $raw): string
    {
        $name = TreeImporter::sanitizeName($raw);

        if (mb_strlen($name) > FileName::MAX_LENGTH) {
            [$stem, $extension] = UniqueName::split($name);
            $extension = mb_substr($extension, 0, 32);
            $name = rtrim(mb_substr($stem, 0, FileName::MAX_LENGTH - mb_strlen($extension))).$extension;
        }

        if (! FileName::isValid($name)) {
            throw new ArchiveException(ArchiveException::UNSAFE, 'The name cannot be used.');
        }

        return $name;
    }
}
