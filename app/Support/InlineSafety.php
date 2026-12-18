<?php

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Response headers that decide how a browser treats stored content.
 *
 * Everything a user uploads is served from the application's own origin, so
 * a file must never be able to run there: an uploaded HTML page, SVG or XML
 * document opened in a tab would otherwise act with the owner's session.
 *
 * The rules, for content shown inline:
 *  - raster images, video, audio, PDF and plain text keep their type;
 *  - SVG keeps its type but is sandboxed (no script, no network);
 *  - HTML, XML, scripts and every other textual type are shown as plain
 *    text, sandboxed;
 *  - anything else is sent as a download.
 *
 * Every response carries "nosniff", so the declared type is the type.
 */
final class InlineSafety
{
    /** Disables script, plug-ins, forms and every network request of a document. */
    public const SANDBOX_CSP = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    private const PLAIN_TEXT = 'text/plain; charset=utf-8';

    /** Raster formats: a browser draws them or refuses them, nothing else. */
    private const RASTER_IMAGES = [
        'image/jpeg',
        'image/png',
        'image/apng',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/bmp',
        'image/x-ms-bmp',
        'image/x-icon',
        'image/vnd.microsoft.icon',
        'image/heic',
        'image/heif',
        'image/tiff',
        'image/jxl',
    ];

    /** Non-text application types whose content is plain source or data. */
    private const TEXTUAL_APPLICATION_TYPES = [
        'application/json',
        'application/x-ndjson',
        'application/xml',
        'application/xhtml+xml',
        'application/javascript',
        'application/x-javascript',
        'application/ecmascript',
        'application/typescript',
        'application/yaml',
        'application/x-yaml',
        'application/toml',
        'application/x-sh',
        'application/x-shellscript',
        'application/sql',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-perl',
        'application/x-python',
        'application/x-ruby',
        'application/x-tex',
        'application/x-subrip',
        'application/csv',
    ];

    /** What type detection answers when it does not know. */
    private const GENERIC_TYPES = [
        'application/octet-stream',
        'binary/octet-stream',
        'application/x-empty',
        'inode/x-empty',
        'application/unknown',
        'application/x-unknown',
    ];

    /**
     * Used only when the stored type is generic: the type a well-known
     * extension stands for. Every target is one of the passive types above,
     * so trusting the name cannot make content active.
     */
    private const TYPES_BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'ico' => 'image/x-icon',
        'svg' => 'image/svg+xml',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'ogv' => 'video/ogg',
        'mkv' => 'video/x-matroska',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg',
        'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        'flac' => 'audio/flac',
        'weba' => 'audio/webm',
        'pdf' => 'application/pdf',
    ];

    /** Extensions of files that are text whatever type detection said. */
    private const TEXT_EXTENSIONS = [
        'txt', 'text', 'md', 'markdown', 'log', 'csv', 'tsv', 'json', 'jsonl',
        'json5', 'xml', 'yml', 'yaml', 'toml', 'ini', 'conf', 'cfg', 'env',
        'properties', 'js', 'mjs', 'cjs', 'ts', 'jsx', 'tsx', 'vue', 'svelte',
        'css', 'scss', 'sass', 'less', 'html', 'htm', 'php', 'py', 'rb', 'go',
        'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'hpp', 'cc', 'cs', 'sh',
        'bash', 'zsh', 'fish', 'ps1', 'bat', 'sql', 'srt', 'vtt', 'tex', 'bib',
        'rst', 'adoc', 'diff', 'patch', 'lua', 'pl', 'r', 'dart', 'gradle',
        'tf', 'nix', 'lock', 'gitignore', 'dockerignore', 'editorconfig',
        'htaccess',
    ];

    /**
     * Headers for content shown inside the browser (preview, open in a tab).
     * A type that cannot be shown safely comes back as a download instead.
     *
     * @return array<string, string>
     */
    public static function headersFor(?string $mime, string $name): array
    {
        $type = self::effectiveType($mime, $name);

        if ($type === 'image/svg+xml') {
            return self::inline($type, $name, sandbox: true);
        }

        if ($type === 'text/plain') {
            // Already inert; the sandbox only guards against a browser that
            // decides to treat the text as a document after all.
            return self::inline(self::PLAIN_TEXT, $name, sandbox: true);
        }

        if (self::isSafeInline($type)) {
            return self::inline($type, $name, sandbox: false);
        }

        if (self::isTextual($type)) {
            return self::inline(self::PLAIN_TEXT, $name, sandbox: true);
        }

        return self::forAttachment($mime, $name);
    }

    /**
     * Headers for content sent as a download: the stored type, the file
     * name, and the sandbox for every type that could be active, in case a
     * client shows the response instead of saving it.
     *
     * @return array<string, string>
     */
    public static function forAttachment(?string $mime, string $name): array
    {
        $type = self::baseType($mime);
        $type = $type === '' ? 'application/octet-stream' : $type;

        $headers = [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => self::disposition('attachment', $name),
        ];

        if (! self::isSafeInline($type)) {
            $headers['Content-Security-Policy'] = self::SANDBOX_CSP;
        }

        return $headers;
    }

    /**
     * Headers added to a response whose Content-Type must stay the stored
     * one because a sync client reads it (WebDAV GET): "nosniff" always,
     * and for every type outside the safe inline list a download
     * disposition plus the sandbox, so a browser pointed at the same URL
     * cannot render uploaded HTML in the application's origin.
     *
     * @return array<string, string>
     */
    public static function forDownloadClient(?string $mime, string $name): array
    {
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        if (! self::isSafeInline($mime)) {
            $headers['Content-Disposition'] = self::disposition('attachment', $name);
            $headers['Content-Security-Policy'] = self::SANDBOX_CSP;
        }

        return $headers;
    }

    /**
     * True for the types a browser may show as they are: raster images,
     * video, audio, PDF and plain text. SVG is not one of them.
     */
    public static function isSafeInline(?string $mime): bool
    {
        $type = self::baseType($mime);

        return in_array($type, self::RASTER_IMAGES, true)
            || str_starts_with($type, 'video/')
            || str_starts_with($type, 'audio/')
            || $type === 'application/ogg'
            || $type === 'application/pdf'
            || $type === 'text/plain';
    }

    /**
     * A Content-Disposition value for any stored name: the real name in
     * filename* (RFC 5987) and a readable ASCII form in filename. Names
     * are sanitised here because the header builder rejects path
     * separators and control characters outright.
     */
    public static function disposition(string $kind, string $name): string
    {
        $kind = $kind === HeaderUtils::DISPOSITION_ATTACHMENT
            ? HeaderUtils::DISPOSITION_ATTACHMENT
            : HeaderUtils::DISPOSITION_INLINE;

        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = mb_scrub($name, 'UTF-8');
        }

        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim(str_replace(['/', '\\'], '_', $name));

        if ($name === '') {
            $name = 'download';
        }

        $fallback = preg_replace('/[^\x20-\x7E]/', '_', Str::ascii($name)) ?? '';
        $fallback = trim(str_replace(['%', '/', '\\'], '_', $fallback));

        // A name with nothing an ASCII client can show (emoji only, an
        // unknown script) still needs a usable file name with its extension.
        // Dot-files keep their name: ".gitignore" has no stem to lose.
        $dot = strrpos($fallback, '.');
        $stem = $dot === false ? $fallback : substr($fallback, 0, $dot);

        if (trim($stem, '_. ') === '' && ! ($dot === 0 && str_starts_with($name, '.'))) {
            $extension = $dot === false ? '' : (preg_replace('/[^A-Za-z0-9]/', '', substr($fallback, $dot + 1)) ?? '');
            $fallback = 'download'.($extension !== '' ? '.'.$extension : '');
        }

        try {
            return HeaderUtils::makeDisposition($kind, $name, $fallback);
        } catch (InvalidArgumentException) {
            // Nothing a stored name can contain should get here; a file is
            // still better served under a neutral name than not at all.
            return $kind.'; filename="download"';
        }
    }

    /**
     * The media type without parameters, lower case. A stored value that is
     * not a well-formed type (it can come from a client) is treated as
     * unknown, so it never reaches a response header.
     */
    public static function baseType(?string $mime): string
    {
        $type = strtolower(trim(explode(';', (string) $mime, 2)[0]));

        return preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$~', $type) === 1
            ? $type
            : '';
    }

    /**
     * The type the content is treated as: the stored one, or, when the
     * stored one says nothing, the type its extension stands for.
     */
    public static function effectiveType(?string $mime, string $name): string
    {
        $type = self::baseType($mime);
        $extension = self::extension($name);

        // An SVG without the XML prolog is detected as text, HTML or XML;
        // as an image it is still sandboxed, so the name may decide.
        if ($extension === 'svg' && ($type === 'application/xml' || str_starts_with($type, 'text/'))) {
            return 'image/svg+xml';
        }

        if ($type !== '' && ! in_array($type, self::GENERIC_TYPES, true)) {
            return $type;
        }

        if (isset(self::TYPES_BY_EXTENSION[$extension])) {
            return self::TYPES_BY_EXTENSION[$extension];
        }

        if (in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return 'text/plain';
        }

        return $type === '' ? 'application/octet-stream' : $type;
    }

    /** Textual types other than text/plain: shown as plain text, never run. */
    private static function isTextual(string $type): bool
    {
        if (str_starts_with($type, 'text/')) {
            return true;
        }

        if (in_array($type, self::TEXTUAL_APPLICATION_TYPES, true)) {
            return true;
        }

        // RSS, Atom, XHTML, JSON-LD and the like. Office documents are zip
        // archives whose type merely contains "xml": they do not end in it.
        return str_ends_with($type, '+xml') || str_ends_with($type, '+json');
    }

    /**
     * @return array<string, string>
     */
    private static function inline(string $contentType, string $name, bool $sandbox): array
    {
        $headers = [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => self::disposition('inline', $name),
        ];

        if ($sandbox) {
            $headers['Content-Security-Policy'] = self::SANDBOX_CSP;
        }

        return $headers;
    }

    /** Lower-case extension; ".gitignore" and ".env" are all extension. */
    private static function extension(string $name): string
    {
        $dot = strrpos($name, '.');

        if ($dot === false || $dot === strlen($name) - 1) {
            return '';
        }

        return strtolower(substr($name, $dot + 1));
    }
}
