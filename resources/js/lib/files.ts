import { formatBytes } from '@/composables/useFormat';
import { folderTextClass } from '@/lib/folderAppearance';
import type { FileSortKey, SortDirection } from '@/types/shared';

/** The listings rendered by pages/files/Index.vue. */
export type FileView = 'files' | 'starred' | 'search' | 'shared';

/** Access levels of a people share (FileGrant on the server). */
export type GrantPermission = 'view' | 'edit';

/**
 * What the signed-in user may do with an item someone else shared with
 * them (Sharing\FileAccess::capabilities); missing on their own items,
 * which allow everything.
 */
export interface ItemCapabilities {
    /** Change the content: upload into, create inside, save, restore versions. */
    edit: boolean;
    rename: boolean;
    delete: boolean;
    move: boolean;
    share: boolean;
}

export type Capability = keyof ItemCapabilities;

export type ViewMode = 'grid' | 'list';

/**
 * One row of a listing, as sent by the server presenter. The optional
 * fields are filled by later waves; components already render them when
 * they are present.
 */
export interface FileItem {
    id: string;
    name: string;
    type: 'file' | 'folder';
    mime_type: string | null;
    /** Size formatted by the server (English). Prefer `sizeLabel(item)`. */
    size: string;
    size_raw: number | null;
    is_starred: boolean;
    is_image: boolean;
    /** Folders: colour and icon names (lib/folderAppearance.ts), null = default. */
    color?: string | null;
    icon?: string | null;
    thumb_url: string | null;
    created_at: string;
    trashed_at?: string | null;
    parent_id?: string | null;
    updated_at?: string | null;
    /** Content modification time; falls back to created_at when missing. */
    modified_at?: string | null;
    sha256?: string | null;
    etag?: string | null;
    /** Number of active public links on this item. */
    shares_count?: number;
    /** Location of the item, sent outside the folder listing ('' = root). */
    parent_path?: string | null;
    taken_at?: string | null;
    /** Folders: items directly inside (grid listings only). */
    child_count?: number;
    /** Videos: length in seconds, null until inspected (grid listings only). */
    duration?: number | null;
    /** Items shared with the user by someone else: what they may do. */
    can?: ItemCapabilities;
    /** Items shared with the user: the owner's name. */
    owner_name?: string | null;
    /** "Shared with me" rows: the grant that reaches the item. */
    grant?: { id: string; permission: GrantPermission; created_at: string };
    /** Own items: how many people of this server it is shared with. */
    grants_count?: number;
}

/** Whether the user may do this with the item (own items: always). */
export function canDo(
    item: { can?: ItemCapabilities | null },
    capability: Capability,
): boolean {
    return !item.can || item.can[capability];
}

/** Whether the item belongs to the signed-in user. */
export function isOwn(item: { can?: ItemCapabilities | null }): boolean {
    return !item.can;
}

/**
 * Sent with a listing that was cut at the server's limit
 * (tidebox.listing_max); null or missing when the listing is complete.
 */
export interface ItemsMeta {
    /** Number of items the folder really holds. */
    total: number;
    truncated: boolean;
}

export interface FolderRef {
    id: string;
    name: string;
    color?: string | null;
    icon?: string | null;
    /** Folders shared with the user by someone else. */
    can?: ItemCapabilities;
}

/** Sent with a folder someone else shared with the user. */
export interface SharedFolderInfo {
    owner_name: string;
    permission: GrantPermission;
    root_id: string;
    root_name: string;
}

/**
 * A breadcrumb entry. Folders carry `name`; roots carry an i18n `key`
 * (with optional `params`) so the label follows the active language.
 */
export interface Breadcrumb {
    id: string | null;
    name?: string;
    key?: string;
    params?: Record<string, unknown>;
    /** Roots that are not a folder ("Shared with me"). */
    href?: string;
}

export function folderUrl(id: string | null): string {
    return id ? `/files/${id}` : '/files';
}

export function streamUrl(item: Pick<FileItem, 'id'>): string {
    return `/files/${item.id}/stream`;
}

/**
 * The image shown in the preview: the server's mid-size rendition of a
 * large image, or the original. Versioned with the content (the first 8
 * digits of the ETag), so the browser may cache it for good.
 */
export function previewImageUrl(item: Pick<FileItem, 'id' | 'etag'>): string {
    const version = (item.etag ?? '')
        .replace(/^W\//, '')
        .replace(/"/g, '')
        .slice(0, 8);

    return version
        ? `/files/${item.id}/preview?v=${encodeURIComponent(version)}`
        : `/files/${item.id}/preview`;
}

export function downloadUrl(item: Pick<FileItem, 'id'>): string {
    return `/files/${item.id}/download`;
}

/** Lowercase extension without the dot, '' when the name has none. */
export function fileExtension(name: string): string {
    const dot = name.lastIndexOf('.');

    return dot > 0 && dot < name.length - 1
        ? name.slice(dot + 1).toLowerCase()
        : '';
}

/** Date shown for an item in listings and details. */
export function itemDate(item: FileItem): string {
    return item.modified_at ?? item.created_at;
}

// ── Sorting ─────────────────────────────────────────────────────────────────

export const SORT_KEYS: readonly FileSortKey[] = ['name', 'size', 'date'];

/** Direction a column starts with: A to Z, largest first, newest first. */
export function defaultSortDirection(sort: FileSortKey): SortDirection {
    return sort === 'name' ? 'asc' : 'desc';
}

const collators = new Map<string, Intl.Collator>();

/**
 * Natural, case- and accent-insensitive name order: "img2" comes before
 * "img10", "àrbol" next to "Arbol".
 */
function nameCollator(locale: string): Intl.Collator {
    let collator = collators.get(locale);

    if (!collator) {
        const options: Intl.CollatorOptions = {
            numeric: true,
            sensitivity: 'base',
        };

        try {
            collator = new Intl.Collator(locale, options);
        } catch {
            // An unknown locale tag: the browser default still sorts well.
            collator = new Intl.Collator(undefined, options);
        }

        collators.set(locale, collator);
    }

    return collator;
}

function plainCompare(a: string, b: string): number {
    return a < b ? -1 : a > b ? 1 : 0;
}

type SortableItem = Pick<
    FileItem,
    'id' | 'name' | 'type' | 'size_raw' | 'created_at' | 'modified_at'
>;

/**
 * The order of the files and starred listings, computed in the browser.
 * Returns a new array; the input is left as it is.
 *
 * Folders always come first, whatever the column and the direction. Folders
 * have no size, so under "size" they stay in name order. Items that are
 * equal on the chosen column are ordered by name, then by id, always
 * ascending: the result is the same for the same input, and flipping the
 * direction does not shuffle equal items.
 */
export function sortItems<T extends SortableItem>(
    items: readonly T[],
    sort: FileSortKey,
    dir: SortDirection,
    locale: string,
): T[] {
    const collator = nameCollator(locale);
    const sign = dir === 'desc' ? -1 : 1;

    // The sort key is computed once per item, not once per comparison.
    const rows = items.map((item) => {
        let key = 0;

        if (sort === 'size') {
            key = item.size_raw ?? 0;
        } else if (sort === 'date') {
            const time = Date.parse(item.modified_at ?? item.created_at ?? '');

            key = Number.isNaN(time) ? 0 : time;
        }

        return { item, key, folder: item.type === 'folder' };
    });

    rows.sort((a, b) => {
        if (a.folder !== b.folder) {
            return a.folder ? -1 : 1;
        }

        // Names are compared last (it is the costly part) unless the
        // name is the chosen column.
        if (sort !== 'name' && !(sort === 'size' && a.folder)) {
            const primary = a.key - b.key;

            if (primary !== 0) {
                return primary * sign;
            }
        }

        const byName = collator.compare(a.item.name, b.item.name);

        if (byName !== 0) {
            return sort === 'name' ? byName * sign : byName;
        }

        return (
            plainCompare(a.item.name, b.item.name) ||
            plainCompare(a.item.id, b.item.id)
        );
    });

    return rows.map((row) => row.item);
}

/** Locale-aware size, '' for folders (they have no size of their own). */
export function sizeLabel(item: FileItem): string {
    if (item.type === 'folder') {
        return '';
    }

    return formatBytes(item.size_raw) || item.size;
}

type IconSource = Pick<FileItem, 'type' | 'mime_type' | 'is_image' | 'name'> &
    Partial<Pick<FileItem, 'color'>>;

const ARCHIVE_EXTENSIONS = [
    'zip',
    'rar',
    '7z',
    'tar',
    'gz',
    'tgz',
    'bz2',
    'xz',
];

/** Material Symbols glyph for an item. */
export function fileIcon(item: IconSource): string {
    if (item.type === 'folder') {
        return 'folder';
    }

    if (item.is_image) {
        return 'image';
    }

    const m = item.mime_type ?? '';
    const ext = fileExtension(item.name);

    if (m.includes('pdf') || ext === 'pdf') {
        return 'picture_as_pdf';
    }

    if (m.includes('word') || m.includes('document')) {
        return 'description';
    }

    if (
        m.includes('sheet') ||
        m.includes('excel') ||
        m.includes('spreadsheet')
    ) {
        return 'table_chart';
    }

    if (m.includes('video')) {
        return 'movie';
    }

    if (m.includes('audio')) {
        return 'music_note';
    }

    if (
        m.includes('zip') ||
        m.includes('archive') ||
        m.includes('tar') ||
        m.includes('gzip') ||
        ARCHIVE_EXTENSIONS.includes(ext)
    ) {
        return 'folder_zip';
    }

    if (m.includes('text') || m.includes('json') || m.includes('xml')) {
        return 'code';
    }

    return 'draft';
}

/** Tailwind text colour class for the item glyph. */
export function iconColor(item: IconSource): string {
    if (item.type === 'folder') {
        return folderTextClass(item.color);
    }

    if (item.is_image) {
        return 'text-[#0097a7]';
    }

    const m = item.mime_type ?? '';

    if (m.includes('pdf')) {
        return 'text-tertiary';
    }

    if (m.includes('video')) {
        return 'text-[#7b1fa2]';
    }

    if (m.includes('audio')) {
        return 'text-[#388e3c]';
    }

    return 'text-on-surface-variant';
}

/** Colour family of a file type badge. */
export type FileTypeFamily =
    | 'document'
    | 'word'
    | 'sheet'
    | 'slides'
    | 'image'
    | 'video'
    | 'audio'
    | 'archive'
    | 'code'
    | 'app'
    | 'other';

export interface FileTypeBadge {
    /** Short uppercase type, e.g. "PDF", "DOCX". */
    label: string;
    family: FileTypeFamily;
}

const FAMILY_EXTENSIONS: Record<Exclude<FileTypeFamily, 'other'>, string[]> = {
    document: [
        'pdf',
        'epub',
        'mobi',
        'azw3',
        'djvu',
        'xps',
        'ps',
        'cbz',
        'cbr',
    ],
    word: ['doc', 'docx', 'docm', 'dot', 'dotx', 'odt', 'rtf', 'pages', 'wpd'],
    sheet: ['xls', 'xlsx', 'xlsm', 'xlsb', 'ods', 'csv', 'tsv', 'numbers'],
    slides: ['ppt', 'pptx', 'pptm', 'pps', 'ppsx', 'odp', 'key'],
    image: [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'heic',
        'heif',
        'avif',
        'bmp',
        'tif',
        'tiff',
        'svg',
        'ico',
        'psd',
        'raw',
        'dng',
        'cr2',
        'cr3',
        'nef',
        'arw',
        'orf',
        'rw2',
        'jxl',
    ],
    video: [
        'mp4',
        'mov',
        'mkv',
        'avi',
        'webm',
        'm4v',
        'wmv',
        'flv',
        '3gp',
        'mpg',
        'mpeg',
        'mts',
        'm2ts',
        'vob',
        'ogv',
    ],
    audio: [
        'mp3',
        'wav',
        'flac',
        'aac',
        'm4a',
        'ogg',
        'oga',
        'opus',
        'wma',
        'aif',
        'aiff',
        'alac',
        'mid',
        'midi',
        'm4b',
    ],
    archive: [
        ...ARCHIVE_EXTENSIONS,
        'zst',
        'lz',
        'lzma',
        'cab',
        'iso',
        'img',
        'tbz',
        'txz',
    ],
    code: [
        'txt',
        'md',
        'log',
        'json',
        'xml',
        'yaml',
        'yml',
        'toml',
        'ini',
        'cfg',
        'conf',
        'env',
        'html',
        'htm',
        'css',
        'scss',
        'js',
        'mjs',
        'cjs',
        'jsx',
        'ts',
        'tsx',
        'vue',
        'php',
        'py',
        'rb',
        'go',
        'rs',
        'java',
        'kt',
        'c',
        'h',
        'cpp',
        'hpp',
        'cs',
        'swift',
        'sh',
        'bash',
        'zsh',
        'fish',
        'ps1',
        'bat',
        'sql',
        'lua',
        'pl',
        'r',
        'tex',
        'srt',
        'vtt',
        'ipynb',
    ],
    app: [
        'apk',
        'aab',
        'xapk',
        'ipa',
        'exe',
        'msi',
        'dmg',
        'pkg',
        'deb',
        'rpm',
        'appx',
        'jar',
        'bin',
        'run',
    ],
};

const EXTENSION_FAMILY = new Map<string, FileTypeFamily>(
    Object.entries(FAMILY_EXTENSIONS).flatMap(([family, extensions]) =>
        extensions.map((ext) => [ext, family as FileTypeFamily] as const),
    ),
);

/** MIME subtypes whose literal name would read poorly as a badge. */
const SUBTYPE_LABELS: Record<string, string> = {
    plain: 'TXT',
    markdown: 'MD',
    quicktime: 'MOV',
    javascript: 'JS',
    msword: 'DOC',
    'svg+xml': 'SVG',
    'x-matroska': 'MKV',
};

/** A badge label: short, letters and digits, not only digits. */
function meaningfulLabel(value: string): string | null {
    return /^[a-z0-9]{1,5}$/.test(value) && !/^\d+$/.test(value)
        ? value.toUpperCase()
        : null;
}

function familyFromMime(m: string): FileTypeFamily {
    if (m.startsWith('image/')) {
        return 'image';
    }

    if (m.startsWith('video/')) {
        return 'video';
    }

    if (m.startsWith('audio/')) {
        return 'audio';
    }

    if (m.includes('pdf') || m.includes('epub')) {
        return 'document';
    }

    if (
        m.includes('android.package') ||
        m.includes('msdownload') ||
        m.includes('diskimage') ||
        m.includes('executable') ||
        m.includes('debian-package') ||
        m.includes('installer')
    ) {
        return 'app';
    }

    if (m.includes('presentation') || m.includes('powerpoint')) {
        return 'slides';
    }

    if (m.includes('sheet') || m.includes('excel') || m.includes('csv')) {
        return 'sheet';
    }

    if (
        m.includes('word') ||
        m.includes('opendocument.text') ||
        m.includes('rtf')
    ) {
        return 'word';
    }

    if (
        m.includes('zip') ||
        m.includes('archive') ||
        m.includes('compressed') ||
        m.includes('tar') ||
        m.includes('gzip')
    ) {
        return 'archive';
    }

    if (
        m.startsWith('text/') ||
        m.includes('json') ||
        m.includes('xml') ||
        m.includes('javascript') ||
        m.includes('yaml')
    ) {
        return 'code';
    }

    return 'other';
}

/**
 * Compact type badge of a file: its extension (or, without one, its MIME
 * subtype) and the colour family; null for folders and when neither says
 * anything useful.
 */
export function fileTypeBadge(
    item: Pick<FileItem, 'type' | 'name' | 'mime_type'>,
): FileTypeBadge | null {
    if (item.type !== 'file') {
        return null;
    }

    const m = (item.mime_type ?? '').toLowerCase();
    const ext = fileExtension(item.name);
    const fromExt = meaningfulLabel(ext);

    if (fromExt !== null) {
        return {
            label: fromExt,
            family: EXTENSION_FAMILY.get(ext) ?? familyFromMime(m),
        };
    }

    const subtype = m.split(';')[0].split('/')[1] ?? '';

    if (subtype === '' || subtype === 'octet-stream') {
        return null;
    }

    const label =
        SUBTYPE_LABELS[subtype] ??
        meaningfulLabel(subtype.replace(/^x-/, '').replace(/\+.*$/, ''));

    return label === null ? null : { label, family: familyFromMime(m) };
}

/**
 * Colours of a type badge: a solid fill in the light theme, a pale fill
 * with dark text in the dark one (as the Material tokens do).
 */
const TYPE_BADGE_CLASSES: Record<FileTypeFamily, string> = {
    document: 'bg-error text-on-error',
    word: 'bg-blue-700 text-white dark:bg-blue-300 dark:text-blue-950',
    sheet: 'bg-green-700 text-white dark:bg-green-300 dark:text-green-950',
    slides: 'bg-orange-700 text-white dark:bg-orange-300 dark:text-orange-950',
    image: 'bg-teal-700 text-white dark:bg-teal-300 dark:text-teal-950',
    video: 'bg-purple-700 text-white dark:bg-purple-300 dark:text-purple-950',
    audio: 'bg-pink-700 text-white dark:bg-pink-300 dark:text-pink-950',
    archive:
        'bg-amber-400 text-amber-950 dark:bg-amber-300 dark:text-amber-950',
    code: 'bg-slate-600 text-white dark:bg-slate-300 dark:text-slate-900',
    app: 'bg-emerald-900 text-white dark:bg-emerald-500 dark:text-emerald-950',
    other: 'bg-surface-container-highest text-on-surface-variant',
};

export function fileTypeBadgeClass(family: FileTypeFamily): string {
    return TYPE_BADGE_CLASSES[family];
}

/**
 * Surface and glyph colours of a file tile without a preview: a pale wash
 * of the family colour (the badge's hue) and a glyph in its strong tone.
 */
const TYPE_TINT_CLASSES: Record<FileTypeFamily, string> = {
    document: 'bg-error/10 text-error',
    word: 'bg-blue-500/12 text-blue-700 dark:bg-blue-400/14 dark:text-blue-300',
    sheet: 'bg-green-500/12 text-green-700 dark:bg-green-400/14 dark:text-green-300',
    slides: 'bg-orange-500/12 text-orange-700 dark:bg-orange-400/14 dark:text-orange-300',
    image: 'bg-teal-500/12 text-teal-700 dark:bg-teal-400/14 dark:text-teal-300',
    video: 'bg-purple-500/12 text-purple-700 dark:bg-purple-400/14 dark:text-purple-300',
    audio: 'bg-pink-500/12 text-pink-700 dark:bg-pink-400/14 dark:text-pink-300',
    archive:
        'bg-amber-400/16 text-amber-700 dark:bg-amber-300/14 dark:text-amber-300',
    code: 'bg-slate-500/12 text-slate-700 dark:bg-slate-300/12 dark:text-slate-300',
    app: 'bg-emerald-600/12 text-emerald-800 dark:bg-emerald-400/14 dark:text-emerald-300',
    other: 'bg-surface-container-high text-on-surface-variant',
};

export function fileTypeTintClass(family: FileTypeFamily): string {
    return TYPE_TINT_CLASSES[family];
}

/**
 * Whether the type badge is worth showing on a grid tile: photos and
 * videos speak for themselves, everything else is told apart by its type.
 */
export function badgeOnTile(family: FileTypeFamily): boolean {
    return family !== 'image' && family !== 'video';
}

/** Length of a video as 0:42, 12:05 or 1:02:09; '' when unknown. */
export function formatDuration(seconds: number | null | undefined): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds) ||
        seconds < 0
    ) {
        return '';
    }

    const total = Math.round(seconds);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const ss = String(s).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
}
