import { isAxiosError } from 'axios';
import type { ActionError } from './types';

/**
 * Reason codes with a text of their own, and its key: the codes of
 * App\Services\Backup\ResticException, plus what the controllers add.
 * Written out in full so that npm run i18n:check sees every key.
 */
const REASON_KEYS: Record<string, string> = {
    not_installed: 'backup.reasons.not_installed',
    repo_missing: 'backup.reasons.repo_missing',
    repo_changed: 'backup.reasons.repo_changed',
    locked: 'backup.reasons.locked',
    wrong_key: 'backup.reasons.wrong_key',
    disk_missing: 'backup.reasons.disk_missing',
    disk_unset: 'backup.reasons.disk_unset',
    no_space: 'backup.reasons.no_space',
    unreachable: 'backup.reasons.unreachable',
    auth_failed: 'backup.reasons.auth_failed',
    host_key_changed: 'backup.reasons.host_key_changed',
    stalled: 'backup.reasons.stalled',
    cancelled: 'backup.reasons.cancelled',
    check_failed: 'backup.reasons.check_failed',
    busy: 'backup.reasons.busy',
    dump_failed: 'backup.reasons.dump_failed',
    failed: 'backup.reasons.failed',
    invalid: 'backup.reasons.invalid',
    expired: 'backup.reasons.expired',
    terminal: 'backup.reasons.terminal',
    unreadable: 'backup.reasons.unreadable',
    retention_failed: 'backup.reasons.retention_failed',
    no_backups: 'backup.reasons.no_backups',
    throttled: 'backup.reasons.throttled',
    snapshot_gone: 'backup.reasons.snapshot_gone',
    no_catalog: 'backup.reasons.no_catalog',
    quota: 'backup.reasons.quota',
    server_full: 'backup.reasons.server_full',
    not_there: 'backup.reasons.not_there',
    damaged: 'backup.reasons.damaged',
    closed: 'backup.reasons.closed',
    replaced: 'backup.reasons.replaced',
};

/** {code, message} out of a failed request of a backup dialog. */
export function actionError(error: unknown): ActionError {
    if (isAxiosError(error)) {
        const data = error.response?.data as
            | {
                  code?: unknown;
                  message?: unknown;
                  errors?: Record<string, string[]>;
              }
            | undefined;

        if (data && typeof data.code === 'string') {
            return {
                code: data.code,
                message: typeof data.message === 'string' ? data.message : '',
            };
        }

        if (error.response?.status === 422 && data?.errors) {
            const first = Object.values(data.errors)[0]?.[0];

            return { code: 'invalid', message: first ?? '' };
        }

        if (error.response?.status === 429) {
            return { code: 'throttled', message: '' };
        }
    }

    return { code: 'failed', message: '' };
}

/** The i18n key of a reason code (backup.reasons.failed when unknown). */
export function reasonKey(code: string | null | undefined): string {
    return code && Object.hasOwn(REASON_KEYS, code)
        ? REASON_KEYS[code]
        : 'backup.reasons.failed';
}
