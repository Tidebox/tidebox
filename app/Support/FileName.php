<?php

namespace App\Support;

use App\Exceptions\Files\InvalidFileName;
use Normalizer;

/**
 * Rules for the name of a file or folder.
 *
 * A name is one path segment: nesting is expressed with parent_id, never
 * inside the name. Names are stored in Unicode NFC so that "è" typed on
 * Linux and "è" sent decomposed by macOS are the same name.
 *
 * Characters Windows cannot represent (: ? * < > | " and a trailing dot or
 * space) are valid here on purpose.
 */
final class FileName
{
    /** Longest name, in characters (the files.name column is varchar(255)). */
    public const MAX_LENGTH = 255;

    /** Unicode NFC form of the name; invalid UTF-8 is returned untouched. */
    public static function normalize(string $name): string
    {
        if (! class_exists(Normalizer::class) || ! mb_check_encoding($name, 'UTF-8')) {
            return $name;
        }

        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $name;
    }

    /**
     * Why the name cannot be used, as a stable machine code, or null when it
     * is fine. The codes are the keys of files.name.* in the lang files.
     */
    public static function invalidReason(string $name): ?string
    {
        return match (true) {
            trim($name) === '' => 'empty',
            ! mb_check_encoding($name, 'UTF-8') => 'encoding',
            $name === '.' || $name === '..' => 'reserved',
            str_contains($name, '/') || str_contains($name, '\\') => 'separator',
            preg_match('/[\x00-\x1F\x7F]/', $name) === 1 => 'control',
            mb_strlen($name, 'UTF-8') > self::MAX_LENGTH => 'too_long',
            default => null,
        };
    }

    public static function isValid(string $name): bool
    {
        return self::invalidReason(self::normalize($name)) === null;
    }

    /**
     * The normalised name, ready to be stored.
     *
     * @throws InvalidFileName
     */
    public static function clean(string $name): string
    {
        $name = self::normalize($name);

        if ($reason = self::invalidReason($name)) {
            throw new InvalidFileName($reason);
        }

        return $name;
    }
}
