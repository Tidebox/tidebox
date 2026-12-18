import { usePage } from '@inertiajs/vue3';
import { computed, readonly, ref } from 'vue';
import type { Ref, WritableComputedRef } from 'vue';
import { defaultSortDirection } from '@/lib/files';
import type {
    FilePrefs,
    FileSortKey,
    FileViewMode,
    SortDirection,
} from '@/types/shared';

/**
 * View (grid / list) and sort preferences of the file manager, remembered
 * per device in two plain cookies:
 *
 *   files_view     "grid" | "list"
 *   files_sort     "<sort>:<dir>", e.g. "date:desc"
 *   files_density  "s" | "m" | "l" (size of the grid tiles)
 *
 * The server reads the same cookies into the shared `filePrefs` prop
 * (HandleInertiaRequests::filePrefs), so the values and their spelling must
 * stay in step with it. The density only matters to the browser: the server
 * does not read it.
 *
 * The state lives in this module, not in a component: the files page is
 * mounted again on every folder change, and the header buttons, the toolbar
 * menu and the page must all see one value.
 */

/** Size of the grid tiles: small, medium, large. */
export type GridDensity = 's' | 'm' | 'l';

export const GRID_DENSITIES: readonly GridDensity[] = ['s', 'm', 'l'];

const VIEW_COOKIE = 'files_view';
const DENSITY_COOKIE = 'files_density';
const SORT_COOKIE = 'files_sort';
const ONE_YEAR = 365 * 24 * 60 * 60;

const VIEWS: readonly FileViewMode[] = ['grid', 'list'];
const SORTS: readonly FileSortKey[] = ['name', 'size', 'date'];
const DIRECTIONS: readonly SortDirection[] = ['asc', 'desc'];

const DEFAULTS: FilePrefs = { view: 'grid', sort: 'name', dir: 'asc' };

const view = ref<FileViewMode>(DEFAULTS.view);
const sort = ref<FileSortKey>(DEFAULTS.sort);
const dir = ref<SortDirection>(DEFAULTS.dir);
const density = ref<GridDensity>('m');

let loaded = false;

function isView(value: unknown): value is FileViewMode {
    return VIEWS.includes(value as FileViewMode);
}

function isDensity(value: unknown): value is GridDensity {
    return GRID_DENSITIES.includes(value as GridDensity);
}

function isSort(value: unknown): value is FileSortKey {
    return SORTS.includes(value as FileSortKey);
}

function isDirection(value: unknown): value is SortDirection {
    return DIRECTIONS.includes(value as SortDirection);
}

function readCookie(name: string): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const prefix = `${name}=`;
    const entry = document.cookie
        .split(';')
        .map((part) => part.trim())
        .find((part) => part.startsWith(prefix));

    if (!entry) {
        return null;
    }

    const raw = entry.slice(prefix.length);

    try {
        return decodeURIComponent(raw).trim().toLowerCase();
    } catch {
        return raw.trim().toLowerCase();
    }
}

function writeCookie(name: string, value: string): void {
    if (typeof document === 'undefined') {
        return;
    }

    document.cookie = `${name}=${value};path=/;max-age=${ONE_YEAR};SameSite=Lax`;
}

/**
 * Cookies first, the shared prop second. The cookie is always current,
 * while the props of a page restored from the browser history can be the
 * ones of an earlier choice. Anything unexpected falls back to
 * grid / name / ascending, like on the server.
 */
function load(): void {
    let shared: Partial<Record<keyof FilePrefs, unknown>> = {};

    try {
        shared = (usePage().props.filePrefs as typeof shared | undefined) ?? {};
    } catch {
        // No page yet: the cookies and the defaults are enough.
    }

    const cookieView = readCookie(VIEW_COOKIE);

    if (isView(cookieView)) {
        view.value = cookieView;
    } else if (isView(shared.view)) {
        view.value = shared.view;
    }

    const cookieDensity = readCookie(DENSITY_COOKIE);

    if (isDensity(cookieDensity)) {
        density.value = cookieDensity;
    }

    const [cookieSort, cookieDir] = (readCookie(SORT_COOKIE) ?? '').split(':');

    if (isSort(cookieSort) && isDirection(cookieDir)) {
        sort.value = cookieSort;
        dir.value = cookieDir;
    } else if (isSort(shared.sort) && isDirection(shared.dir)) {
        sort.value = shared.sort;
        dir.value = shared.dir;
    }
}

function setView(mode: FileViewMode): void {
    if (!isView(mode) || mode === view.value) {
        return;
    }

    view.value = mode;
    writeCookie(VIEW_COOKIE, mode);
}

function setDensity(value: GridDensity): void {
    if (!isDensity(value) || value === density.value) {
        return;
    }

    density.value = value;
    writeCookie(DENSITY_COOKIE, value);
}

function setSort(key: FileSortKey, direction?: SortDirection): void {
    if (!isSort(key)) {
        return;
    }

    const next =
        direction && isDirection(direction)
            ? direction
            : key === sort.value
              ? dir.value
              : defaultSortDirection(key);

    if (key === sort.value && next === dir.value) {
        return;
    }

    sort.value = key;
    dir.value = next;
    writeCookie(SORT_COOKIE, `${key}:${next}`);
}

function setDirection(direction: SortDirection): void {
    setSort(sort.value, direction);
}

/**
 * What a click on a column header does: the active column flips its
 * direction, another column becomes active in its usual direction
 * (A to Z, largest first, newest first).
 */
function toggleSort(key: FileSortKey): void {
    if (key === sort.value) {
        setSort(key, dir.value === 'asc' ? 'desc' : 'asc');
    } else {
        setSort(key, defaultSortDirection(key));
    }
}

export interface UseFilePrefs {
    /** Writable: assigning stores the choice (same as setView). */
    view: WritableComputedRef<FileViewMode>;
    sort: Readonly<Ref<FileSortKey>>;
    dir: Readonly<Ref<SortDirection>>;
    density: Readonly<Ref<GridDensity>>;
    setView: (mode: FileViewMode) => void;
    /** Without a direction: keeps it for the active column, else the column's usual one. */
    setSort: (key: FileSortKey, direction?: SortDirection) => void;
    setDirection: (direction: SortDirection) => void;
    toggleSort: (key: FileSortKey) => void;
    setDensity: (value: GridDensity) => void;
}

const writableView = computed<FileViewMode>({
    get: () => view.value,
    set: setView,
});

export function useFilePrefs(): UseFilePrefs {
    if (!loaded) {
        loaded = true;
        load();
    }

    return {
        view: writableView,
        sort: readonly(sort),
        dir: readonly(dir),
        density: readonly(density),
        setView,
        setSort,
        setDirection,
        toggleSort,
        setDensity,
    };
}
