<?php

namespace App\Services\Duplicates;

use InvalidArgumentException;

/**
 * Perceptual hashes of a small greyscale picture: two pictures that look
 * the same (resized, recompressed, converted to another format) get hashes
 * a few bits apart, unrelated pictures about half the bits apart.
 *
 *  - dHash: 9x8 picture, one bit per neighbouring pair (brighter or not);
 *  - pHash: the lowest 8x8 frequencies of the 32x32 DCT against their median.
 *
 * Hashes are 64 bits written as 16 hexadecimal digits.
 */
final class PerceptualHash
{
    /** Side of the greyscale picture the hashes are computed from. */
    public const SIDE = 32;

    /** @var array<int, array<int, float>>|null cos[u][x] of the 32-point DCT */
    private static ?array $cos = null;

    /** @var array<int, int>|null bits set in each byte value */
    private static ?array $popcount = null;

    /**
     * @param  string  $pixels  SIDE x SIDE bytes, one grey level each, row by row
     * @return array{dhash: string, phash: string}
     */
    public static function fromGrey(string $pixels): array
    {
        if (strlen($pixels) !== self::SIDE * self::SIDE) {
            throw new InvalidArgumentException('Expected a '.self::SIDE.'x'.self::SIDE.' greyscale picture.');
        }

        $grid = array_chunk(array_values(unpack('C*', $pixels)), self::SIDE);

        return ['dhash' => self::dhash($grid), 'phash' => self::phash($grid)];
    }

    /** dHash of SIDE x SIDE grey bytes alone (video frames). */
    public static function dhashOf(string $pixels): string
    {
        if (strlen($pixels) !== self::SIDE * self::SIDE) {
            throw new InvalidArgumentException('Expected a '.self::SIDE.'x'.self::SIDE.' greyscale picture.');
        }

        return self::dhash(array_chunk(array_values(unpack('C*', $pixels)), self::SIDE));
    }

    /**
     * How different two SIDE x SIDE grey pictures are where they differ
     * most: each is normalised (mean 0, deviation 1, so brightness and
     * contrast do not count), then the mean absolute difference of every
     * 4x4 block is taken, and the largest one returned. The same photo
     * resized or recompressed stays well under 0.1; two photos that only
     * differ in a caption or a detail go over 0.2.
     */
    public static function blockDifference(string $a, string $b): float
    {
        $n = self::SIDE;

        if (strlen($a) !== $n * $n || strlen($b) !== $n * $n) {
            throw new InvalidArgumentException('Expected two '.$n.'x'.$n.' greyscale pictures.');
        }

        $pa = self::normalised(array_values(unpack('C*', $a)));
        $pb = self::normalised(array_values(unpack('C*', $b)));
        $block = 4;
        $max = 0.0;

        for ($by = 0; $by < $n; $by += $block) {
            for ($bx = 0; $bx < $n; $bx += $block) {
                $sum = 0.0;

                for ($y = $by; $y < $by + $block; $y++) {
                    for ($x = $bx; $x < $bx + $block; $x++) {
                        $sum += abs($pa[$y * $n + $x] - $pb[$y * $n + $x]);
                    }
                }

                $max = max($max, $sum / ($block * $block));
            }
        }

        return $max;
    }

    /**
     * @param  list<int>  $pixels
     * @return list<float>
     */
    private static function normalised(array $pixels): array
    {
        $count = count($pixels);
        $mean = array_sum($pixels) / $count;
        $variance = 0.0;

        foreach ($pixels as $value) {
            $variance += ($value - $mean) ** 2;
        }

        $deviation = sqrt($variance / $count) ?: 1.0;

        return array_map(fn (int $value): float => ($value - $mean) / $deviation, $pixels);
    }

    /** Bits that differ between two hashes (0-64). */
    public static function distance(string $a, string $b): int
    {
        $x = (string) hex2bin($a) ^ (string) hex2bin($b);
        $table = self::popcountTable();
        $bits = 0;

        for ($i = 0, $n = strlen($x); $i < $n; $i++) {
            $bits += $table[ord($x[$i])];
        }

        return $bits;
    }

    /**
     * A hash of a picture with (almost) no detail: a flat colour or a
     * plain gradient. Such pictures all look alike to the hash, so they
     * are never grouped.
     */
    public static function isFlat(string $hash): bool
    {
        $set = self::distance($hash, '0000000000000000');

        return $set <= 4 || $set >= 60;
    }

    /** @param  list<list<int>>  $grid */
    private static function dhash(array $grid): string
    {
        $small = self::resample($grid, 9, 8);
        $bits = [];

        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits[] = $small[$y][$x] < $small[$y][$x + 1];
            }
        }

        return self::hex($bits);
    }

    /** @param  list<list<int>>  $grid */
    private static function phash(array $grid): string
    {
        $cos = self::cosTable();
        $n = self::SIDE;

        // Rows first (only the 8 lowest frequencies are needed), then columns.
        $rows = [];

        for ($r = 0; $r < $n; $r++) {
            for ($u = 0; $u < 8; $u++) {
                $sum = 0.0;

                for ($x = 0; $x < $n; $x++) {
                    $sum += $grid[$r][$x] * $cos[$u][$x];
                }

                $rows[$r][$u] = $sum;
            }
        }

        $coefficients = [];

        for ($v = 0; $v < 8; $v++) {
            for ($u = 0; $u < 8; $u++) {
                $sum = 0.0;

                for ($r = 0; $r < $n; $r++) {
                    $sum += $rows[$r][$u] * $cos[$v][$r];
                }

                $coefficients[] = $sum;
            }
        }

        // The DC term (overall brightness) stays out of the median.
        $ac = array_slice($coefficients, 1);
        sort($ac);
        $median = ($ac[31] + $ac[32]) / 2;

        return self::hex(array_map(fn (float $c): bool => $c > $median, $coefficients));
    }

    /**
     * Area-average resampling of the grid to $width x $height.
     *
     * @param  list<list<int>>  $grid
     * @return list<list<float>>
     */
    private static function resample(array $grid, int $width, int $height): array
    {
        $n = self::SIDE;
        $colWeights = self::weights($n, $width);
        $rowWeights = self::weights($n, $height);
        $out = [];

        foreach ($rowWeights as $y => $rows) {
            foreach ($colWeights as $x => $cols) {
                $sum = 0.0;
                $area = 0.0;

                foreach ($rows as $r => $wr) {
                    foreach ($cols as $c => $wc) {
                        $sum += $grid[$r][$c] * $wr * $wc;
                        $area += $wr * $wc;
                    }
                }

                $out[$y][$x] = $sum / $area;
            }
        }

        return $out;
    }

    /**
     * How much of each source cell falls into each target cell.
     *
     * @return list<array<int, float>>
     */
    private static function weights(int $source, int $target): array
    {
        $step = $source / $target;
        $weights = [];

        for ($t = 0; $t < $target; $t++) {
            $start = $t * $step;
            $end = $start + $step;
            $cells = [];

            for ($s = (int) floor($start); $s < (int) ceil($end) && $s < $source; $s++) {
                $overlap = min($end, $s + 1) - max($start, $s);

                if ($overlap > 0) {
                    $cells[$s] = $overlap;
                }
            }

            $weights[] = $cells;
        }

        return $weights;
    }

    /** @param  list<bool>  $bits  64 bits, most significant first */
    private static function hex(array $bits): string
    {
        $bytes = '';

        foreach (array_chunk($bits, 8) as $byte) {
            $value = 0;

            foreach ($byte as $bit) {
                $value = ($value << 1) | ($bit ? 1 : 0);
            }

            $bytes .= chr($value);
        }

        return bin2hex($bytes);
    }

    /** @return array<int, array<int, float>> */
    private static function cosTable(): array
    {
        if (self::$cos === null) {
            $n = self::SIDE;

            for ($u = 0; $u < 8; $u++) {
                for ($x = 0; $x < $n; $x++) {
                    self::$cos[$u][$x] = cos((2 * $x + 1) * $u * M_PI / (2 * $n));
                }
            }
        }

        return self::$cos;
    }

    /** @return array<int, int> */
    private static function popcountTable(): array
    {
        if (self::$popcount === null) {
            for ($i = 0; $i < 256; $i++) {
                self::$popcount[$i] = substr_count(decbin($i), '1');
            }
        }

        return self::$popcount;
    }
}
