import { createI18n } from 'vue-i18n';

export type Locale = 'en' | 'it';

type MessageTree = { [key: string]: string | MessageTree };

/**
 * Messages live in one JSON file per namespace and locale:
 * `locales/<locale>/<namespace>.json`. The file name is the top-level key,
 * so `locales/it/files.json` holds everything under `files.*`. A package
 * that needs new strings adds (or owns) a namespace file in BOTH locales;
 * `npm run i18n:check` fails when the two key sets differ.
 */
const namespaceFiles = import.meta.glob<MessageTree>('./locales/*/*.json', {
    eager: true,
    import: 'default',
});

function buildMessages(
    files: Record<string, MessageTree>,
): Record<Locale, MessageTree> {
    const messages: Record<Locale, MessageTree> = { en: {}, it: {} };

    for (const [path, tree] of Object.entries(files)) {
        const match = path.match(/\/locales\/([^/]+)\/([^/]+)\.json$/);

        if (!match) {
            continue;
        }

        const [, locale, namespace] = match;

        if (locale === 'en' || locale === 'it') {
            messages[locale][namespace] = tree;
        }
    }

    return messages;
}

export const supportedLocales: { value: Locale; label: string }[] = [
    { value: 'en', label: 'English' },
    { value: 'it', label: 'Italiano' },
];

// The locale below is a placeholder only: `applyLocale()` overwrites it from
// the `locale` Inertia shared prop (resolved server-side from a cookie) on
// every render, SSR and client alike, before anything is painted. Detecting
// it here from localStorage/navigator would make it depend on client-only
// APIs that don't exist during SSR, causing hydration mismatches.
export const i18n = createI18n({
    legacy: false,
    locale: 'en',
    fallbackLocale: 'en',
    messages: buildMessages(namespaceFiles),
});

/**
 * Apply a locale to the running app without persisting it. Used to sync the
 * i18n instance with the server-resolved locale on every SSR/client render.
 */
export function applyLocale(locale: Locale): void {
    i18n.global.locale.value = locale;

    if (typeof document !== 'undefined') {
        document.documentElement.lang = locale;
    }
}

/**
 * Explicit user action (language switcher): persists the choice in a cookie
 * so subsequent requests (including SSR) resolve to the same locale.
 */
export function setLocale(locale: Locale): void {
    applyLocale(locale);

    if (typeof document !== 'undefined') {
        document.cookie = `locale=${locale};path=/;max-age=${365 * 24 * 60 * 60};SameSite=Lax`;
    }
}
