<?php

namespace App\Services\Import;

/**
 * Finds out, within one folder of a Google Photos export, which file each
 * information file is about.
 *
 * The information about "NAME.jpg" is called "NAME.jpg.json", or since the
 * end of 2024 "NAME.jpg.supplemental-metadata.json", but:
 * - the whole is cut to a length, so the end of the suffix, and then of the
 *   photo's own name, may be missing ("NAME.jpg.suppl.json", "NAM.json");
 * - the number of a second photo with the same name goes elsewhere:
 *   "NAME(1).jpg" and "NAME.jpg.supplemental-metadata(1).json";
 * - an edited copy ("NAME-edited.jpg", the word is translated) and the
 *   video of a live photo ("NAME.MP4", "NAME.MP") have none.
 *
 * In doubt a file gets none: a photo with the date and the place of another
 * one is worse than a photo without. Holds the names of one folder in
 * memory, and nothing of the information but its id. Use: add() every file,
 * match() every information file, note() all those that returned false and
 * then matchLoosely() them, settle(), then pairs() and inherited().
 */
final class SidecarMatcher
{
    private const SUFFIX = 'supplemental-metadata';

    /** From this length on a name may have been cut (at 46 characters where it was seen). */
    private const CUT = 40;

    /** Files looked at for one cut name. */
    private const CANDIDATES = 500;

    /** Longer names (in bytes) are not from such an export, which cuts them at about 50 characters. */
    private const LONGEST = 255;

    /** Still pictures, the likely ones for a live photo first. */
    private const STILLS = ['.heic', '.heif', '.jpg', '.jpeg', '.png', '.webp', '.avif', '.dng'];

    /** The moving part of a live or motion photo. */
    private const MOVING = ['.mp4', '.mov', '.mp', '.mv'];

    /** How the words for "edited" begin. One that is not here costs a copy its date, no more. */
    private const EDITED = [
        'edit', 'bearbeitet', 'modif', 'bewerkt', 'edytowan', 'redig', 'rediger', 'muokat', 'uprav', 'szerkeszt', 'düzenlen',
        'измен', 'отредакт', 'змінен', 'редактир', 'επεξεργ', '編集', '编辑', '已编辑', '已編輯', '編輯', '수정', 'แก้ไข', 'đã chỉnh', 'diedit', 'ha editado',
    ];

    /** @var array<string, int> name => file */
    private array $files = [];

    /** @var array<int, int> file => information */
    private array $pairs = [];

    /** @var array<string, string> cut name => hash of the title of the information with it, '' when there are several titles */
    private array $cut = [];

    /** @var array<string, int> "cut name\0hash of a title" => how much information has both */
    private array $titles = [];

    /** @var array<int, array{0: int, 1: int, 2: string, 3: bool}> file => information that may be its own, how likely, its name and title, whether other is as likely */
    private array $claims = [];

    /** @var list<string>|null files without information, "name without number\0number\0file", sorted */
    private ?array $free = null;

    /** Returns the file that has the name already (in another archive), which then stands for both. */
    public function add(int $file, string $name): ?int
    {
        if (strlen($name) > self::LONGEST) {
            return null;
        }

        if (isset($this->files[$name])) {
            return $this->files[$name];
        }

        $this->files[$name] = $file;

        return null;
    }

    /** Different photos have this name: nobody can say which one the information is about. */
    public function forget(string $name): void
    {
        unset($this->files[$name]);
    }

    /** Match an information file by its exact name; false when no file has it. */
    public function match(int $information, string $name): bool
    {
        [$about, $number] = self::about($name);

        return $this->pair($this->files[$number === null ? $about : self::numbered($about, $number)] ?? null, $information);
    }

    /**
     * Learn which cut names the information about different photos shares.
     * All of it, before the first matchLoosely().
     */
    public function note(string $name, ?string $title): void
    {
        $about = mb_strtolower(self::about($name)[0]);

        if (strlen($about) >= self::CUT && strlen($name) <= self::LONGEST) {
            $hash = self::hash($title);
            $this->titles[$about."\0".$hash] = ($this->titles[$about."\0".$hash] ?? 0) + 1;
            $this->cut[$about] = ($this->cut[$about] ?? $hash) === $hash ? $hash : '';
        }
    }

    /**
     * Match an information file whose name was cut, lacks the extension or
     * differs in case. $title, the photo's name before the export, decides
     * between files whose names begin alike.
     *
     * The number is part of the photo's name: with another one it is another
     * photo. Unless the information about photos with different names was
     * cut to the same name: then the numbers only tell that apart, and the
     * title alone counts.
     */
    public function matchLoosely(int $information, string $name, ?string $title): void
    {
        [$about, $number] = self::about($name);
        $about = mb_strtolower($about);
        $shared = ($this->cut[$about] ?? null) === '';

        if ($shared && ($title === null || $this->titles[$about."\0".self::hash($title)] > 1)) {
            return;
        }

        [$file, $rank] = $this->best($about, $shared ? null : $number ?? 0, $title);

        if ($file === null) {
            return;
        }

        $what = self::hash($name."\0".$title);
        $claim = $this->claims[$file] ?? null;

        if ($claim === null || $rank > $claim[1]) {
            $this->claims[$file] = [$information, $rank, $what, false];
        } elseif ($rank === $claim[1] && $what !== $claim[2]) {
            // The names of photos may have been cut to the same one too.
            $this->claims[$file][3] = true;
        }
    }

    /** Give the files what matchLoosely() found, unless two are as likely. */
    public function settle(): void
    {
        foreach ($this->claims as $file => [$information, , , $doubt]) {
            if (! $doubt) {
                $this->pair($file, $information);
            }
        }

        $this->claims = [];
    }

    private static function hash(?string $title): string
    {
        return hash('xxh64', (string) $title, true);
    }

    /**
     * The one file without information that $about, perhaps cut, is the name
     * of. Without a $number it has to be the only one whatever its number
     * is, and have none.
     *
     * @return array{0: ?int, 1: int} the file and how likely it is
     */
    private function best(string $about, ?int $number, ?string $title): array
    {
        [$best, $rank, $wrong] = [null, 0, false];

        // A short name was not cut: it may only lack the extension.
        foreach (strlen($about) >= self::CUT ? [$about] : [$about."\0", $about.'.'] as $prefix) {
            foreach ($this->freeFrom($prefix) as [$candidate, $its, $file]) {
                if ($prefix === $about.'.' && str_contains(substr($candidate, strlen($prefix)), '.')) {
                    continue;
                }

                // With 0 the title says it is about another one, which is missing.
                $points = $title === null ? 1 : self::likeness($candidate, $title);

                if ($points === 0 || $points < $rank || ($number !== null && $its !== $number)) {
                    continue;
                }

                $wrong = ($points === $rank && $file !== $best) || ($number === null && $its !== 0);
                [$best, $rank] = [$file, $points];
            }
        }

        return [$wrong ? null : $best, $rank];
    }

    /**
     * The information of the photo that a file without any was made from:
     * the moving part of a live photo and edited copies.
     *
     * @return array<int, int> file => information
     */
    public function inherited(): array
    {
        $anyCase = $inherited = [];

        foreach ($this->pairs === [] ? [] : $this->files as $name => $file) {
            $lower = mb_strtolower((string) $name);
            $anyCase[$lower] = isset($anyCase[$lower]) ? 0 : $file;
        }

        foreach ($anyCase === [] ? [] : $this->files as $name => $file) {
            if (isset($this->pairs[$file])) {
                continue;
            }

            foreach (self::originals((string) $name) as $original) {
                $made = $this->files[$original] ?? $anyCase[mb_strtolower($original)] ?? null;

                // This is the photo; when nothing is known about it, or
                // there are two, another one does not help.
                if ($made !== null) {
                    if (isset($this->pairs[$made])) {
                        $inherited[$file] = $this->pairs[$made];
                    }

                    break;
                }
            }
        }

        return $inherited;
    }

    /** @return iterable<string> the names, the most likely first, of what a file may have been made from */
    private static function originals(string $name): iterable
    {
        [$stem, $extension] = self::split($name);
        $moving = in_array(strtolower($extension), self::MOVING, true);

        if ($moving) {
            foreach (self::STILLS as $still) {
                yield $stem.$still;
                // "PXL_1.MP" next to "PXL_1.MP.jpg", and so for "PXL_1.mp4".
                yield $stem.'.mp'.$still;
            }
        }

        [$plain, $number] = self::number($stem);
        $dash = strrpos($plain, '-');

        if ($dash === false || $dash === 0 || ! self::saysEdited(mb_strtolower(substr($plain, $dash + 1)), strlen($stem) >= self::CUT)) {
            return;
        }

        $original = substr($plain, 0, $dash).($number === null ? '' : "({$number})");

        yield $original.$extension;

        foreach ($moving || in_array(strtolower($extension), self::STILLS, true) ? self::STILLS : [] as $still) {
            yield $original.$still;
        }
    }

    private static function saysEdited(string $word, bool $cut): bool
    {
        foreach (self::EDITED as $edited) {
            if (str_starts_with($word, $edited) || ($cut && str_starts_with($edited, $word))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, int> file => information */
    public function pairs(): array
    {
        return $this->pairs;
    }

    /**
     * The name of the photo in the name of an information file, perhaps
     * cut, and the number that belongs to the photo's name.
     *
     * @return array{0: string, 1: ?int}
     */
    private static function about(string $name): array
    {
        [$about, $number] = self::number((string) preg_replace('/\.json\z/i', '', $name));
        $dot = strrpos($about, '.');

        if ($dot !== false && $dot > 0 && str_starts_with(self::SUFFIX, strtolower(substr($about, $dot + 1)))) {
            $about = substr($about, 0, $dot);
        }

        return [$about, $number];
    }

    private function pair(?int $file, int $information): bool
    {
        if ($file === null || isset($this->pairs[$file])) {
            return false;
        }

        $this->pairs[$file] = $information;

        return true;
    }

    /**
     * The files without information whose name begins with $prefix.
     *
     * @return iterable<array{0: string, 1: int, 2: int}> name without its number, the number, file
     */
    private function freeFrom(string $prefix): iterable
    {
        if ($this->free === null) {
            $this->free = [];

            foreach ($this->files as $name => $file) {
                if (! isset($this->pairs[$file])) {
                    $name = mb_strtolower((string) $name);
                    [$stem, $extension] = self::split($name);
                    [$plain, $number] = self::number($stem);
                    $this->free[] = implode("\0", [$name, 0, $file]);

                    if ($number !== null) {
                        $this->free[] = implode("\0", [$plain.$extension, $number, $file]);
                    }
                }
            }

            sort($this->free, SORT_STRING);
        }

        [$low, $high] = [0, count($this->free)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            strcmp($this->free[$middle], $prefix) < 0 ? $low = $middle + 1 : $high = $middle;
        }

        for ($seen = 0; $seen < self::CANDIDATES && isset($this->free[$low]) && str_starts_with($this->free[$low], $prefix); $low++, $seen++) {
            [$name, $number, $file] = explode("\0", $this->free[$low]);

            if (! isset($this->pairs[(int) $file])) {
                yield [$name, (int) $number, (int) $file];
            }
        }
    }

    /**
     * How well a file's name is what the export made of $title (characters
     * replaced by "_", the end cut off): 0 not at all, 1 when the title has
     * no extension, 2 when the end is missing, 3 entirely.
     */
    private static function likeness(string $name, string $title): int
    {
        [$name, $title] = [self::plain($name), self::plain(mb_strtolower($title))];

        if ($name === $title) {
            return 3;
        }

        [$stem, $extension] = self::split($name);
        [$whole, $its] = self::split($title);
        $begins = static fn (string $long): bool => $stem === $long || (strlen($stem) >= self::CUT && str_starts_with($long, $stem));

        if ($extension === $its && $begins($whole)) {
            return 2;
        }

        // "a.png" is not what became of "a.jpg".
        return preg_match('/\.(?=[a-z0-9]*[a-z])[a-z0-9]{2,5}\z/', $title) !== 1 && $begins($title) ? 1 : 0;
    }

    private static function plain(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{M}\p{N}.]/u', '_', $name);
    }

    private static function numbered(string $name, int $number): string
    {
        [$stem, $extension] = self::split($name);

        return "{$stem}({$number}){$extension}";
    }

    /** @return array{0: string, 1: ?int} "NAME(1)" => "NAME", 1 */
    private static function number(string $stem): array
    {
        return preg_match('/\A(.+)\(([1-9]\d{0,5})\)\z/s', $stem, $m) === 1 ? [$m[1], (int) $m[2]] : [$stem, null];
    }

    /** @return array{0: string, 1: string} the extension with its dot */
    private static function split(string $name): array
    {
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
    }
}
