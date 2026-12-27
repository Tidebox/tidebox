<?php

namespace App\Support;

/**
 * Names that somebody else chose, for a terminal or a line of a log: what
 * is not text is written out. An escape sequence in the name of a file
 * could clear the screen or change what was printed before, and marks that
 * cannot be seen, or turn the direction of the text, show it as another.
 */
final class TerminalText
{
    public static function safe(string $text): string
    {
        $text = addcslashes(mb_scrub($text, 'UTF-8'), "\0..\37\177");

        return (string) preg_replace_callback(
            // Those that join letters or emoji (U+200C, U+200D) belong to names.
            '/(?![\x{200C}\x{200D}])[\x{80}-\x{9F}\p{Cf}\p{Zl}\p{Zp}]/u',
            static fn (array $match): string => sprintf('\u{%04X}', mb_ord($match[0], 'UTF-8')),
            $text,
        );
    }
}
