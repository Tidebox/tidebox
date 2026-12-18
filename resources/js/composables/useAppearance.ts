import axios from 'axios';
import type { ComputedRef, Ref } from 'vue';
import { computed, onMounted, ref } from 'vue';
import type { Appearance, ResolvedAppearance } from '@/types';

export type { Appearance, ResolvedAppearance };

export type UseAppearanceReturn = {
    appearance: Ref<Appearance>;
    resolvedAppearance: ComputedRef<ResolvedAppearance>;
    updateAppearance: (value: Appearance) => void;
};

/**
 * Apply an appearance to the page. The inline script in app.blade.php owns
 * the `dark` class: it derives it from `data-appearance` on <html> (and,
 * for "system", from prefers-color-scheme, following changes live). This
 * only changes the attribute; the class follows on the same tick. The
 * class is also set here directly so the change does not wait for the
 * script's observer.
 */
export function updateTheme(value: Appearance): void {
    if (typeof window === 'undefined') {
        return;
    }

    const root = document.documentElement;
    const dark =
        value === 'dark' ||
        (value === 'system' &&
            window.matchMedia('(prefers-color-scheme: dark)').matches);

    root.dataset.appearance = value;
    root.classList.toggle('dark', dark);
}

const setCookie = (name: string, value: string, days = 365) => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;

    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const prefersDark = (): boolean => {
    if (typeof window === 'undefined') {
        return false;
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches;
};

/**
 * Bring the page in line with the server-resolved appearance (the cookie)
 * once the app starts. The cookie is the only stored preference: the copy
 * the starter kit kept in localStorage is dropped, because localStorage is
 * per origin and the cookie per host, so the two could disagree (the same
 * server on two ports) and flip the theme after the first paint.
 */
export function initializeTheme(value: Appearance): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        localStorage.removeItem('appearance');
    } catch {
        // Storage can be unavailable (private mode): nothing to clean.
    }

    updateTheme(value);
}

// The value below is a placeholder only: `applyAppearance()` overwrites it
// from the `appearance` Inertia shared prop (resolved server-side from a
// cookie) on every render, SSR and client alike, before anything is
// painted -- see app.ts. Correcting it later from localStorage inside
// onMounted (client-only) would make components like AppearanceTabs render
// the wrong active option for a frame after hydration, on both the initial
// paint and (if read eagerly, outside onMounted) as an actual SSR/client
// hydration mismatch -- the same class of bug `applyLocale()` fixes for
// `@/i18n`.
const appearance = ref<Appearance>('system');

// Tracks the OS-level color-scheme preference used to resolve 'system'.
// Starts `false`, matching what the server can render (it can never know
// the visitor's OS preference), and is corrected once mounted. Resolving
// it eagerly via `prefersDark()` at setup/render time would diverge
// between SSR (always false) and the client's first render (real browser
// value), which would hydration-mismatch any consumer of
// `resolvedAppearance`.
const systemPrefersDark = ref(false);

/**
 * Apply a server-resolved appearance to the running app without persisting
 * it. Used to sync the reactive `appearance` ref with the `appearance`
 * Inertia shared prop on every SSR/client render, the same way
 * `applyLocale()` syncs the i18n locale.
 */
export function applyAppearance(value: Appearance): void {
    appearance.value = value;
}

let followingSystem = false;

/** Until when a choice made here is still being saved (ms since epoch). */
let savingUntil = 0;

const isAppearance = (value: unknown): value is Appearance =>
    value === 'light' || value === 'dark' || value === 'system';

/**
 * Follow the theme of the account when it was changed elsewhere (another
 * browser, the Android app): the activity poll brings it every few seconds.
 * A choice made in this tab a moment ago wins until it is saved.
 */
export function followAccountAppearance(value: unknown): void {
    if (
        !isAppearance(value) ||
        value === appearance.value ||
        Date.now() < savingUntil
    ) {
        return;
    }

    appearance.value = value;
    setCookie('appearance', value);
    updateTheme(value);
}

export function useAppearance(): UseAppearanceReturn {
    onMounted(() => {
        systemPrefersDark.value = prefersDark();

        // Keep `resolvedAppearance` live when the OS switches while the
        // page is open (the inline script does the same for the class).
        if (!followingSystem) {
            followingSystem = true;
            window
                .matchMedia('(prefers-color-scheme: dark)')
                .addEventListener('change', (event) => {
                    systemPrefersDark.value = event.matches;
                });
        }
    });

    const resolvedAppearance = computed<ResolvedAppearance>(() => {
        if (appearance.value === 'system') {
            return systemPrefersDark.value ? 'dark' : 'light';
        }

        return appearance.value;
    });

    function updateAppearance(value: Appearance) {
        appearance.value = value;

        // Saved on the account (shared with the other browsers and the
        // Android app) and in the cookie, for the first paint of every page.
        setCookie('appearance', value);

        updateTheme(value);

        savingUntil = Date.now() + 15_000;
        axios
            .put('/settings/appearance', { appearance: value })
            .catch(() => {
                // Signed out or offline: the cookie keeps it for this browser.
            })
            .finally(() => {
                savingUntil = Date.now() + 1_000;
            });
    }

    return {
        appearance,
        resolvedAppearance,
        updateAppearance,
    };
}
