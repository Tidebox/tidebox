<?php

namespace App\Services\Duplicates;

/**
 * Suggests which copy of a duplicate group to keep, and says why.
 *
 * In order: a copy visitors reach through a public link (trashing it would
 * break the link), a starred copy, the highest resolution (photos and
 * videos), the original over a copy from a messaging app or one named
 * "Copy of ...", the better measured quality (PhotoQuality: sharpness and
 * exposure), the one with camera details, with a position, the largest
 * file (least compressed), the oldest.
 *
 * Shots (similar shots, bursts) are different pictures of one scene, so
 * there the measured quality comes right after shared and starred: the
 * sharpest, best exposed shot is the one to keep. Scores are compared in
 * steps of QUALITY_STEP points, so noise in the measure decides nothing.
 *
 * Reasons are codes the page translates: the suggested copy gets what
 * sets it apart from the others, every other copy what it lacks.
 */
class KeepAdvisor
{
    /** Names that say "I am a copy": "Copia di x", "x (1)", "x - copy". */
    private const COPY_NAME = '/^(copia di|copy of|kopie von|copie de)\s|\((copia|copy|\d{1,3})\)(\.[^.]+)?$|[\s_-](copia|copy)(\s*\d*)?(\.[^.]+)?$/iu';

    /** Folders and names of messaging apps, which re-encode what they get. */
    private const MESSAGING = '/whatsapp|telegram|signal|messenger|wechat|viber|^(img|vid)-\d{8}-wa\d+/iu';

    /** Quality scores closer than this many points count as equal. */
    private const QUALITY_STEP = 4;

    /** A shot this much sharper than every other one is "the sharpest". */
    private const SHARPER = 1.25;

    /** A copy this much less sharp than the one kept is "less sharp". */
    private const LESS_SHARP = 0.7;

    /**
     * @param  list<array<string, mixed>>  $members  with id, name, parent_path, size, width, height,
     *                                               has_location, has_camera, is_starred, shared, time,
     *                                               quality (null or score, sharpness, flags)
     * @param  bool  $shots  different shots of one scene rather than copies of one picture
     * @return array{keep: string|null, reasons: list<string>, notes: array<string, list<string>>}
     */
    public function advise(array $members, bool $visual, bool $shots = false): array
    {
        if ($members === []) {
            return ['keep' => null, 'reasons' => [], 'notes' => []];
        }

        $facts = array_map(fn (array $m): array => [
            'id' => (string) $m['id'],
            'shared' => (bool) ($m['shared'] ?? false),
            'starred' => (bool) ($m['is_starred'] ?? false),
            'pixels' => $visual ? (int) ($m['width'] ?? 0) * (int) ($m['height'] ?? 0) : 0,
            'messaging' => (bool) preg_match(self::MESSAGING, ($m['parent_path'] ?? '').' '.($m['name'] ?? '')) || (bool) preg_match(self::MESSAGING, (string) ($m['name'] ?? '')),
            'copy_name' => (bool) preg_match(self::COPY_NAME, (string) ($m['name'] ?? '')),
            'camera' => (bool) ($m['has_camera'] ?? false),
            'location' => (bool) ($m['has_location'] ?? false),
            'size' => (int) ($m['size'] ?? 0),
            'time' => (string) ($m['time'] ?? ''),
            'score' => $visual && isset($m['quality']['score']) ? (int) $m['quality']['score'] : null,
            'sharpness' => $visual && isset($m['quality']['sharpness']) ? (float) $m['quality']['sharpness'] : null,
            'flags' => $visual ? (array) ($m['quality']['flags'] ?? []) : [],
        ], $members);

        // Quality decides only when every copy was measured.
        $measured = $visual && array_filter($facts, fn (array $f): bool => $f['score'] === null) === [];

        $sorted = $facts;
        usort($sorted, fn (array $a, array $b): int => $this->rank($b, $measured, $shots) <=> $this->rank($a, $measured, $shots)
            ?: strcmp($a['time'], $b['time'])
            ?: strcmp($a['id'], $b['id']));

        $keep = $sorted[0];
        $others = array_values(array_filter($facts, fn (array $f): bool => $f['id'] !== $keep['id']));

        return [
            'keep' => $keep['id'],
            'reasons' => $this->reasons($keep, $others, $visual, $measured, $shots),
            'notes' => $this->notes($keep, $others, $visual, $measured, $shots),
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<int>
     */
    private function rank(array $f, bool $measured, bool $shots): array
    {
        $quality = $measured ? intdiv((int) $f['score'], self::QUALITY_STEP) : 0;

        if ($shots) {
            return [
                (int) $f['shared'],
                (int) $f['starred'],
                $quality,
                (int) $f['pixels'],
                (int) ! $f['messaging'],
                (int) ! $f['copy_name'],
                (int) $f['camera'],
                (int) $f['location'],
                (int) $f['size'],
            ];
        }

        return [
            (int) $f['shared'],
            (int) $f['starred'],
            (int) $f['pixels'],
            (int) ! $f['messaging'],
            (int) ! $f['copy_name'],
            $quality,
            (int) $f['camera'],
            (int) $f['location'],
            (int) $f['size'],
        ];
    }

    /**
     * @param  array<string, mixed>  $keep
     * @param  list<array<string, mixed>>  $others
     * @return list<string>
     */
    private function reasons(array $keep, array $others, bool $visual, bool $measured, bool $shots): array
    {
        $reasons = [];
        $any = fn (callable $test): bool => array_filter($others, $test) !== [];

        if ($keep['shared'] && $any(fn ($o) => ! $o['shared'])) {
            $reasons[] = 'shared';
        }

        if ($keep['starred'] && $any(fn ($o) => ! $o['starred'])) {
            $reasons[] = 'starred';
        }

        if ($visual && $keep['pixels'] > 0 && $keep['pixels'] > max(array_column($others, 'pixels'))) {
            $reasons[] = 'resolution';
        }

        if ((! $keep['messaging'] && ! $keep['copy_name']) && $any(fn ($o) => $o['messaging'] || $o['copy_name'])) {
            $reasons[] = 'original';
        }

        if ($measured) {
            $sharpest = max(array_map(fn (array $o): float => (float) $o['sharpness'], $others));

            if ((float) $keep['sharpness'] > self::SHARPER * $sharpest) {
                $reasons[] = 'sharpest';
            }

            if (! in_array('dark', $keep['flags'], true) && ! in_array('bright', $keep['flags'], true)
                && $any(fn ($o) => in_array('dark', $o['flags'], true) || in_array('bright', $o['flags'], true))) {
                $reasons[] = 'exposure';
            }

            if ($shots && ! in_array('sharpest', $reasons, true) && ! in_array('exposure', $reasons, true)
                && intdiv((int) $keep['score'], self::QUALITY_STEP) > max(array_map(fn (array $o): int => intdiv((int) $o['score'], self::QUALITY_STEP), $others))) {
                $reasons[] = 'best_quality';
            }
        }

        if ($keep['camera'] && $any(fn ($o) => ! $o['camera'])) {
            $reasons[] = 'camera';
        }

        if ($keep['location'] && $any(fn ($o) => ! $o['location'])) {
            $reasons[] = 'location';
        }

        // Only a clear difference in size says "less compressed".
        if ($visual && ! in_array('resolution', $reasons, true) && $keep['size'] > 1.1 * max(array_column($others, 'size'))) {
            $reasons[] = 'quality';
        }

        return $reasons === [] ? ['oldest'] : $reasons;
    }

    /**
     * @param  array<string, mixed>  $keep
     * @param  list<array<string, mixed>>  $others
     * @return array<string, list<string>>
     */
    private function notes(array $keep, array $others, bool $visual, bool $measured, bool $shots): array
    {
        $notes = [];

        foreach ($others as $o) {
            $list = [];

            if ($visual && $o['pixels'] > 0 && $o['pixels'] < $keep['pixels']) {
                $list[] = 'lower_resolution';
            } elseif ($visual && ! $shots && $o['pixels'] === $keep['pixels'] && $o['size'] < $keep['size'] * 0.8) {
                // Only copies of one picture can be "recompressed": shots
                // differ in size because they differ in content.
                $list[] = 'recompressed';
            }

            if ($o['messaging']) {
                $list[] = 'messaging';
            }

            if ($o['copy_name']) {
                $list[] = 'copy_name';
            }

            if ($keep['location'] && ! $o['location']) {
                $list[] = 'no_location';
            }

            if ($measured) {
                if (in_array('blurry', $o['flags'], true)) {
                    $list[] = 'blurry';
                } elseif ((float) $o['sharpness'] < self::LESS_SHARP * (float) $keep['sharpness']) {
                    $list[] = 'less_sharp';
                }

                foreach (['dark', 'bright'] as $flag) {
                    if (in_array($flag, $o['flags'], true) && ! in_array($flag, $keep['flags'], true)) {
                        $list[] = $flag;
                    }
                }
            }

            $notes[$o['id']] = $list;
        }

        return $notes;
    }
}
