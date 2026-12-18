/**
 * The colours and icons a folder can be given. The same lists live on the
 * server (app/Support/FolderAppearance.php, the validation) and in the
 * Android app: add a value to all of them together. Colours are design
 * system roles (--cs-folder-<name> in app.css), icons Material Symbols.
 */

export const FOLDER_COLORS = [
    'red',
    'orange',
    'amber',
    'green',
    'teal',
    'blue',
    'indigo',
    'purple',
    'pink',
    'grey',
] as const;

export type FolderColor = (typeof FOLDER_COLORS)[number];

export const FOLDER_ICONS = [
    'work',
    'school',
    'home',
    'favorite',
    'star',
    'photo_camera',
    'music_note',
    'movie',
    'description',
    'receipt_long',
    'account_balance',
    'savings',
    'code',
    'sports_esports',
    'flight',
    'pets',
    'lock',
    'inventory_2',
] as const;

export type FolderIcon = (typeof FOLDER_ICONS)[number];

// Literal class names, so Tailwind finds them when it scans this file.
const TEXT: Record<FolderColor, string> = {
    red: 'text-folder-red',
    orange: 'text-folder-orange',
    amber: 'text-folder-amber',
    green: 'text-folder-green',
    teal: 'text-folder-teal',
    blue: 'text-folder-blue',
    indigo: 'text-folder-indigo',
    purple: 'text-folder-purple',
    pink: 'text-folder-pink',
    grey: 'text-folder-grey',
};

const FILL: Record<FolderColor, string> = {
    red: 'bg-folder-red',
    orange: 'bg-folder-orange',
    amber: 'bg-folder-amber',
    green: 'bg-folder-green',
    teal: 'bg-folder-teal',
    blue: 'bg-folder-blue',
    indigo: 'bg-folder-indigo',
    purple: 'bg-folder-purple',
    pink: 'bg-folder-pink',
    grey: 'bg-folder-grey',
};

const TINT: Record<FolderColor, string> = {
    red: 'bg-folder-red/10',
    orange: 'bg-folder-orange/10',
    amber: 'bg-folder-amber/10',
    green: 'bg-folder-green/10',
    teal: 'bg-folder-teal/10',
    blue: 'bg-folder-blue/10',
    indigo: 'bg-folder-indigo/10',
    purple: 'bg-folder-purple/10',
    pink: 'bg-folder-pink/10',
    grey: 'bg-folder-grey/10',
};

/** A value the server sent, or null when it is not one this build knows. */
export function folderColor(value: unknown): FolderColor | null {
    return FOLDER_COLORS.find((color) => color === value) ?? null;
}

export function folderIcon(value: unknown): FolderIcon | null {
    return FOLDER_ICONS.find((icon) => icon === value) ?? null;
}

/** Text colour of a folder glyph; the primary colour by default. */
export function folderTextClass(value: unknown): string {
    const color = folderColor(value);

    return color ? TEXT[color] : 'text-primary';
}

/** Solid fill (colour swatches). */
export function folderFillClass(value: unknown): string {
    const color = folderColor(value);

    return color ? FILL[color] : 'bg-primary';
}

/** The light wash behind a folder tile's glyph. */
export function folderTintClass(value: unknown): string {
    const color = folderColor(value);

    return color ? TINT[color] : 'bg-primary/10';
}

/**
 * Words in a folder name that suggest what it holds, Italian and English.
 * A word ending in "*" matches the start of a word in the name ("fattur*"
 * matches "Fatture" and "fatturazione"), any other word only a whole word.
 * The first rule with a match wins, so the more specific ones come first.
 */
const RULES: readonly {
    color: FolderColor;
    icon: FolderIcon;
    words: readonly string[];
}[] = [
    {
        color: 'amber',
        icon: 'receipt_long',
        words: [
            'fattur*',
            'bollett*',
            'ricevut*',
            'scontrin*',
            'invoice*',
            'receipt*',
            'bills',
            'bill',
            'spese',
        ],
    },
    {
        color: 'green',
        icon: 'account_balance',
        words: [
            'banca',
            'banche',
            'bank*',
            'conto',
            'conti',
            'estratt*',
            'mutuo',
            'tasse',
            'tax*',
            'f24',
            '730',
            'fisco',
            'fiscal*',
            'inps',
            'stipend*',
            'payslip*',
            'busta',
            'buste',
        ],
    },
    {
        color: 'green',
        icon: 'savings',
        words: [
            'risparm*',
            'saving*',
            'investiment*',
            'invest*',
            'budget*',
            'finanz*',
            'financ*',
            'soldi',
            'money',
        ],
    },
    {
        color: 'pink',
        icon: 'photo_camera',
        words: [
            'foto',
            'photo*',
            'immagin*',
            'image*',
            'picture*',
            'pics',
            'camera',
            'dcim',
            'screenshot*',
            'wallpaper*',
            'sfondi',
            'scatti',
            'selfie*',
        ],
    },
    {
        color: 'purple',
        icon: 'movie',
        words: [
            'video*',
            'film*',
            'movie*',
            'serie',
            'series',
            'clip*',
            'registrazion*',
            'recording*',
            'tv',
        ],
    },
    {
        color: 'red',
        icon: 'music_note',
        words: [
            'music*',
            'brani',
            'canzon*',
            'song*',
            'podcast*',
            'audio*',
            'playlist*',
            'mp3',
            'dischi',
        ],
    },
    {
        color: 'teal',
        icon: 'flight',
        words: [
            'viagg*',
            'travel*',
            'vacanz*',
            'holiday*',
            'trip*',
            'ferie',
            'voli',
            'flight*',
            'gita',
            'gite',
        ],
    },
    {
        color: 'indigo',
        icon: 'school',
        words: [
            'scuol*',
            'school*',
            'universit*',
            'uni',
            'studi*',
            'study',
            'corso',
            'corsi',
            'course*',
            'lezion*',
            'lesson*',
            'esam*',
            'exam*',
            'tesi',
            'thesis',
            'appunti',
            'notes',
            'master',
        ],
    },
    {
        color: 'blue',
        icon: 'work',
        words: [
            'lavor*',
            'work*',
            'ufficio',
            'office',
            'client*',
            'aziend*',
            'company',
            'business',
            'contratt*',
            'contract*',
            'job*',
            'cv',
            'curriculum',
            'resume',
        ],
    },
    {
        color: 'teal',
        icon: 'code',
        words: [
            'codic*',
            'code',
            'coding',
            'src',
            'source*',
            'dev',
            'develop*',
            'svilupp*',
            'git',
            'script*',
            'repo*',
            'progett*',
            'project*',
        ],
    },
    {
        color: 'orange',
        icon: 'home',
        words: [
            'casa',
            'home',
            'famigli*',
            'family',
            'affitt*',
            'rent',
            'condomini*',
            'utenz*',
            'house',
        ],
    },
    {
        color: 'orange',
        icon: 'pets',
        words: [
            'animal*',
            'pet',
            'pets',
            'cane',
            'cani',
            'gatto',
            'gatti',
            'dog*',
            'cat',
            'cats',
            'veterinar*',
        ],
    },
    {
        color: 'red',
        icon: 'favorite',
        words: [
            'ricord*',
            'memori*',
            'amore',
            'love',
            'matrimonio',
            'wedding',
            'bambin*',
            'figli*',
            'kids',
            'baby',
            'compleann*',
            'birthday*',
            'salute',
            'health',
            'medic*',
        ],
    },
    {
        color: 'indigo',
        icon: 'sports_esports',
        words: [
            'gioc*',
            'giochi',
            'game*',
            'gaming',
            'steam',
            'salvataggi',
            'saves',
            'roms',
        ],
    },
    {
        color: 'grey',
        icon: 'lock',
        words: [
            'privat*',
            'segret*',
            'secret*',
            'password*',
            'personal*',
            'riservat*',
            'confidential',
            'chiavi',
            'keys',
            'identit*',
        ],
    },
    {
        color: 'blue',
        icon: 'description',
        words: [
            'document*',
            'docs',
            'doc',
            'pdf',
            'cartacc*',
            'moduli',
            'modulistica',
            'forms',
            'certificat*',
            'letter*',
            'papers',
            'scansion*',
            'scan*',
            'pratich*',
        ],
    },
    {
        color: 'grey',
        icon: 'inventory_2',
        words: [
            'archivi*',
            'archive*',
            'backup*',
            'vecchi*',
            'old',
            'storico',
            'history',
            'varie',
            'misc',
        ],
    },
    {
        color: 'amber',
        icon: 'star',
        words: ['preferit*', 'important*', 'favorit*', 'top', 'best'],
    },
];

function words(name: string): string[] {
    return name
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter(Boolean);
}

/**
 * A colour and icon that fit a folder name ("Bollette 2026" → amber,
 * receipts), or null when nothing in the name says what the folder holds.
 */
export function suggestAppearance(
    name: string,
): { color: FolderColor; icon: FolderIcon } | null {
    const tokens = words(name);

    if (tokens.length === 0) {
        return null;
    }

    for (const rule of RULES) {
        const hit = rule.words.some((word) =>
            word.endsWith('*')
                ? tokens.some((token) => token.startsWith(word.slice(0, -1)))
                : tokens.includes(word),
        );

        if (hit) {
            return { color: rule.color, icon: rule.icon };
        }
    }

    return null;
}
