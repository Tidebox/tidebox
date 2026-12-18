/**
 * Shapes of the props shared with every page by
 * app/Http/Middleware/HandleInertiaRequests.php. Keep the two in sync.
 */
import type { Locale } from '@/i18n';
import type { AvatarLook, User } from '@/types/auth';
import type { Appearance } from '@/types/ui';

/** Runtime switches of the single-owner installation. */
export type SharedFeatures = {
    registration: boolean;
    passwordReset: boolean;
};

/**
 * Storage usage of the signed-in user. Lazy on the server: a partial reload
 * that does not ask for `storage` keeps the previous value.
 */
export type SharedStorage = {
    used: number;
    formatted: string;
    /** 0 means no quota. */
    quota: number;
    quota_formatted: string | null;
    percent: number;
    /** Bytes that can still be stored (quota left, capped by free disk space); null when unknown. */
    free: number | null;
    free_formatted: string | null;
};

export type FileViewMode = 'grid' | 'list';
export type FileSortKey = 'name' | 'size' | 'date';
export type SortDirection = 'asc' | 'desc';

/**
 * File manager preferences, read on the server from the plain cookies
 * `files_view` ("grid" | "list") and `files_sort` ("<sort>:<dir>", for
 * example "date:desc").
 */
export type FilePrefs = {
    view: FileViewMode;
    sort: FileSortKey;
    dir: SortDirection;
};

export type SharedLimits = {
    /** Largest text file the owner's editor loads, in bytes. */
    editorMaxBytes: number;
};

/** A starred folder in the sidebar's quick access. */
export type QuickAccessFolder = {
    id: string;
    name: string;
    color: string | null;
    icon: string | null;
    /** Name of the containing folder, null at the root. */
    parent: string | null;
};

export type SharedProps = {
    name: string;
    locale: Locale;
    appearance: Appearance;
    auth: { user: User | null; avatar?: AvatarLook | null };
    features: SharedFeatures;
    storage: SharedStorage;
    filePrefs: FilePrefs;
    limits: SharedLimits;
    sidebarOpen: boolean;
    /** Starred folders, by name (at most 8). */
    quickAccess?: QuickAccessFolder[];
    /** The account's colour palette (null: the built-in one). */
    palette?: { name: string; seed: string } | null;
};
