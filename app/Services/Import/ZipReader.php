<?php

namespace App\Services\Import;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Throwable;

/**
 * Reads a ZIP of any size, a piece at a time.
 *
 * PHP's own ZipArchive reads the whole index into memory every time an
 * archive is opened. An import opens the same archives over and over (once
 * per step) and they can hold hundreds of thousands of entries, so this
 * reader goes through the index as a stream (entries(), from any point of
 * it) and takes an entry's bytes straight from where the index said they
 * are (extract()). It also opens archives larger than 4 GB made by programs
 * that do not write the large format properly, which ZipArchive refuses:
 *  - offsets that lost their upper half (found again by looking for the
 *    entry's own header);
 *  - a count of entries that lost its upper half (the count is not used).
 *
 * The archive comes from outside and nothing in it is trusted: every offset
 * is checked against the size of the file, no more than the size an entry
 * declares is ever written, and size and checksum must match at the end.
 * Names are only decoded here; ArchivePath makes them safe.
 */
final class ZipReader
{
    /**
     * Compressed bytes unpacked at a time. Deflate can blow up a block about
     * a thousandfold, so this bounds the memory of one step to some 16 MB.
     */
    private const PACKED_BLOCK = 16 * 1024;

    private const PLAIN_BLOCK = 1024 * 1024;

    /** End record, its longest comment and the records in front of it. */
    private const TAIL = 22 + 65535 + 20 + 56;

    private const FOUR_GIB = 0x100000000;

    /** 2108-01-01. */
    private const LAST_DATE = 4354819200;

    /** Sizes no real file has: a damaged or hostile index. */
    private const SIZE_MAX = 1 << 50;

    /** Where the index begins and ends, in this file. */
    private int $directoryStart = 0;

    private int $directoryEnd = 0;

    /** Entries the end record promises. */
    private int $declared = 0;

    /** The file begins with an entry, not with the index of an empty archive. */
    private bool $beginsWithEntry = false;

    /** Bytes in front of the archive that its offsets do not count (a self-extracting archive). */
    private int $prefix = 0;

    /** The offsets lost their upper half. */
    private bool $wrapped = false;

    /**
     * @param  resource  $handle
     */
    private function __construct(private $handle, private readonly int $size, private readonly DateTimeZone $zone) {}

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /**
     * $zone is the time zone of the dates of archives that do not name one.
     *
     * @throws ArchiveException
     */
    public static function open(string $path, ?DateTimeZone $zone = null): self
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            throw new ArchiveException(ArchiveException::MISSING, 'The archive cannot be read.');
        }

        $size = fstat($handle)['size'] ?? 0;
        $reader = new self($handle, (int) $size, $zone ?? new DateTimeZone('UTC'));
        $reader->locate();

        return $reader;
    }

    /**
     * Whether $count entries can be all of them. The end record of a small
     * archive only holds the last 16 bits of the number.
     */
    public function isComplete(int $count): bool
    {
        return $count >= $this->declared && ($count > 0 || ! $this->beginsWithEntry);
    }

    /**
     * Whether a file can be read at all, tried at a few places from $from
     * on: tells a bad spot on a disk from a disk that went away. Where the
     * file was read lately the system may still answer from memory.
     */
    public static function answers(string $path, int $from = 0): bool
    {
        $handle = @fopen($path, 'rb');
        $size = $handle === false ? 0 : (int) (fstat($handle)['size'] ?? 0);

        for ($try = 0; $try < 5 && $size > 0; $try++) {
            if (fseek($handle, random_int(min($from, $size - 1), $size - 1)) === 0 && (string) @fread($handle, 1) !== '') {
                fclose($handle);

                return true;
            }
        }

        if ($handle !== false) {
            fclose($handle);
        }

        return false;
    }

    /** Where entries() begins when nothing was read yet. */
    public function start(): int
    {
        return $this->directoryStart;
    }

    /**
     * The entries of the index from a point of it on: start(), or a key this
     * method gave. The key of each entry is where the next one begins, to be
     * kept by a caller that goes on later.
     *
     * @return Generator<int, ZipEntry>
     *
     * @throws ArchiveException
     */
    public function entries(int $from): Generator
    {
        if ($from < $this->directoryStart || $from > $this->directoryEnd) {
            throw new ArchiveException(ArchiveException::CHANGED, 'The index is not where it was.');
        }

        $at = $from;

        while ($at < $this->directoryEnd) {
            $head = $this->read($at, 46);
            $signature = substr($head, 0, 4);

            if ($signature !== "PK\x01\x02") {
                if ($signature === "PK\x05\x05" || $signature === "PK\x06\x06") {
                    // A digital signature or the end record: no more entries.
                    return;
                }

                throw new ArchiveException(ArchiveException::DAMAGED, 'The index of the archive is damaged.');
            }

            /** @var array<string, int> $f */
            $f = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr($head, 4));
            $rest = $f['name'] + $f['extra'] === 0 ? '' : $this->read($at + 46, $f['name'] + $f['extra']);
            $raw = substr($rest, 0, $f['name']);
            $extra = self::extra(substr($rest, $f['name']));
            $at += 46 + $f['name'] + $f['extra'] + $f['comment'];

            yield $at => $this->entry($f, $raw, $extra);
        }
    }

    /**
     * Write an entry's content to $out and return its SHA-256.
     *
     * $progress is called with the bytes written so far, often; what it
     * throws ends the extraction. What was written to $out by a call that
     * throws is worth nothing.
     *
     * @param  resource  $out
     * @param  (callable(int): void)|null  $progress
     *
     * @throws ArchiveException damaged, incomplete or unsupported_method
     */
    public function extract(int $headerOffset, int $method, int $packedSize, int $size, int $crc32, $out, ?callable $progress = null): string
    {
        $head = $this->read($headerOffset, 30);

        if (! str_starts_with($head, "PK\x03\x04")) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The entry is not where the index says.');
        }

        /** @var array<string, int> $lengths */
        $lengths = unpack('vname/vextra', substr($head, 26));
        $at = $headerOffset + 30 + $lengths['name'] + $lengths['extra'];

        if ($at + $packedSize > $this->size) {
            throw new ArchiveException(ArchiveException::INCOMPLETE, 'The archive ends before the entry does.');
        }

        $sha256 = hash_init('sha256');
        $check = hash_init('crc32b');
        $written = 0;

        $write = static function (string $data) use ($out, $sha256, $check, $size, &$written, $progress): void {
            $length = strlen($data);

            if ($length === 0) {
                return;
            }

            if ($written + $length > $size) {
                throw new ArchiveException(ArchiveException::DAMAGED, 'The entry is larger than the index says.');
            }

            hash_update($sha256, $data);
            hash_update($check, $data);

            for ($done = 0; $done < $length; $done += $count) {
                $count = @fwrite($out, $done === 0 ? $data : substr($data, $done));

                if ($count === false || $count === 0) {
                    throw new ScratchFull;
                }
            }

            $written += $length;

            if ($progress !== null) {
                $progress($written);
            }
        };

        match (true) {
            // Nothing in it, whatever the method says.
            $packedSize === 0 && $size === 0 => null,
            $method === ZipEntry::STORED => $this->copy($at, $packedSize, $write),
            $method === ZipEntry::DEFLATED => $this->inflate($at, $packedSize, $write),
            default => throw new ArchiveException(ArchiveException::METHOD, "Compression method {$method} is not supported."),
        };

        if ($written !== $size || hexdec(hash_final($check)) !== $crc32) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The content does not match its checksum.');
        }

        return hash_final($sha256);
    }

    /**
     * @param  callable(string): void  $write
     */
    private function copy(int $at, int $length, callable $write): void
    {
        while ($length > 0) {
            $block = $this->read($at, min($length, self::PLAIN_BLOCK));
            $at += strlen($block);
            $length -= strlen($block);
            $write($block);
        }
    }

    /**
     * @param  callable(string): void  $write
     */
    private function inflate(int $at, int $length, callable $write): void
    {
        $context = inflate_init(ZLIB_ENCODING_RAW);

        if ($context === false) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The entry cannot be unpacked.');
        }

        while ($length > 0) {
            $block = $this->read($at, min($length, self::PACKED_BLOCK));
            $at += strlen($block);
            $length -= strlen($block);
            $data = @inflate_add($context, $block, ZLIB_SYNC_FLUSH);

            if ($data === false) {
                throw new ArchiveException(ArchiveException::DAMAGED, 'The entry cannot be unpacked.');
            }

            $write($data);

            // Another block would begin a new stream.
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                return;
            }
        }

        throw new ArchiveException(ArchiveException::DAMAGED, 'The entry ends too early.');
    }

    // ── The index ───────────────────────────────────────────────────────────

    /** Find the index from the records at the end of the file. */
    private function locate(): void
    {
        $magic = $this->size < 4 ? '' : $this->read(0, 4);

        if (str_starts_with($magic, "\x1f\x8b")) {
            throw new ArchiveException(ArchiveException::TGZ, 'This is a .tgz archive, not a ZIP.');
        }

        // What a file that begins like a ZIP is without its end.
        $broken = in_array($magic, ["PK\x03\x04", "PK\x07\x08"], true) ? ArchiveException::INCOMPLETE : ArchiveException::NOT_ZIP;

        if ($this->size < 22) {
            throw new ArchiveException($broken, 'This is not a complete ZIP.');
        }

        $length = min($this->size, self::TAIL);
        $base = $this->size - $length;
        $tail = $this->read($base, $length);
        $end = self::endRecord($tail);

        if ($end === null) {
            throw new ArchiveException($broken, 'The end of the archive is missing.');
        }

        /** @var array<string, int> $record */
        $record = unpack('vdisk/vstart/vhere/vtotal/Vsize/Voffset', substr($tail, $end + 4, 16));
        $endOfIndex = $base + $end;
        $large = $this->largeRecord($tail, $base, $end);

        if ($large !== null) {
            [$endOfIndex, $record] = $large;
        } elseif ($record['disk'] !== 0 && $record['disk'] !== 0xFFFF) {
            throw new ArchiveException(ArchiveException::SPLIT, 'This is one part of a ZIP cut in several files.');
        }

        // Where the index really is: it ends where the end records begin.
        $start = $endOfIndex - $record['size'];

        if ($start < 0 || $record['size'] < 0 || $record['offset'] < 0) {
            throw new ArchiveException($broken === ArchiveException::NOT_ZIP ? ArchiveException::DAMAGED : $broken, 'The index of the archive is damaged.');
        }

        if ($record['size'] > 0 && $this->read($start, 4) !== "PK\x01\x02") {
            // Something between the index and its end (a signature): take
            // the place the record names.
            $start = $record['offset'];

            if ($start + 4 > $endOfIndex || $this->read($start, 4) !== "PK\x01\x02") {
                throw new ArchiveException(ArchiveException::DAMAGED, 'The index of the archive is damaged.');
            }
        }

        $shift = $start - $record['offset'];

        if ($shift < 0) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The index of the archive is damaged.');
        }

        if ($shift > 0 && $shift % self::FOUR_GIB === 0) {
            $this->wrapped = true;
        } elseif ($shift > 0 && $broken === ArchiveException::INCOMPLETE) {
            // The index belongs to something shorter than the file, which
            // does begin like a ZIP: a download cut off right after a ZIP
            // or an Office file it holds, or two archives glued together.
            // Only a program in front (self-extracting) is a real prefix.
            throw new ArchiveException(ArchiveException::INCOMPLETE, 'The index at the end of the file is not the one of the whole archive.');
        } else {
            $this->prefix = $shift;
        }

        $this->directoryStart = $start;
        $this->directoryEnd = $endOfIndex;
        $this->declared = $record['total'];
        $this->beginsWithEntry = $broken === ArchiveException::INCOMPLETE;
    }

    /** Where the end record is in the last bytes of the file, or null. */
    private static function endRecord(string $tail): ?int
    {
        $length = strlen($tail);
        $loose = null;
        $at = $length - 22;

        while ($at >= 0 && ($at = strrpos(substr($tail, 0, $at + 4), "PK\x05\x06")) !== false) {
            if ($at + 22 <= $length) {
                $comment = unpack('v', $tail, $at + 20)[1];

                if ($at + 22 + $comment === $length) {
                    return $at;
                }

                // Something was added after the archive: the last one that fits.
                if ($loose === null && $at + 22 + $comment < $length) {
                    $loose = $at;
                }
            }

            $at--;
        }

        return $loose;
    }

    /**
     * The end record of an archive over 4 GB or 65,535 entries, or null when
     * there is none: where the index ends and what the record says.
     *
     * @return array{0: int, 1: array<string, int>}|null
     */
    private function largeRecord(string $tail, int $base, int $end): ?array
    {
        if ($end < 20 || substr($tail, $end - 20, 4) !== "PK\x06\x07") {
            return null;
        }

        /** @var array<string, int> $locator */
        $locator = unpack('Vdisk/Poffset/Vdisks', substr($tail, $end - 16, 16));

        // Some services write 0 disks where 1 is meant.
        if ($locator['disks'] > 1) {
            throw new ArchiveException(ArchiveException::SPLIT, 'This is one part of a ZIP cut in several files.');
        }

        // Where the locator says, else right in front of it (bytes were put
        // before the archive, or the offset is wrong).
        foreach ([$locator['offset'], $base + $end - 20 - 56] as $at) {
            if ($at < 0 || $at + 56 > $base + $end || $this->read($at, 4) !== "PK\x06\x06") {
                continue;
            }

            /** @var array<string, int> $record */
            $record = unpack('Phere/Ptotal/Psize/Poffset', substr($this->read($at, 56), 24, 32));

            return [$at, $record];
        }

        throw new ArchiveException(ArchiveException::DAMAGED, 'The end of the archive is damaged.');
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<int, string>  $extra
     */
    private function entry(array $f, string $raw, array $extra): ZipEntry
    {
        [$packed, $size, $offset] = [$f['packed'], $f['size'], $f['offset']];
        $large = $extra[0x0001] ?? '';

        // Each value is there only when its short field is full, in this order.
        foreach (['size', 'packed', 'offset'] as $field) {
            if ($$field === 0xFFFFFFFF && strlen($large) >= 8) {
                $$field = unpack('P', $large)[1];
                $large = substr($large, 8);
            }
        }

        $host = $f['made'] >> 8;
        $mode = in_array($host, [3, 19], true) ? ($f['external'] >> 16) & 0170000 : 0;
        $name = self::name($raw, $f['flags'], $extra, $host);
        $folder = $mode === 0040000 || str_ends_with($name, '/')
            || ($host === 0 && ($f['external'] & 0x10) !== 0 && $size === 0);

        $encrypted = ($f['flags'] & 0x2041) !== 0 || $f['method'] === 99;

        // Numbers that cannot be true: outside the file, or more than the
        // packed bytes can hold (Deflate reaches 1032 to 1).
        $broken = $size < 0 || $packed < 0 || $packed > $this->size || $offset < 0 || $offset > $this->size
            || (! $encrypted && $f['method'] === ZipEntry::STORED && $size !== $packed)
            || (! $encrypted && $f['method'] === ZipEntry::DEFLATED && $size > ($packed + 1) * 1032);

        if ($broken) {
            [$packed, $size, $offset] = [0, 0, 0];
        } else {
            $size = min($size, self::SIZE_MAX);
            $offset = $this->wrapped ? $this->unwrap($offset, $raw) : $offset + $this->prefix;
        }

        return new ZipEntry(
            name: $name,
            folder: $folder,
            special: ! $folder && $mode !== 0 && $mode !== 0100000,
            encrypted: $encrypted,
            broken: $broken,
            method: $f['method'],
            packedSize: $packed,
            size: $size,
            crc32: $f['crc'],
            headerOffset: $offset,
            modifiedAt: $this->modified($f, $extra),
        );
    }

    /** The full offset of an entry whose upper half was lost: where its own header is. */
    private function unwrap(int $offset, string $raw): int
    {
        for ($at = $offset; $at + 30 + strlen($raw) <= $this->directoryStart; $at += self::FOUR_GIB) {
            $head = $this->read($at, 30 + strlen($raw));

            if (str_starts_with($head, "PK\x03\x04") && substr($head, 30) === $raw) {
                return $at;
            }
        }

        return $offset;
    }

    /**
     * The extra fields of an entry by their number.
     *
     * @return array<int, string>
     */
    private static function extra(string $data): array
    {
        $fields = [];

        for ($at = 0; $at + 4 <= strlen($data); $at += 4 + $length) {
            [, $id, $length] = unpack('v2', $data, $at);
            $fields[$id] ??= substr($data, $at + 4, $length);
        }

        return $fields;
    }

    /**
     * The name in UTF-8: marked as such, or valid as such (macOS and most
     * servers write it without the mark), else in the code page Windows
     * uses for ZIPs in western Europe.
     *
     * @param  array<int, string>  $extra
     */
    private static function name(string $raw, int $flags, array $extra, int $host): string
    {
        $unicode = $extra[0x7075] ?? '';

        if (strlen($unicode) > 5 && $unicode[0] === "\x01" && unpack('V', $unicode, 1)[1] === crc32($raw)) {
            $name = substr($unicode, 5);
        } elseif (($flags & 0x0800) !== 0 || mb_check_encoding($raw, 'UTF-8')) {
            $name = $raw;
        } else {
            $name = mb_convert_encoding($raw, 'UTF-8', 'CP850');
        }

        // Older Windows programs separate folders the Windows way.
        if (in_array($host, [0, 10, 11], true) && ! str_contains($name, '/')) {
            $name = str_replace('\\', '/', $name);
        }

        return $name;
    }

    /**
     * When the entry was last modified: the exact fields when there are any,
     * else the old date, which has no time zone and even seconds only.
     *
     * @param  array<string, int>  $f
     * @param  array<int, string>  $extra
     */
    private function modified(array $f, array $extra): ?int
    {
        $unix = $extra[0x5455] ?? '';

        if (strlen($unix) >= 5 && (ord($unix[0]) & 1) !== 0) {
            $time = unpack('V', $unix, 1)[1];
            $time = $time >= 0x80000000 ? $time - self::FOUR_GIB : $time;

            if ($time !== 0) {
                return $time;
            }
        }

        $ntfs = $extra[0x000A] ?? '';

        if (strlen($ntfs) >= 16 && unpack('v2', $ntfs, 4) === [1 => 1, 2 => 24]) {
            $time = intdiv(unpack('P', $ntfs, 8)[1], 10_000_000) - 11_644_473_600;

            // Up to 2107, like the old date: further away it means "never".
            if ($time > 0 && $time < self::LAST_DATE) {
                return $time;
            }
        }

        [$date, $time] = [$f['date'], $f['time']];
        [$year, $month, $day] = [1980 + ($date >> 9), ($date >> 5) & 15, $date & 31];

        // 1980-01-01 is what programs write when they do not know.
        if (! checkdate($month, $day, $year) || $date <= 0x21) {
            return null;
        }

        try {
            return (new DateTimeImmutable('now', $this->zone))
                ->setDate($year, $month, $day)
                ->setTime($time >> 11, ($time >> 5) & 63, ($time & 31) * 2)
                ->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Exactly $length bytes from a place in the file.
     *
     * @throws ArchiveException when the file ends before
     */
    private function read(int $at, int $length): string
    {
        if ($at < 0 || $at + $length > $this->size || fseek($this->handle, $at) !== 0) {
            throw new ArchiveException(ArchiveException::DAMAGED, 'The archive points outside itself.');
        }

        $data = '';

        while (strlen($data) < $length) {
            $block = @fread($this->handle, $length - strlen($data));

            if ($block === false || $block === '') {
                throw new ArchiveException(ArchiveException::UNREADABLE, 'The archive cannot be read any more.');
            }

            $data .= $block;
        }

        return $data;
    }
}
