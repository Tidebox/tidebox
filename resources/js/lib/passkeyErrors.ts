/**
 * Turns the errors of `@laravel/passkeys` into a sentence in the reader's
 * language.
 *
 * The library (0.2.0) hands back a `PasskeyError` subclass with a fixed
 * English message: the class name tells which case it is. A plain
 * `PasskeyError` carries either the `message` of the server's JSON answer
 * (validation and auth failures, already localised by Laravel), the
 * fallback "Request failed with status N", or the message of a browser
 * error (fetch failing on a dead connection). Those are recognised here;
 * a server message nobody could recognise is shown as it is.
 */

type Translate = (key: string, values?: Record<string, unknown>) => string;

type PasskeyErrorLike = {
    name?: string;
    message?: string;
};

const STATUS_PATTERN = /^Request failed with status (\d+)$/;

// Messages of `fetch` failing before any answer (Chromium, Firefox, Safari).
const NETWORK_MESSAGES = [
    'Failed to fetch',
    'NetworkError when attempting to fetch resource.',
    'Load failed',
    'Network request failed',
];

function hostname(): string {
    return typeof globalThis.location?.hostname === 'string' &&
        globalThis.location.hostname !== ''
        ? globalThis.location.hostname
        : '?';
}

function forStatus(status: number, t: Translate): string {
    if (status === 419) {
        return t('auth.passkeys.errors.sessionExpired');
    }

    if (status === 429) {
        return t('auth.passkeys.errors.throttled');
    }

    return t('auth.passkeys.errors.requestFailed', { status });
}

export function passkeyErrorMessage(
    error: PasskeyErrorLike | null | undefined,
    fallback: string | null | undefined,
    t: Translate,
): string | null {
    if (!error && !fallback) {
        return null;
    }

    switch (error?.name) {
        case 'NotSupportedError':
            return t('auth.passkeys.errors.notSupported');
        case 'UserCancelledError':
            return t('auth.passkeys.errors.cancelled');
        case 'PasskeyExistsError':
            return t('auth.passkeys.errors.exists');
        case 'InvalidDomainError':
            return t('auth.passkeys.errors.invalidDomain', {
                domain: hostname(),
            });
    }

    const message = (error?.message ?? fallback ?? '').trim();

    const status = message.match(STATUS_PATTERN);

    if (status) {
        return forStatus(Number(status[1]), t);
    }

    if (message === 'CSRF token mismatch.' || message === 'Page Expired') {
        return t('auth.passkeys.errors.sessionExpired');
    }

    if (message === 'Too Many Attempts.') {
        return t('auth.passkeys.errors.throttled');
    }

    if (NETWORK_MESSAGES.includes(message)) {
        return t('auth.passkeys.errors.network');
    }

    if (message === '' || message === 'An unknown error occurred.') {
        return t('auth.passkeys.errors.unknown');
    }

    return message;
}
