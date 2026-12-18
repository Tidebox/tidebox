<?php

namespace App\Support;

/**
 * CHANGELOG.md (Keep a Changelog 1.1.0) read for Settings > About: the
 * releases newest first, each with its date, the optional paragraph under
 * the heading and its groups (Added, Changed, ...) of entries. Entries are
 * plain text with `code` spans left as they are; the page renders them.
 * The file ships with the app (it is not in .dockerignore).
 */
final class Changelog
{
    /** The Keep a Changelog groups, in the order the page shows them. */
    public const GROUPS = ['Added', 'Changed', 'Deprecated', 'Removed', 'Fixed', 'Security'];

    /**
     * @return list<array{version: string, date: string|null, summary: string|null, groups: list<array{type: string, entries: list<string>}>}>
     */
    public static function releases(?string $path = null): array
    {
        $text = @file_get_contents($path ?? base_path('CHANGELOG.md'));

        if ($text === false) {
            return [];
        }

        $releases = [];
        $release = null;
        $group = null;
        $entry = null;
        $summary = [];

        $closeEntry = function () use (&$release, &$group, &$entry): void {
            if ($entry !== null && $release !== null && $group !== null) {
                $release['groups'][$group][] = self::flatten($entry);
            }

            $entry = null;
        };

        $closeRelease = function () use (&$releases, &$release, &$summary, $closeEntry): void {
            $closeEntry();

            if ($release !== null) {
                $release['summary'] = $summary === [] ? null : self::flatten(implode(' ', $summary));
                $releases[] = $release;
            }

            $release = null;
            $summary = [];
        };

        foreach (preg_split('/\R/', $text) as $line) {
            if (preg_match('/^## \[([^\]]+)\](?:\s*-\s*(\d{4}-\d{2}-\d{2}))?/', $line, $m)) {
                $closeRelease();
                $release = ['version' => $m[1], 'date' => $m[2] ?? null, 'summary' => null, 'groups' => []];
                $group = null;

                continue;
            }

            if ($release === null) {
                continue;
            }

            if (preg_match('/^### (\w+)/', $line, $m)) {
                $closeEntry();
                $group = in_array($m[1], self::GROUPS, true) ? $m[1] : null;

                continue;
            }

            if (str_starts_with($line, '[')) {
                // The compare links at the bottom.
                $closeRelease();

                continue;
            }

            if (str_starts_with($line, '- ')) {
                $closeEntry();
                $entry = substr($line, 2);
            } elseif ($entry !== null && trim($line) !== '') {
                $entry .= ' '.trim($line);
            } elseif ($group === null && trim($line) !== '') {
                $summary[] = trim($line);
            } elseif (trim($line) === '') {
                $closeEntry();
            }
        }

        $closeRelease();

        return array_map(function (array $release): array {
            $groups = [];

            foreach (self::GROUPS as $type) {
                if (! empty($release['groups'][$type])) {
                    $groups[] = ['type' => strtolower($type), 'entries' => $release['groups'][$type]];
                }
            }

            $release['groups'] = $groups;

            return $release;
        }, array_values(array_filter($releases, fn (array $release): bool => $release['groups'] !== [] || $release['summary'] !== null)));
    }

    /** One line, markdown emphasis dropped, `code` spans and text kept. */
    private static function flatten(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', trim($text)) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/', '$1', $text) ?? $text;

        // [label](url) -> label
        return preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text) ?? $text;
    }
}
