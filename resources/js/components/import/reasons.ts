import { isAxiosError } from 'axios';

/**
 * The texts of the codes of App\Services\Import: ArchiveException,
 * StopImport, ImportRefused and ImportArchive::KEPT_*, plus what the page
 * adds. Written out in full so that npm run i18n:check sees every key.
 */
const REASON_KEYS: Record<string, string> = {
    // An archive.
    missing: 'import.reasons.missing',
    changed: 'import.reasons.changed',
    not_zip: 'import.reasons.not_zip',
    tgz: 'import.reasons.tgz',
    incomplete: 'import.reasons.incomplete',
    split: 'import.reasons.split',
    too_many_entries: 'import.reasons.too_many_entries',
    // An archive, or a file in it.
    damaged: 'import.reasons.damaged',
    unreadable: 'import.reasons.unreadable',
    // A file.
    encrypted: 'import.reasons.encrypted',
    unsupported_method: 'import.reasons.unsupported_method',
    unsafe_path: 'import.reasons.unsafe_path',
    too_deep: 'import.reasons.too_deep',
    path_blocked: 'import.reasons.path_blocked',
    crashed: 'import.reasons.crashed',
    // An archive that was not deleted.
    kept_changed: 'import.reasons.kept_changed',
    kept_versions: 'import.reasons.kept_versions',
    kept_left_out: 'import.reasons.kept_left_out',
    kept_files: 'import.reasons.kept_files',
    kept_incomplete: 'import.reasons.kept_incomplete',
    kept_error: 'import.reasons.kept_error',
    // An import that cannot go on, or not begin.
    quota: 'import.reasons.quota',
    server_full: 'import.reasons.server_full',
    disk_full: 'import.reasons.disk_full',
    storage: 'import.reasons.storage',
    target_blocked: 'import.reasons.target_blocked',
    unexpected: 'import.reasons.unexpected',
    busy: 'import.reasons.busy',
    locked: 'import.reasons.locked',
    state: 'import.reasons.state',
    no_archive: 'import.reasons.no_archive',
    too_many_archives: 'import.reasons.too_many_archives',
    expired: 'import.reasons.expired',
    folder_blocked: 'import.reasons.folder_blocked',
    throttled: 'import.reasons.throttled',
    signed_out: 'import.reasons.signed_out',
    failed: 'import.reasons.failed',
};

/** The i18n key of a code (import.reasons.failed when unknown). */
export function reasonKey(code: string | null | undefined): string {
    return code && Object.hasOwn(REASON_KEYS, code)
        ? REASON_KEYS[code]
        : 'import.reasons.failed';
}

/** The code of a request that was refused, or that failed. */
export function failureCode(error: unknown): string {
    if (isAxiosError(error)) {
        const code = (error.response?.data as { code?: unknown } | undefined)
            ?.code;

        if (typeof code === 'string') {
            return code;
        }

        switch (error.response?.status) {
            case 429:
                return 'throttled';
            case 401:
            case 419:
                return 'signed_out';
        }
    }

    return 'failed';
}
