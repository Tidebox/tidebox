<?php

namespace App\Support;

/**
 * The kinds of item the search can filter on, and how each is recognised.
 *
 * One constant map, used by File::scopeOfKind. A file belongs to a kind
 * when its stored mime type matches (exact type or "family/" prefix) OR its
 * name ends with one of the extensions: the stored type comes from content
 * sniffing and is often generic (application/octet-stream, text/plain for
 * a CSV, application/zip for a .docx), so the extension is checked too.
 * A file can belong to more than one kind (a .csv is a document and text).
 */
final class FileKind
{
    public const FOLDER = 'folder';

    /**
     * kind => [
     *   'mime_prefixes' => mime families ("image/"),
     *   'mimes'         => exact mime types,
     *   'extensions'    => lowercase extensions without the dot,
     * ]
     *
     * @var array<string, array{mime_prefixes: list<string>, mimes: list<string>, extensions: list<string>}>
     */
    public const MAP = [
        'image' => [
            'mime_prefixes' => ['image/'],
            'mimes' => [],
            'extensions' => [
                'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg',
                'heic', 'heif', 'tif', 'tiff', 'psd', 'raw', 'cr2', 'cr3', 'nef',
                'arw', 'dng', 'orf', 'rw2', 'jxl',
            ],
        ],
        'video' => [
            'mime_prefixes' => ['video/'],
            'mimes' => [],
            'extensions' => [
                'mp4', 'm4v', 'webm', 'mov', 'ogv', 'mkv', 'avi', 'wmv', 'flv',
                'mpg', 'mpeg', '3gp', 'mts', 'm2ts', 'vob',
            ],
        ],
        'audio' => [
            'mime_prefixes' => ['audio/'],
            'mimes' => [],
            'extensions' => [
                'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'flac', 'weba',
                'wma', 'aiff', 'aif', 'alac', 'mid', 'midi',
            ],
        ],
        'pdf' => [
            'mime_prefixes' => [],
            'mimes' => ['application/pdf', 'application/x-pdf'],
            'extensions' => ['pdf'],
        ],
        'document' => [
            'mime_prefixes' => [
                'application/vnd.openxmlformats-officedocument.',
                'application/vnd.oasis.opendocument.',
                'application/vnd.ms-',
            ],
            'mimes' => [
                'application/msword',
                'application/rtf',
                'text/rtf',
                'text/csv',
                'text/tab-separated-values',
                'application/epub+zip',
                'application/vnd.apple.pages',
                'application/vnd.apple.numbers',
                'application/vnd.apple.keynote',
            ],
            'extensions' => [
                'doc', 'docx', 'docm', 'odt', 'ott', 'rtf', 'pages',
                'xls', 'xlsx', 'xlsm', 'ods', 'ots', 'csv', 'tsv', 'numbers',
                'ppt', 'pptx', 'pptm', 'odp', 'otp', 'key',
                'odg', 'epub',
            ],
        ],
        'archive' => [
            'mime_prefixes' => [],
            'mimes' => [
                'application/zip',
                'application/x-zip-compressed',
                'application/x-tar',
                'application/gzip',
                'application/x-gzip',
                'application/x-bzip2',
                'application/x-xz',
                'application/zstd',
                'application/x-zstd',
                'application/x-7z-compressed',
                'application/x-rar-compressed',
                'application/vnd.rar',
                'application/x-iso9660-image',
            ],
            'extensions' => [
                'zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz', 'tbz2', 'xz', 'txz',
                'zst', '7z', 'rar', 'iso', 'cab', 'lz', 'lzma',
            ],
        ],
        'text' => [
            'mime_prefixes' => ['text/'],
            'mimes' => [
                'application/json',
                'application/xml',
                'application/javascript',
                'application/x-yaml',
                'application/yaml',
                'application/toml',
                'application/x-sh',
                'application/sql',
                'application/x-php',
            ],
            'extensions' => [
                'txt', 'text', 'md', 'markdown', 'log', 'json', 'xml', 'yml',
                'yaml', 'toml', 'ini', 'conf', 'cfg', 'csv', 'tsv', 'srt', 'vtt',
                'html', 'htm', 'css', 'js', 'ts', 'php', 'py', 'sh', 'sql', 'tex',
                'rst', 'org',
            ],
        ],
    ];

    /**
     * Every kind the search accepts, folders included.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::FOLDER, ...array_keys(self::MAP)];
    }

    public static function isKnown(string $kind): bool
    {
        return in_array($kind, self::all(), true);
    }

    /**
     * The predicates of one file kind (not 'folder').
     *
     * @return array{mime_prefixes: list<string>, mimes: list<string>, extensions: list<string>}|null
     */
    public static function predicates(string $kind): ?array
    {
        return self::MAP[$kind] ?? null;
    }
}
