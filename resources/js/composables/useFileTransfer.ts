import axios from 'axios';
import { toast } from 'vue-sonner';
import { i18n } from '@/i18n';

/**
 * Client of the folder-tree endpoints (FileTreeController): move and copy
 * items, list the folders of a folder, create a folder path.
 *
 * Nothing here touches the page: the caller decides what to reload and
 * what to tell the user. Errors come back as values, never as exceptions,
 * with the machine code the server sent ('cycle', 'source_invalid', ...)
 * or 'network' / 'unknown'.
 */

/** What to do with an item whose name is taken in the destination. */
export type ConflictPolicy = 'keep_both' | 'skip' | 'replace' | 'merge';

/** Policy for files that clash inside folders being merged. */
export type FileConflictPolicy = Exclude<ConflictPolicy, 'merge'>;

export interface MoveConflict {
    /** The item that was to be moved. */
    id: string;
    name: string;
    type: 'file' | 'folder';
    size: number | null;
    modified_at: string | null;
    /** The item that has its name in the destination. */
    existing: {
        id: string;
        type: 'file' | 'folder';
        size: number | null;
        modified_at: string | null;
    };
}

export interface MoveSummary {
    moved: number;
    renamed: number;
    replaced: number;
    merged: number;
    skipped: number;
    unchanged: number;
    skipped_names: string[];
}

export interface CopySummary {
    /** Items placed as new copies (a folder counts once). */
    copied: number;
    renamed: number;
    replaced: number;
    merged: number;
    skipped: number;
    /** File rows written at any depth. */
    files: number;
    /** Folder rows created at any depth. */
    folders: number;
    bytes: number;
    skipped_names: string[];
    /** Per selected item that was not skipped: the resulting item. */
    ids: string[];
}

export interface TransferError {
    status: 'error';
    code: string;
    message: string;
}

export type MoveOutcome =
    | { status: 'done'; summary: MoveSummary }
    | { status: 'conflict'; conflicts: MoveConflict[] }
    | TransferError;

export type CopyOutcome =
    | { status: 'done'; summary: CopySummary }
    /** Too large for one request: a background job copies it. */
    | { status: 'queued'; job: string }
    | { status: 'conflict'; conflicts: MoveConflict[] }
    | TransferError;

/** A background copy as GET /files/copy/jobs reports it. */
export interface CopyJob {
    id: string;
    state: 'queued' | 'running' | 'done' | 'failed';
    items: number;
    target_id: string | null;
    target_name: string | null;
    queued_at: string;
    finished_at: string | null;
    summary: Omit<CopySummary, 'ids'> | null;
    code: string | null;
}

/** Window event fired when a copy was queued, so the notice shows at once. */
export const COPY_QUEUED_EVENT = 'tidebox:copy-queued';

export interface MoveOptions {
    /**
     * 'fail' (default here) moves nothing when a name is taken and returns
     * the clashes, so the user can be asked.
     */
    onConflict?: 'fail' | ConflictPolicy;
    onFileConflict?: FileConflictPolicy;
    /** Decision per item id; wins over onConflict for that item. */
    resolutions?: Record<string, ConflictPolicy>;
}

export interface TreeFolder {
    id: string;
    name: string;
    /** Whether the folder has folders of its own. */
    has_children: boolean;
    /** Whether a public link on the folder is still valid. */
    has_share: boolean;
}

export type FoldersOutcome =
    | { status: 'done'; folders: TreeFolder[] }
    | TransferError;

export type CreateFolderOutcome =
    | { status: 'done'; id: string }
    | TransferError;

const KNOWN_ERRORS = [
    'cycle',
    'source_invalid',
    'parent_invalid',
    'name_conflict',
    'path_blocked',
    'invalid_name',
    'network',
] as const;

function failure(error: unknown): TransferError {
    if (axios.isAxiosError(error)) {
        if (!error.response) {
            return { status: 'error', code: 'network', message: '' };
        }

        const data = error.response.data as
            | {
                  code?: unknown;
                  message?: unknown;
                  errors?: Record<string, string[]>;
              }
            | undefined;
        // A plain validation error has no code, only field messages.
        const first = data?.errors
            ? Object.values(data.errors).flat()[0]
            : undefined;

        return {
            status: 'error',
            code: typeof data?.code === 'string' ? data.code : 'unknown',
            message:
                first ??
                (typeof data?.message === 'string' ? data.message : ''),
        };
    }

    return { status: 'error', code: 'unknown', message: '' };
}

/**
 * Text for a failed call: the translation of a known code, otherwise what
 * the server said, otherwise a generic sentence.
 */
export function transferErrorText(error: TransferError): string {
    const { t } = i18n.global;

    // 'invalid_name' carries the precise reason in its message.
    if (error.code === 'invalid_name' && error.message) {
        return error.message;
    }

    if ((KNOWN_ERRORS as readonly string[]).includes(error.code)) {
        return t(`transfer.errors.${error.code}`);
    }

    return error.message || t('common.error');
}

export async function moveItems(
    ids: string[],
    targetId: string | null,
    options: MoveOptions = {},
): Promise<MoveOutcome> {
    try {
        const response = await axios.post<MoveSummary>('/files/move', {
            ids,
            target_id: targetId,
            on_conflict: options.onConflict ?? 'fail',
            on_file_conflict: options.onFileConflict ?? 'keep_both',
            resolutions: options.resolutions ?? {},
        });

        return { status: 'done', summary: response.data };
    } catch (error) {
        if (
            axios.isAxiosError(error) &&
            error.response?.status === 409 &&
            error.response.data?.code === 'name_conflict' &&
            Array.isArray(error.response.data.conflicts) &&
            error.response.data.conflicts.length > 0
        ) {
            return {
                status: 'conflict',
                conflicts: error.response.data.conflicts as MoveConflict[],
            };
        }

        return failure(error);
    }
}

/** Errors a copy can end with besides those of a move. */
const COPY_ERRORS = [
    'quota',
    'no_space',
    'copy_failed',
    'store_busy',
    'storage_unavailable',
    'cycle',
    'source_invalid',
    'parent_invalid',
    'name_conflict',
    'network',
] as const;

/** Text for a failed copy, worded for copying. */
export function copyErrorText(error: TransferError | { code: string }): string {
    const { t } = i18n.global;

    if ((COPY_ERRORS as readonly string[]).includes(error.code)) {
        return t(`copy.errors.${error.code}`);
    }

    if ('status' in error) {
        return transferErrorText(error);
    }

    return t('copy.errors.copy_failed');
}

/**
 * Copy items into a folder (null = the root). Copying into the folder
 * the items are in duplicates them ("name (2)"). Same options as a move:
 * with onConflict 'fail' (the default here) nothing is copied when a name
 * is taken and the clashes come back.
 */
export async function copyItems(
    ids: string[],
    targetId: string | null,
    options: MoveOptions = {},
): Promise<CopyOutcome> {
    try {
        const response = await axios.post<
            CopySummary | { queued: true; job: string }
        >('/files/copy', {
            ids,
            target_id: targetId,
            on_conflict: options.onConflict ?? 'fail',
            on_file_conflict: options.onFileConflict ?? 'keep_both',
            resolutions: options.resolutions ?? {},
        });

        if (response.status === 202 && 'queued' in response.data) {
            const job = response.data.job;

            if (typeof window !== 'undefined') {
                window.dispatchEvent(
                    new CustomEvent(COPY_QUEUED_EVENT, { detail: { job } }),
                );
            }

            return { status: 'queued', job };
        }

        return { status: 'done', summary: response.data as CopySummary };
    } catch (error) {
        if (
            axios.isAxiosError(error) &&
            error.response?.status === 409 &&
            error.response.data?.code === 'name_conflict' &&
            Array.isArray(error.response.data.conflicts) &&
            error.response.data.conflicts.length > 0
        ) {
            return {
                status: 'conflict',
                conflicts: error.response.data.conflicts as MoveConflict[],
            };
        }

        return failure(error);
    }
}

/** The background copies of the user (running, and finished ones not dismissed). */
export async function listCopyJobs(): Promise<CopyJob[] | null> {
    try {
        const response = await axios.get<{ jobs: CopyJob[] }>(
            '/files/copy/jobs',
        );

        return Array.isArray(response.data.jobs) ? response.data.jobs : [];
    } catch {
        return null;
    }
}

/** Forget a finished background copy. */
export async function dismissCopyJob(id: string): Promise<void> {
    try {
        await axios.delete(`/files/copy/jobs/${encodeURIComponent(id)}`);
    } catch {
        // Shown again on the next visit at worst.
    }
}

/** One line that says what a copy did: "3 items copied · 1 replaced". */
export function copySummaryText(summary: Omit<CopySummary, 'ids'>): string {
    const { t } = i18n.global;
    const parts: string[] = [];

    if (summary.copied > 0) {
        parts.push(t('copy.summary.copied', summary.copied));
    }

    if (summary.replaced > 0) {
        parts.push(t('copy.summary.replaced', summary.replaced));
    }

    if (summary.merged > 0) {
        parts.push(t('copy.summary.merged', summary.merged));
    }

    if (summary.renamed > 0) {
        parts.push(t('copy.summary.renamed', summary.renamed));
    }

    if (summary.skipped > 0) {
        parts.push(t('copy.summary.skipped', summary.skipped));
    }

    return parts.length ? parts.join(' · ') : t('copy.summary.nothing');
}

/** The folders directly inside a folder (null = the root), by name. */
export async function listFolders(
    parentId: string | null,
): Promise<FoldersOutcome> {
    try {
        const response = await axios.get<{ folders: TreeFolder[] }>(
            '/files/folders',
            { params: parentId ? { parent_id: parentId } : {} },
        );

        return { status: 'done', folders: response.data.folders ?? [] };
    } catch (error) {
        return failure(error);
    }
}

/**
 * Create a folder inside a folder (null = the root). When a folder with
 * that name is already there, its id is returned: nothing is duplicated.
 */
export async function createFolder(
    parentId: string | null,
    name: string,
): Promise<CreateFolderOutcome> {
    if (name.includes('/')) {
        // The endpoint takes paths; here one name is one folder.
        return {
            status: 'error',
            code: 'invalid_name',
            message: i18n.global.t('transfer.errors.slash'),
        };
    }

    try {
        const response = await axios.post<{ folders: Record<string, string> }>(
            '/files/folders/ensure',
            { parent_id: parentId, paths: [name] },
        );
        const id = Object.values(response.data.folders ?? {})[0];

        return id
            ? { status: 'done', id }
            : { status: 'error', code: 'unknown', message: '' };
    } catch (error) {
        return failure(error);
    }
}

/**
 * Toast options of a finished move or copy: when items were skipped,
 * their names (the first five, then "and N more") as the description.
 */
function skippedDescription(
    skipped: number,
    names: string[],
): string | undefined {
    if (skipped <= 0 || !names.length) {
        return undefined;
    }

    const shown = names.slice(0, 5).join(', ');
    const more = skipped - Math.min(5, names.length);

    return more > 0
        ? i18n.global.t('transfer.skippedList', { names: shown, n: more })
        : shown;
}

/**
 * Tell the user what a move did: a success toast, a warning listing the
 * skipped names, or a plain notice when nothing changed. `id` replaces a
 * loading toast shown while the request ran.
 */
export function announceMove(summary: MoveSummary, id?: string | number): void {
    const text = moveSummaryText(summary);
    const description = skippedDescription(
        summary.skipped,
        summary.skipped_names,
    );

    if (summary.skipped > 0) {
        toast.warning(text, { id, description });
    } else if (summary.moved + summary.replaced + summary.merged > 0) {
        toast.success(text, { id });
    } else {
        toast.info(text, { id });
    }
}

/** Same as announceMove(), for a copy that ran in the request. */
export function announceCopy(
    summary: Omit<CopySummary, 'ids'>,
    id?: string | number,
): void {
    const text = copySummaryText(summary);
    const description = skippedDescription(
        summary.skipped,
        summary.skipped_names,
    );

    if (summary.skipped > 0) {
        toast.warning(text, { id, description });
    } else if (summary.copied + summary.replaced + summary.merged > 0) {
        toast.success(text, { id });
    } else {
        toast.info(text, { id });
    }
}

/** One line that says what a move did: "3 items moved · 1 replaced". */
export function moveSummaryText(summary: MoveSummary): string {
    const { t } = i18n.global;
    const parts: string[] = [];

    if (summary.moved > 0) {
        parts.push(t('transfer.summary.moved', summary.moved));
    }

    if (summary.replaced > 0) {
        parts.push(t('transfer.summary.replaced', summary.replaced));
    }

    if (summary.merged > 0) {
        parts.push(t('transfer.summary.merged', summary.merged));
    }

    if (summary.renamed > 0) {
        parts.push(t('transfer.summary.renamed', summary.renamed));
    }

    if (summary.skipped > 0) {
        parts.push(t('transfer.summary.skipped', summary.skipped));
    }

    return parts.length ? parts.join(' · ') : t('transfer.summary.nothing');
}
