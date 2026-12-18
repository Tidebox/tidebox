import { toast } from 'vue-sonner';
import { i18n } from '@/i18n';

/** Largest selection the server zips in one request (ZipController::MAX_ITEMS). */
export const ZIP_MAX_ITEMS = 500;

const t = (key: string, named?: Record<string, unknown>): string =>
    named === undefined ? i18n.global.t(key) : i18n.global.t(key, named);

/** The browser's IANA time zone, so the ZIP entries carry local times. */
export function browserTimeZone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone ?? '';
    } catch {
        return '';
    }
}

/** The address of a folder's ZIP download, entry times in the browser's zone. */
export function folderZipUrl(baseUrl: string): string {
    const tz = browserTimeZone();

    if (tz === '') {
        return baseUrl;
    }

    const separator = baseUrl.includes('?') ? '&' : '?';

    return `${baseUrl}${separator}tz=${encodeURIComponent(tz)}`;
}

async function csrfToken(): Promise<string> {
    const response = await fetch('/files/bulk-download/token', {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (!response.ok) {
        throw new Error(`token request failed: ${response.status}`);
    }

    const body: unknown = await response.json();
    const token =
        typeof body === 'object' && body !== null && 'token' in body
            ? (body as { token: unknown }).token
            : null;

    if (typeof token !== 'string' || token === '') {
        throw new Error('token missing');
    }

    return token;
}

function hiddenInput(form: HTMLFormElement, name: string, value: string): void {
    const input = document.createElement('input');

    input.type = 'hidden';
    input.name = name;
    input.value = value;
    form.appendChild(input);
}

let counter = 0;

/**
 * Download the given items as one ZIP (a single file comes as itself).
 *
 * The ids travel in the body of a POST form, not in the URL: 500 uuids do
 * not fit in a query string. The form targets a hidden iframe, so the page
 * never navigates away (no "leave the page?" prompt while an upload runs);
 * the browser hands the streamed response to its download manager. When
 * the server answers with a page instead of a file (an error, an expired
 * session), the iframe loads it and the user is told.
 */
export async function downloadAsZip(ids: string[]): Promise<void> {
    const unique = [...new Set(ids)];

    if (unique.length === 0) {
        return;
    }

    if (unique.length > ZIP_MAX_ITEMS) {
        toast.error(t('zip.tooMany', { max: ZIP_MAX_ITEMS }));

        return;
    }

    let token: string;

    try {
        token = await csrfToken();
    } catch {
        toast.error(t('zip.failed'));

        return;
    }

    const name = `cs-zip-download-${Date.now()}-${counter++}`;
    const frame = document.createElement('iframe');

    frame.name = name;
    frame.title = name;
    frame.setAttribute('aria-hidden', 'true');
    frame.tabIndex = -1;
    frame.style.display = 'none';

    frame.addEventListener('load', () => {
        // A download never renders a document; a page in the frame means
        // the server refused (validation, missing items, expired session).
        try {
            const doc = frame.contentDocument;

            if (
                doc &&
                doc.URL !== 'about:blank' &&
                doc.body !== null &&
                doc.body.childElementCount > 0
            ) {
                toast.error(t('zip.failed'));
                // Do not keep a second copy of the app running out of sight.
                window.setTimeout(() => frame.remove(), 0);
            }
        } catch {
            // Not readable: nothing to report.
        }
    });

    const form = document.createElement('form');

    form.method = 'post';
    form.action = '/files/bulk-download';
    form.target = name;
    form.style.display = 'none';

    hiddenInput(form, '_token', token);

    const tz = browserTimeZone();

    if (tz !== '') {
        hiddenInput(form, 'tz', tz);
    }

    for (const id of unique) {
        hiddenInput(form, 'ids[]', id);
    }

    document.body.appendChild(frame);
    document.body.appendChild(form);
    form.submit();

    toast(t('zip.starting'));

    window.setTimeout(() => form.remove(), 1000);

    // The download manager owns the transfer once the response has
    // started; the frame is only needed until then.
    window.setTimeout(() => frame.remove(), 10 * 60 * 1000);
}
