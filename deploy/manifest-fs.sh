#!/usr/bin/env bash
#
# Manifest of a directory on disk, in the format of
# `php artisan tidebox:manifest`, so the two can be compared with diff:
#
#   <path relative to DIR, NFC>\t<size>\t<mtime as unix time>[\t<sha256>]
#
# one line per regular file, sorted bytewise by path. Names are changed
# exactly as `php artisan tidebox:import` stores them (NFC; invalid
# UTF-8 bytes, control characters and backslashes become "_"; a name of
# blanks only becomes underscores), and the importer's excludes apply
# (.DS_Store, Thumbs.db, desktop.ini in any case, ._*, plus --exclude).
# Symbolic links, sockets, pipes and devices are not listed and symlinked
# directories are not followed, as the importer skips them. Keep the PHP
# below in step with App\Services\TreeImporter::sanitizeName() and
# ::isExcluded().
#
# Usage:
#   deploy/manifest-fs.sh [--sha256] [--exclude PATTERN]... DIR > manifest.txt
#
# Typical check of an import (write the source manifest BEFORE a move):
#   deploy/manifest-fs.sh /mnt/export > source.txt
#   php artisan tidebox:import /mnt/export --into=/Seafile
#   php artisan tidebox:manifest --path=/Seafile --out=imported.txt
#   diff source.txt imported.txt
#
# Needs GNU find and php with the intl extension. Exit code 1 when a
# directory or file could not be read (the listing is then incomplete).

set -euo pipefail

usage() {
    echo "Usage: $0 [--sha256] [--exclude PATTERN]... DIR" >&2
    exit "${1:-2}"
}

with_sha=0
excludes=()

while [ $# -gt 0 ]; do
    case "$1" in
        --sha256) with_sha=1; shift ;;
        --exclude) [ $# -ge 2 ] || usage; excludes+=("$2"); shift 2 ;;
        --exclude=*) excludes+=("${1#--exclude=}"); shift ;;
        -h|--help) usage 0 ;;
        --) shift; break ;;
        -*) echo "Unknown option: $1" >&2; usage ;;
        *) break ;;
    esac
done

[ $# -eq 1 ] || usage

if [ ! -d "$1" ]; then
    echo "$1 is not a directory." >&2
    exit 2
fi

dir=$(cd "$1" && pwd -P)

if ! command -v php >/dev/null 2>&1; then
    echo "php is required." >&2
    exit 2
fi

if ! php -r 'exit(class_exists("Normalizer") ? 0 : 1);'; then
    echo "The php intl extension (Normalizer) is required." >&2
    exit 2
fi

read -r -d '' filter <<'PHP' || true
$dir = $argv[1];
$withSha = $argv[2] === '1';
$patterns = array_slice($argv, 3);
$failed = false;

// Mirror of App\Services\TreeImporter::sanitizeName().
$sanitize = static function (string $name): string {
    if (! mb_check_encoding($name, 'UTF-8')) {
        $previous = mb_substitute_character();
        mb_substitute_character(0x5F);
        $name = mb_scrub($name, 'UTF-8');
        mb_substitute_character($previous);
    }

    $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
    $name = is_string($normalized) ? $normalized : $name;
    $name = (string) preg_replace('/[\x00-\x1F\x7F\\\\]/u', '_', $name);

    if (trim($name) === '') {
        $name = str_repeat('_', max(1, mb_strlen($name, 'UTF-8')));
    }

    return $name;
};

// Mirror of App\Services\TreeImporter::isExcluded().
$excluded = static function (string $raw, string $rel) use ($patterns): bool {
    foreach (['.DS_Store', 'Thumbs.db', 'desktop.ini'] as $name) {
        if (strcasecmp($raw, $name) === 0) {
            return true;
        }
    }

    if (str_starts_with($raw, '._')) {
        return true;
    }

    foreach ($patterns as $pattern) {
        if (str_contains($pattern, '/') ? fnmatch(ltrim($pattern, '/'), $rel) : fnmatch($pattern, $raw)) {
            return true;
        }
    }

    return false;
};

$lines = [];

while (($path = stream_get_line(STDIN, 1 << 20, "\0")) !== false) {
    $size = stream_get_line(STDIN, 64, "\0");
    $time = stream_get_line(STDIN, 64, "\0");

    if ($size === false || $time === false || $path === '') {
        fwrite(STDERR, "Unexpected output from find.\n");
        exit(1);
    }

    $segments = explode('/', $path);
    $rel = '';
    $clean = [];

    foreach ($segments as $segment) {
        $rel = $rel === '' ? $segment : $rel.'/'.$segment;

        if ($excluded($segment, $rel)) {
            continue 2;
        }

        $clean[] = $sanitize($segment);
    }

    // GNU find prints %T@ as "<tv_sec>.<tv_nsec>" (also before 1970,
    // e.g. "-315619200.5" for tv_sec -315619200); the importer stores
    // tv_sec, the whole seconds PHP's stat() reports.
    $seconds = (int) explode('.', $time, 2)[0];

    $line = implode('/', $clean)."\t".(int) $size."\t".$seconds;

    if ($withSha) {
        $sha = @hash_file('sha256', $dir.'/'.$path);

        if ($sha === false) {
            fwrite(STDERR, "Cannot read {$dir}/{$path}\n");
            $failed = true;
            $sha = '-';
        }

        $line .= "\t".$sha;
    }

    $lines[] = $line;
}

sort($lines, SORT_STRING);

foreach ($lines as $line) {
    fwrite(STDOUT, $line."\n");
}

exit($failed ? 1 : 0);
PHP

status=0

command find "$dir" -mindepth 1 -type f -printf '%P\0%s\0%T@\0' \
    | php -d memory_limit=-1 -r "$filter" -- "$dir" "$with_sha" ${excludes[@]+"${excludes[@]}"} \
    || status=1

exit "$status"
