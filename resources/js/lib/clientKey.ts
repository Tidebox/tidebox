/**
 * "<browser>:<tab>": who this tab is when it uploads (sent with every
 * upload request in X-Tidebox-Client, see App\Services\UploadSource)
 * and when it asks what the other clients are doing (GET /activity
 * leaves this tab's own uploads out: its upload panel shows them).
 *
 * The browser part is kept in localStorage (the same for every tab of
 * this browser), the tab part in sessionStorage (it survives a reload, so
 * an upload resumed after one is still this tab's). Either falls back to
 * memory when storage is blocked.
 */
const BROWSER_KEY = 'cloudspace.client.browser';
const TAB_KEY = 'cloudspace.client.tab';

let cached: string | null = null;

function randomId(): string {
    const bytes = new Uint8Array(12);
    crypto.getRandomValues(bytes);

    return Array.from(bytes, (b) => b.toString(36).padStart(2, '0'))
        .join('')
        .slice(0, 20);
}

function stored(storage: () => Storage, key: string): string {
    try {
        const value = storage().getItem(key);

        if (value && /^[A-Za-z0-9_-]{8,36}$/.test(value)) {
            return value;
        }

        const fresh = randomId();
        storage().setItem(key, fresh);

        return fresh;
    } catch {
        return randomId();
    }
}

export const CLIENT_HEADER = 'X-Tidebox-Client';

export function clientKey(): string {
    if (cached === null) {
        cached = `${stored(() => localStorage, BROWSER_KEY)}:${stored(() => sessionStorage, TAB_KEY)}`;
    }

    return cached;
}
