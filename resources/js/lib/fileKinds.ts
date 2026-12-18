/**
 * Which viewer a file gets. Decided by the lowercase extension first (the
 * stored mime type comes from sniffing and is often generic), then by the
 * mime type.
 */
export type PreviewKind =
    | 'image'
    | 'video'
    | 'audio'
    | 'pdf'
    | 'text'
    | 'docx'
    | 'sheet'
    | 'none';

const MIB = 1024 * 1024;

/** Read-only text previews load at most this much, everywhere. */
export const TEXT_MAX = 2 * MIB;
export const DOCX_MAX = 25 * MIB;
export const SHEET_MAX = 15 * MIB;

const EXTENSIONS: Record<Exclude<PreviewKind, 'none'>, string[]> = {
    image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg'],
    video: ['mp4', 'm4v', 'webm', 'mov', 'ogv', 'mkv'],
    audio: ['mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'flac', 'weba'],
    pdf: ['pdf'],
    docx: ['docx'],
    sheet: ['xlsx', 'xls', 'ods', 'csv', 'tsv'],
    // prettier-ignore
    text: [
        'txt', 'text', 'md', 'markdown', 'log', 'json', 'jsonl', 'json5',
        'xml', 'yml', 'yaml', 'toml', 'ini', 'conf', 'cfg', 'env',
        'properties', 'js', 'mjs', 'cjs', 'ts', 'jsx', 'tsx', 'vue', 'svelte',
        'css', 'scss', 'sass', 'less', 'html', 'htm', 'php', 'py', 'rb', 'go',
        'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'hpp', 'cc', 'cs',
        'sh', 'bash', 'zsh', 'fish', 'ps1', 'bat', 'sql', 'srt', 'vtt', 'tex',
        'bib', 'rst', 'adoc', 'diff', 'patch', 'lua', 'pl', 'r', 'dart',
        'gradle', 'tf', 'nix', 'lock', 'gitignore', 'dockerignore',
        'editorconfig', 'htaccess',
    ],
};

/** Formats a browser cannot draw although the mime type says image/video. */
const NOT_PREVIEWABLE = [
    'heic',
    'heif',
    'tif',
    'tiff',
    'psd',
    'raw',
    'cr2',
    'nef',
    'arw',
    'dng',
    'avi',
    'wmv',
    'flv',
];

/** Well-known text files that have no extension. */
const TEXT_FILE_NAMES = [
    'dockerfile',
    'makefile',
    'license',
    'readme',
    'changelog',
    'authors',
    'notice',
    'procfile',
    'caddyfile',
];

const TEXT_MIME =
    /^application\/(json|xml|javascript|x-javascript|ecmascript|typescript|x-yaml|yaml|toml|x-sh|sql|x-php|x-httpd-php)$/;

const KIND_BY_EXTENSION = new Map<string, PreviewKind>();

for (const [kind, list] of Object.entries(EXTENSIONS)) {
    for (const ext of list) {
        KIND_BY_EXTENSION.set(ext, kind as PreviewKind);
    }
}

for (const ext of NOT_PREVIEWABLE) {
    KIND_BY_EXTENSION.set(ext, 'none');
}

function extensionOf(name: string): string {
    const dot = name.lastIndexOf('.');

    // ".gitignore" and ".env" are all extension.
    if (dot === 0) {
        return name.slice(1).toLowerCase();
    }

    return dot > 0 && dot < name.length - 1
        ? name.slice(dot + 1).toLowerCase()
        : '';
}

/**
 * The viewer for a file. `size` only matters for one case: an empty file
 * is sniffed as "application/x-empty" by the server whatever its name, and
 * is shown as (empty) text instead of "no preview".
 */
export function previewKind(
    name: string,
    mime: string | null | undefined,
    size?: number | null,
): PreviewKind {
    const ext = extensionOf(name);
    const m = (mime ?? '').toLowerCase();

    // ".ts" is TypeScript source and also MPEG transport stream video (TV
    // recordings): here the detected type decides.
    if (ext === 'ts' && m.startsWith('video/')) {
        return 'video';
    }

    const byExtension = KIND_BY_EXTENSION.get(ext);

    if (byExtension) {
        return byExtension;
    }

    if (ext === '' && TEXT_FILE_NAMES.includes(name.toLowerCase())) {
        return 'text';
    }

    if (m.startsWith('image/')) {
        return 'image';
    }

    if (m.startsWith('video/')) {
        return 'video';
    }

    if (m.startsWith('audio/')) {
        return 'audio';
    }

    if (m === 'application/pdf') {
        return 'pdf';
    }

    // Office files (openxmlformats) contain "xml" in their mime type but
    // are zip archives: match text formats precisely.
    if (m.startsWith('text/') || TEXT_MIME.test(m) || /\+(json|xml)$/.test(m)) {
        return 'text';
    }

    if (size === 0 && (m === '' || m.endsWith('/x-empty'))) {
        return 'text';
    }

    return 'none';
}

/** CSV and TSV are spreadsheets that can also be read (and edited) as text. */
export function isDelimitedText(name: string): boolean {
    return ['csv', 'tsv'].includes(extensionOf(name));
}

export function isMarkdown(name: string): boolean {
    return ['md', 'markdown'].includes(extensionOf(name));
}

/** True when the file content is plain text an editor can open. */
export function isEditableText(
    name: string,
    mime: string | null | undefined,
    size?: number | null,
): boolean {
    return previewKind(name, mime, size) === 'text' || isDelimitedText(name);
}

/**
 * Largest file a viewer loads into memory, null for kinds the browser
 * streams by itself (image, video, audio, pdf).
 */
export function previewLimit(
    kind: PreviewKind,
    maxTextBytes: number = TEXT_MAX,
): number | null {
    switch (kind) {
        case 'text':
            return maxTextBytes;
        case 'docx':
            return DOCX_MAX;
        case 'sheet':
            return SHEET_MAX;
        default:
            return null;
    }
}
