import { router } from '@inertiajs/vue3';
import axios from 'axios';
import {
    computed,
    onScopeDispose,
    readonly,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { Ref, ShallowRef } from 'vue';
import {
    show,
    summary as summaryAction,
} from '@/actions/App/Http/Controllers/FileDetailsController';
import type { FileUi } from '@/composables/useFileUi';
import type { FileItem, GrantPermission, ItemCapabilities } from '@/lib/files';
import type { PersonGrant, SharePermission } from '@/lib/shares';

/**
 * Data of the details side panel (files/panels/details.vue), read from
 * GET /files/{file}/details and POST /files/details/summary.
 *
 * Answers are cached per item and reused while the item looks the same
 * (same updated_at, content, name, star, link count). Anything the owner
 * does on the page that reaches the server (a reload after an action) or
 * closes a dialog (share links, version history) makes every cached
 * answer stale: the item on screen is then fetched again in the
 * background while the old data stays visible.
 */

export interface DetailsShare {
    id: string;
    url: string;
    permission: SharePermission;
    has_password: boolean;
    expires_at: string | null;
    is_expired: boolean;
    access_count: number;
    created_at: string | null;
}

export interface DetailsVersion {
    id: string;
    version: number;
    size: number;
    created_at: string | null;
    modified_at: string | null;
}

export interface FolderStats {
    files: number;
    folders: number;
    bytes: number;
}

export interface FileDetails {
    id: string;
    parent_id: string | null;
    name: string;
    type: 'file' | 'folder';
    mime_type: string | null;
    /** Null for a folder (see folder_stats). */
    size: number | null;
    is_image: boolean;
    thumb_url: string | null;
    /** Folders: colour and icon names (lib/folderAppearance.ts). */
    color?: string | null;
    icon?: string | null;
    created_at: string | null;
    updated_at: string | null;
    modified_at: string | null;
    taken_at: string | null;
    /** Null for folders and for files not checksummed yet. */
    sha256: string | null;
    is_starred: boolean;
    is_trashed: boolean;
    trashed_at: string | null;
    /** Folders from the root down to the parent; empty at the root. */
    path: { id: string; name: string }[];
    shares: DetailsShare[];
    shares_count: number;
    /** Own items: the people of this server it is shared with. */
    people?: PersonGrant[];
    /** Items someone else shared with the user; null on their own. */
    shared?: {
        owner_name: string;
        permission: GrantPermission;
        can: ItemCapabilities | null;
    } | null;
    /** File only: the newest versions. */
    versions: DetailsVersion[] | null;
    versions_count: number | null;
    versions_size: number | null;
    /** File only: how many versions the server keeps (0 = off). */
    versions_keep: number | null;
    /** Folder only: live content at any depth. */
    folder_stats: FolderStats | null;
    /** Picture only: text the ML service read in it (task "ocr"). */
    picture_text: string | null;
    /** Photo only: what another service had written about it (docs/import.md). */
    description: string | null;
}

export interface SelectionSummary {
    /** Selected items the server found (live, the owner's). */
    count: number;
    files: number;
    folders: number;
    bytes: number;
}

/** What the panel asks details for: an id and how the item looks now. */
export interface DetailsTarget {
    id: string;
    /** Changes whenever the item visibly changed; '' when unknown. */
    signature: string;
}

export type DetailsError = 'not_found' | 'network' | 'unknown';

type LoadState = 'idle' | 'loading' | 'ready' | 'error';

/** Answers kept for quick switching between selected items. */
const CACHE_LIMIT = 100;
/** Wait this long before fetching an item that is not cached (range clicks). */
const DEBOUNCE_MS = 120;

interface CacheEntry {
    signature: string;
    epoch: number;
    data: FileDetails;
}

const cache = new Map<string, CacheEntry>();

/**
 * Bumped whenever cached answers may be out of date. Module state: the
 * files page is mounted again on every folder change, the cache survives.
 */
const epoch = ref(0);

function remember(id: string, entry: CacheEntry): void {
    cache.delete(id);
    cache.set(id, entry);

    while (cache.size > CACHE_LIMIT) {
        const oldest = cache.keys().next().value;

        if (oldest === undefined) {
            break;
        }

        cache.delete(oldest);
    }
}

/** Marks every cached answer as stale (the shown item is fetched again). */
export function invalidateFileDetails(): void {
    epoch.value++;
}

/** The parts of a listing row that, when they change, change the details. */
export function detailsSignature(item: FileItem): string {
    return [
        item.updated_at ?? '',
        item.etag ?? '',
        item.name,
        item.is_starred ? '1' : '0',
        String(item.shares_count ?? 0),
        item.parent_id ?? '',
        item.sha256 ?? '',
    ].join('|');
}

function errorOf(error: unknown): DetailsError {
    if (!axios.isAxiosError(error)) {
        return 'unknown';
    }

    if (!error.response) {
        return 'network';
    }

    // Another user's item answers 403: to this user it does not exist.
    return [403, 404].includes(error.response.status) ? 'not_found' : 'unknown';
}

function isCancel(error: unknown): boolean {
    return axios.isCancel(error);
}

/**
 * Stale answers are fetched again after a server round trip of the page
 * (a reload after an action) and when a dialog of the files page closes.
 */
function watchForChanges(ui: FileUi): void {
    const stop = router.on('success', () => invalidateFileDetails());

    watch(
        () => ui.overlays.value.length,
        (now, before) => {
            if (now < before) {
                invalidateFileDetails();
            }
        },
    );

    onScopeDispose(stop);
}

export interface UseFileDetailsReturn {
    details: Readonly<ShallowRef<FileDetails | null>>;
    state: Readonly<Ref<LoadState>>;
    error: Readonly<Ref<DetailsError | null>>;
    /** True while a fetch runs with older data still on screen. */
    refreshing: Readonly<Ref<boolean>>;
    reload: () => void;
}

/** Details of one item, following `target` as it changes. */
export function useFileDetails(
    target: () => DetailsTarget | null,
    ui: FileUi,
): UseFileDetailsReturn {
    const details = shallowRef<FileDetails | null>(null);
    const state = ref<LoadState>('idle');
    const error = ref<DetailsError | null>(null);
    const refreshing = ref(false);

    let controller: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;

    watchForChanges(ui);

    function cancel(): void {
        clearTimeout(timer);
        controller?.abort();
        controller = null;
        refreshing.value = false;
    }

    async function fetch(wanted: DetailsTarget, currentEpoch: number) {
        controller?.abort();

        const own = new AbortController();

        controller = own;

        try {
            const response = await axios.get<FileDetails>(show.url(wanted.id), {
                signal: own.signal,
            });

            if (controller !== own) {
                return;
            }

            remember(wanted.id, {
                signature: wanted.signature,
                epoch: currentEpoch,
                data: response.data,
            });
            details.value = response.data;
            state.value = 'ready';
            error.value = null;
        } catch (caught) {
            if (isCancel(caught) || controller !== own) {
                return;
            }

            cache.delete(wanted.id);
            error.value = errorOf(caught);

            // A failed background refresh of an item still on screen keeps
            // the data; an item that is gone does not.
            if (
                details.value?.id !== wanted.id ||
                error.value === 'not_found'
            ) {
                details.value = null;
                state.value = 'error';
            } else {
                state.value = 'ready';
            }
        } finally {
            if (controller === own) {
                controller = null;
                refreshing.value = false;
            }
        }
    }

    function load(force = false): void {
        const wanted = target();
        const currentEpoch = epoch.value;

        cancel();

        if (!wanted) {
            details.value = null;
            state.value = 'idle';
            error.value = null;

            return;
        }

        const cached = cache.get(wanted.id);
        const sameItem = cached && cached.signature === wanted.signature;

        if (cached && sameItem && cached.epoch === currentEpoch && !force) {
            details.value = cached.data;
            state.value = 'ready';
            error.value = null;

            return;
        }

        if (cached && sameItem) {
            // Show what we have, refresh behind it.
            details.value = cached.data;
            state.value = 'ready';
            error.value = null;
            refreshing.value = true;
            void fetch(wanted, currentEpoch);

            return;
        }

        if (details.value?.id === wanted.id) {
            // The item on screen changed (renamed, overwritten): keep it
            // visible while the new answer comes.
            refreshing.value = true;
            void fetch(wanted, currentEpoch);

            return;
        }

        details.value = null;
        state.value = 'loading';
        error.value = null;
        timer = setTimeout(() => void fetch(wanted, currentEpoch), DEBOUNCE_MS);
    }

    watch(
        () => {
            const wanted = target();

            return `${wanted?.id ?? ''}#${wanted?.signature ?? ''}#${epoch.value}`;
        },
        () => load(),
        { immediate: true },
    );

    onScopeDispose(cancel);

    return {
        details,
        state: readonly(state),
        error: readonly(error),
        refreshing: readonly(refreshing),
        reload: () => load(true),
    };
}

export interface UseSelectionSummaryReturn {
    summary: Readonly<ShallowRef<SelectionSummary | null>>;
    state: Readonly<Ref<LoadState>>;
    /** Sum of the selected files themselves, known without asking. */
    localBytes: Readonly<Ref<number>>;
    reload: () => void;
}

/**
 * Totals of a multiple selection. Files alone are summed in the browser;
 * as soon as a folder is selected the server counts its content.
 */
export function useSelectionSummary(
    items: () => FileItem[],
): UseSelectionSummaryReturn {
    const summary = shallowRef<SelectionSummary | null>(null);
    const state = ref<LoadState>('idle');
    const localBytes = computed(() =>
        items().reduce(
            (sum, item) =>
                item.type === 'file' ? sum + (item.size_raw ?? 0) : sum,
            0,
        ),
    );

    let controller: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;

    function cancel(): void {
        clearTimeout(timer);
        controller?.abort();
        controller = null;
    }

    async function fetch(ids: string[]) {
        const own = new AbortController();

        controller = own;

        try {
            const response = await axios.post<SelectionSummary>(
                summaryAction.url(),
                { ids },
                { signal: own.signal },
            );

            if (controller === own) {
                summary.value = response.data;
                state.value = 'ready';
            }
        } catch (caught) {
            if (!isCancel(caught) && controller === own) {
                summary.value = null;
                state.value = 'error';
            }
        } finally {
            if (controller === own) {
                controller = null;
            }
        }
    }

    function load(): void {
        const list = items();

        cancel();

        if (list.length < 2) {
            summary.value = null;
            state.value = 'idle';

            return;
        }

        const files = list.filter((item) => item.type === 'file').length;

        if (files === list.length) {
            summary.value = {
                count: list.length,
                files,
                folders: 0,
                bytes: localBytes.value,
            };
            state.value = 'ready';

            return;
        }

        summary.value = null;
        state.value = 'loading';
        // A selection grows one click at a time: ask once it settles.
        timer = setTimeout(
            () => void fetch(list.map((item) => item.id)),
            DEBOUNCE_MS * 2,
        );
    }

    watch(
        () =>
            `${items()
                .map((item) => `${item.id}:${detailsSignature(item)}`)
                .join(',')}#${epoch.value}`,
        () => load(),
        { immediate: true },
    );

    onScopeDispose(cancel);

    return {
        summary,
        state: readonly(state),
        localBytes,
        reload: load,
    };
}

// ── Panel placement ─────────────────────────────────────────────────────────

const PANEL_KEY = 'cloudspace.files.detailsPanel';

/**
 * Whether the panel was open on a wide screen when the owner left the
 * page (opened another folder). The files page is mounted again on every
 * folder change and loses its panel; the toolbar button reopens it.
 * Remembered per device; phones never reopen the full-screen sheet.
 */
export function rememberDetailsPanel(open: boolean): void {
    try {
        if (open) {
            window.localStorage.setItem(PANEL_KEY, '1');
        } else {
            window.localStorage.removeItem(PANEL_KEY);
        }
    } catch {
        // Storage unavailable (private mode): the panel simply stays closed.
    }
}

export function detailsPanelRemembered(): boolean {
    try {
        return window.localStorage.getItem(PANEL_KEY) === '1';
    } catch {
        return false;
    }
}

/** Matches the lg breakpoint where the panel becomes a column. */
export const WIDE_QUERY = '(min-width: 1024px)';

// ── Implicit selection ──────────────────────────────────────────────────────

/**
 * "Details" on an item that was not selected selects it, so the panel and
 * the listing agree on what is shown. When the panel closes while that
 * selection is still untouched, it is cleared again: otherwise a phone
 * would be left in selection mode.
 */
const implicitSelection = ref<string | null>(null);

export function markImplicitSelection(id: string | null): void {
    implicitSelection.value = id;
}

export function takeImplicitSelection(): string | null {
    const id = implicitSelection.value;

    implicitSelection.value = null;

    return id;
}
