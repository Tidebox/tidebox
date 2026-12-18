import { isAxiosError } from 'axios';

/** Permission of a public link ('upload' is for folders only). */
export type SharePermission = 'view' | 'download' | 'upload';

/** The shared item as the owner's share endpoints describe it. */
export interface ShareFile {
    id: string;
    name: string;
    type: 'file' | 'folder';
    mime_type: string | null;
    parent_id: string | null;
    is_trashed: boolean;
}

/** One public link, as SharesController::row() sends it. */
export interface ShareLink {
    id: string;
    token: string;
    permission: SharePermission;
    expires_at: string | null;
    is_expired: boolean;
    has_password: boolean;
    access_count: number;
    /** Files visitors stored through the link (upload links). */
    uploads_count: number;
    url: string;
    created_at: string | null;
    updated_at: string | null;
    file: ShareFile | null;
}

/** GET /files/{file}/shares */
export interface FileSharesResponse {
    file: {
        id: string;
        name: string;
        type: 'file' | 'folder';
        is_trashed: boolean;
    };
    shares: ShareLink[];
    upload_available: boolean;
}

/** Body of POST /shares (with file_id) and PATCH /shares/{share}. */
export type SharePayload = {
    permission?: SharePermission;
    password?: string;
    remove_password?: boolean;
    expires_at?: string | null;
};

/** 'keep' leaves the stored expiry alone (edit only). */
export type ExpiryChoice = 'keep' | 'never' | '1d' | '7d' | '30d' | 'custom';

export const EXPIRY_PRESETS: {
    value: Exclude<ExpiryChoice, 'keep'>;
    days?: number;
}[] = [
    { value: 'never' },
    { value: '1d', days: 1 },
    { value: '7d', days: 7 },
    { value: '30d', days: 30 },
    { value: 'custom' },
];

const DAY_MS = 24 * 60 * 60 * 1000;

export type ExpiryResult =
    | { ok: true; omit: true }
    | { ok: true; omit: false; value: string | null }
    | { ok: false; error: 'expiryInvalid' | 'expiryPast' };

/**
 * The expires_at value to send for a choice. The custom field holds local
 * wall-clock time ('2030-01-01T18:00' from an input type=datetime-local);
 * `new Date()` reads that form as local time, and toISOString() turns it
 * into the UTC instant the server stores. 'keep' sends nothing, 'never'
 * sends an explicit null.
 */
export function expiryForServer(
    choice: ExpiryChoice,
    custom: string,
    now: number = Date.now(),
): ExpiryResult {
    if (choice === 'keep') {
        return { ok: true, omit: true };
    }

    if (choice === 'never') {
        return { ok: true, omit: false, value: null };
    }

    if (choice === 'custom') {
        const trimmed = custom.trim();
        const date = new Date(trimmed);

        if (!trimmed || Number.isNaN(date.getTime())) {
            return { ok: false, error: 'expiryInvalid' };
        }

        if (date.getTime() <= now) {
            return { ok: false, error: 'expiryPast' };
        }

        return { ok: true, omit: false, value: date.toISOString() };
    }

    const preset = EXPIRY_PRESETS.find((item) => item.value === choice);

    return {
        ok: true,
        omit: false,
        value: new Date(now + (preset?.days ?? 1) * DAY_MS).toISOString(),
    };
}

function pad(value: number): string {
    return String(value).padStart(2, '0');
}

/**
 * A datetime-local value ('YYYY-MM-DDTHH:mm', local time) for an instant.
 * Empty for a missing or invalid value.
 */
export function toLocalInput(value: string | number | Date | null): string {
    if (value === null) {
        return '';
    }

    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return (
        `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
        `T${pad(date.getHours())}:${pad(date.getMinutes())}`
    );
}

/**
 * Copy text to the clipboard. Outside a secure context (plain http on the
 * LAN) there is no clipboard API, so a hidden selection copy is tried.
 */
export async function copyText(text: string): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        // Fall through to the selection copy.
    }

    const field = document.createElement('textarea');

    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.top = '0';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.select();

    let ok = false;

    try {
        ok = document.execCommand('copy');
    } catch {
        ok = false;
    }

    field.remove();

    return ok;
}

/** Field errors of a 422 answer, first message per field. */
export function validationErrors(
    error: unknown,
): Record<string, string> | null {
    if (!isAxiosError(error) || error.response?.status !== 422) {
        return null;
    }

    const raw = (error.response.data as { errors?: Record<string, unknown> })
        ?.errors;
    const result: Record<string, string> = {};

    for (const [field, messages] of Object.entries(raw ?? {})) {
        const first = Array.isArray(messages) ? messages[0] : messages;

        if (typeof first === 'string') {
            result[field] = first;
        }
    }

    return result;
}

/** i18n key (sharing.errors.*) for a failed request that is not a 422. */
export function requestErrorKey(error: unknown): string {
    if (isAxiosError(error)) {
        const status = error.response?.status;

        if (status === 403) {
            return 'sharing.errors.forbidden';
        }

        if (status === 404) {
            return 'sharing.errors.notFound';
        }

        if (status === 419) {
            return 'sharing.errors.sessionExpired';
        }

        if (!error.response) {
            return 'sharing.errors.offline';
        }
    }

    return 'sharing.errors.generic';
}

/** An account of this server an item is shared with (a FileGrant). */
export interface PersonGrant {
    id: string;
    permission: 'view' | 'edit';
    created_at: string | null;
    user: { id: number; name: string; email: string; active: boolean };
}

/** An account the owner can share with (GET /sharing/people). */
export interface PersonCandidate {
    id: number;
    name: string;
    email: string;
}

/** First letter of a name for the round avatar, '?' when empty. */
export function personInitial(name: string, email = ''): string {
    const source = (name || email).trim();

    return source ? source.charAt(0).toLocaleUpperCase() : '?';
}
