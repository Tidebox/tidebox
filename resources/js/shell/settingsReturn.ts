/**
 * Settings open as a modal over the app: closing it goes back to the page
 * it was opened from. AppLayout records every page that is not a settings
 * page; the settings modal (layouts/settings/Layout.vue) returns there, or
 * to the files when settings were opened directly.
 */
const KEY = 'tidebox.settingsReturn';

export function isSettingsUrl(url: string): boolean {
    return /^\/settings(\/|$|\?)/.test(
        new URL(url, window.location.origin).pathname,
    );
}

export function rememberPage(url: string): void {
    if (isSettingsUrl(url)) {
        return;
    }

    try {
        sessionStorage.setItem(KEY, url);
    } catch {
        // Private mode: closing falls back to the files.
    }
}

export function settingsReturnUrl(): string {
    try {
        return sessionStorage.getItem(KEY) ?? '/files';
    } catch {
        return '/files';
    }
}
