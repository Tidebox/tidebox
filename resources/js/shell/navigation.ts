/**
 * Sidebar navigation registry.
 *
 * Every file in `resources/js/shell/nav/*.ts` default-exports one entry (or
 * an array of entries) and is picked up here with `import.meta.glob`, so a
 * package adds a sidebar link by adding a file and never edits the sidebar
 * or another package's file:
 *
 *     // resources/js/shell/nav/recent.ts
 *     import type { ShellNavEntry } from '@/shell/navigation';
 *
 *     const entry: ShellNavEntry = {
 *         key: 'recent',
 *         labelKey: 'search.recent',
 *         icon: 'schedule',
 *         href: '/search?sort=newest',
 *         order: 150,
 *     };
 *
 *     export default entry;
 */
export type ShellNavEntry = {
    /** Stable identifier, unique across all nav files. */
    key: string;
    /** vue-i18n key of the label, e.g. `nav.files`. */
    labelKey: string;
    /** Material Symbols ligature name. */
    icon: string;
    /** Link target inside the application; may carry a query string. */
    href: string;
    /** Position in the sidebar, lower comes first (core uses 100, 200, ...). */
    order: number;
    /**
     * When the entry is highlighted. Without it the entry is active on its
     * own path and everything below it, provided every query parameter of
     * `href` is present in the current URL. A string (or list of strings)
     * is a path prefix; a function receives the current URL.
     */
    match?: string | string[] | ((url: URL) => boolean);
};

const modules = import.meta.glob<ShellNavEntry | ShellNavEntry[] | undefined>(
    './nav/*.ts',
    { eager: true, import: 'default' },
);

// Only used to parse application-relative URLs; the origin never matters.
const BASE = 'http://localhost';

function isEntry(value: unknown): value is ShellNavEntry {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const entry = value as Record<string, unknown>;

    return (
        typeof entry.key === 'string' &&
        typeof entry.labelKey === 'string' &&
        typeof entry.icon === 'string' &&
        typeof entry.href === 'string' &&
        typeof entry.order === 'number'
    );
}

function collect(): ShellNavEntry[] {
    const byKey = new Map<string, ShellNavEntry>();

    // Sorted by file name so the result does not depend on the bundler.
    for (const path of Object.keys(modules).sort()) {
        const exported = modules[path];

        for (const entry of Array.isArray(exported) ? exported : [exported]) {
            if (!isEntry(entry)) {
                if (import.meta.env.DEV) {
                    console.warn(`[shell/nav] ${path}: not a nav entry`, entry);
                }

                continue;
            }

            if (byKey.has(entry.key) && import.meta.env.DEV) {
                console.warn(
                    `[shell/nav] ${path}: duplicate key "${entry.key}"`,
                );
            }

            byKey.set(entry.key, entry);
        }
    }

    return [...byKey.values()].sort(
        (a, b) => a.order - b.order || a.key.localeCompare(b.key),
    );
}

/** All sidebar entries, in display order. */
export const shellNavEntries: readonly ShellNavEntry[] = collect();

function underPath(pathname: string, prefix: string): boolean {
    const base = prefix.length > 1 ? prefix.replace(/\/+$/, '') : prefix;

    return (
        pathname === base ||
        pathname.startsWith(base === '/' ? '/' : `${base}/`)
    );
}

/** Whether `entry` is the current section for the Inertia `page.url`. */
export function isNavEntryActive(
    entry: ShellNavEntry,
    currentUrl: string,
): boolean {
    let current: URL;
    let target: URL;

    try {
        current = new URL(currentUrl, BASE);
        target = new URL(entry.href, BASE);
    } catch {
        return false;
    }

    if (typeof entry.match === 'function') {
        return entry.match(current);
    }

    if (entry.match !== undefined) {
        const prefixes = Array.isArray(entry.match)
            ? entry.match
            : [entry.match];

        return prefixes.some((prefix) => underPath(current.pathname, prefix));
    }

    if (!underPath(current.pathname, target.pathname)) {
        return false;
    }

    for (const [name, value] of target.searchParams) {
        if (current.searchParams.get(name) !== value) {
            return false;
        }
    }

    return true;
}
