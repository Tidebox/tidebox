<?php

namespace App\Support;

use App\Models\File;

/**
 * The one way a clashing name is made unique: "name (2).ext".
 *
 *   a.txt          -> a (2).txt
 *   archive.tar.gz -> archive (2).tar.gz
 *   .env           -> .env (2)
 *   a (2).txt      -> a (3).txt
 */
final class UniqueName
{
    /**
     * The name itself when it is free, otherwise the first numbered variant
     * for which $taken returns false.
     *
     * @param  callable(string): bool  $taken
     */
    public static function for(string $name, callable $taken): string
    {
        if (! $taken($name)) {
            return $name;
        }

        [$stem, $extension, $number] = self::series($name);

        do {
            $candidate = self::numbered($stem, $extension, $number++);
        } while ($taken($candidate));

        return $candidate;
    }

    /** Whether $candidate is a name for() may give to something called $name when that is taken. */
    public static function isVariant(string $candidate, string $name): bool
    {
        [$stem, $extension, $first] = self::series($name);

        preg_match_all('/ \((\d{1,9})\)/', $candidate, $numbers);

        foreach ($numbers[1] as $number) {
            if ((int) $number >= $first && self::numbered($stem, $extension, (int) $number) === $candidate) {
                return true;
            }
        }

        return false;
    }

    /**
     * A name that is free among the live children of a folder (null = root).
     * One query, whatever the number of clashes.
     */
    public static function inFolder(int $userId, ?string $parentId, string $name, ?string $exceptId = null): string
    {
        [$stem] = self::split($name);

        // Every variant starts with the stem without its own "(n)" suffix.
        $prefix = preg_replace('/ \(\d{1,9}\)\z/u', '', $stem) ?? $stem;

        $siblings = File::query()
            ->where('user_id', $userId)
            ->where('parent_id', $parentId)
            ->notTrashed()
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->whereRaw("name like ? escape '\\'", [addcslashes($prefix, '%_\\').'%'])
            ->pluck('name')
            ->flip();

        return self::for($name, fn (string $candidate): bool => $siblings->has($candidate));
    }

    /**
     * Split into stem and extension (with its dot). A leading dot is part of
     * the stem, and ".tar.xx" counts as one extension.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $name): array
    {
        if (preg_match('/\A(.+?)(\.tar\.[A-Za-z0-9]{1,5})\z/us', $name, $match) === 1) {
            return [$match[1], $match[2]];
        }

        $dot = mb_strrpos($name, '.');

        if ($dot === false || $dot === 0 || $dot === mb_strlen($name) - 1) {
            return [$name, ''];
        }

        return [mb_substr($name, 0, $dot), mb_substr($name, $dot)];
    }

    /**
     * What the numbered variants of a name are made of: stem, extension and
     * the first number.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private static function series(string $name): array
    {
        [$stem, $extension] = self::split($name);

        // "a (2).txt" continues with "a (3).txt", not "a (2) (2).txt".
        if (preg_match('/\A(.+) \((\d{1,9})\)\z/us', $stem, $match) === 1 && (int) $match[2] >= 2) {
            return [$match[1], $extension, (int) $match[2] + 1];
        }

        return [$stem, $extension, 2];
    }

    /** "stem (n)ext", with the stem shortened when the result would be too long. */
    private static function numbered(string $stem, string $extension, int $number): string
    {
        $suffix = " ({$number})".$extension;
        $room = max(1, FileName::MAX_LENGTH - mb_strlen($suffix));

        return rtrim(mb_substr($stem, 0, $room)).$suffix;
    }
}
