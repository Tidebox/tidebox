import { isAxiosError } from 'axios';
import type { MailError } from './types';

/**
 * The reasons of App\Services\Mail\MailFailed, and what a request can add.
 * Written out in full so that npm run i18n:check sees every key.
 */
const REASON_KEYS: Record<string, string> = {
    not_configured: 'email.reasons.not_configured',
    unreachable: 'email.reasons.unreachable',
    tls: 'email.reasons.tls',
    auth: 'email.reasons.auth',
    rejected: 'email.reasons.rejected',
    busy: 'email.reasons.busy',
    failed: 'email.reasons.failed',
    throttled: 'email.reasons.throttled',
};

/** The i18n key of a reason code (email.reasons.failed when unknown). */
export function mailReasonKey(code: string | null | undefined): string {
    return code && Object.hasOwn(REASON_KEYS, code)
        ? REASON_KEYS[code]
        : 'email.reasons.failed';
}

/** What a failed request says: a reason, or the fields to correct. */
export function mailRequestError(error: unknown): {
    reason: MailError | null;
    fields: Record<string, string>;
    /** The password confirmation expired: open the page again. */
    confirm: boolean;
} {
    const none = { reason: null, fields: {}, confirm: false };

    if (!isAxiosError(error) || !error.response) {
        return { ...none, reason: { code: 'failed', message: '' } };
    }

    const { status, data } = error.response as {
        status: number;
        data?: {
            code?: unknown;
            message?: unknown;
            errors?: Record<string, string[]>;
        };
    };

    if (status === 423) {
        return { ...none, confirm: true };
    }

    if (status === 429) {
        return { ...none, reason: { code: 'throttled', message: '' } };
    }

    if (status === 422 && data?.errors) {
        return {
            ...none,
            fields: Object.fromEntries(
                Object.entries(data.errors).map(([field, messages]) => [
                    field,
                    messages[0] ?? '',
                ]),
            ),
        };
    }

    return {
        ...none,
        reason: {
            code: typeof data?.code === 'string' ? data.code : 'failed',
            message:
                typeof data?.code === 'string' &&
                typeof data.message === 'string'
                    ? data.message
                    : '',
        },
    };
}
