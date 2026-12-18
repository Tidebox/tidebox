import { router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * Browser history for the photos lightbox, the same pattern as the
 * overlays of the files page (composables/useFileUi.ts):
 *
 * - opening pushes an entry whose URL carries ?photo=<id>, so the Back
 *   button or the Android back gesture closes the lightbox and the grid
 *   stays where it was;
 * - moving to another photo rewrites that entry (debounced), so a reload
 *   or a shared address opens the photo on screen;
 * - a page loaded with ?photo=<id> opens that photo when it is among the
 *   loaded ones, and drops the parameter otherwise.
 *
 * Inertia owns `history.state`, so entries are written through
 * router.push / router.replace (client-side visits that keep the page
 * instance), never with the History API directly.
 */

export const PHOTO_PARAM = 'photo';

/** Quiet time after the last move before the address is rewritten. */
const SYNC_DELAY_MS = 600;

export interface LightboxHistoryOptions {
    /** Shows the photo with this id; false when it is not loaded. */
    show: (id: string) => boolean;
    /** Hides the lightbox (no history change). */
    hide: () => void;
}

function relative(url: URL): string {
    return `${url.pathname}${url.search}${url.hash}`;
}

function withPhoto(id: string | null): string {
    const url = new URL(window.location.href);

    if (id) {
        url.searchParams.set(PHOTO_PARAM, id);
    } else {
        url.searchParams.delete(PHOTO_PARAM);
    }

    return relative(url);
}

/** The address without the lightbox part: equal for the same gallery. */
function pageKey(url: URL): string {
    const copy = new URL(url.href);

    copy.searchParams.delete(PHOTO_PARAM);
    copy.searchParams.delete('cursor');

    return `${copy.pathname}?${copy.searchParams.toString()}`;
}

function visit(url: string, push: boolean): void {
    const params = { url, preserveState: true, preserveScroll: true };

    if (push) {
        router.push(params);
    } else {
        router.replace(params);
    }
}

export function useLightboxHistory(options: LightboxHistoryOptions) {
    const page = usePage();

    /** True while the current history entry was pushed by open(). */
    let pushed = false;
    let disposed = false;
    let syncTimer: ReturnType<typeof setTimeout> | null = null;

    function cancelSync(): void {
        if (syncTimer !== null) {
            clearTimeout(syncTimer);
            syncTimer = null;
        }
    }

    /** Opens the lightbox on a photo with its own history entry. */
    function open(id: string): void {
        if (!options.show(id)) {
            return;
        }

        cancelSync();
        pushed = true;
        visit(withPhoto(id), true);
    }

    /** The photo on screen changed: rewrite the address after a pause. */
    function moved(id: string): void {
        cancelSync();
        syncTimer = setTimeout(() => {
            syncTimer = null;

            if (disposed) {
                return;
            }

            const current = new URL(window.location.href);

            if (current.searchParams.get(PHOTO_PARAM) !== id) {
                visit(withPhoto(id), false);
            }
        }, SYNC_DELAY_MS);
    }

    /**
     * Closes the lightbox. When open() pushed the entry, going back pops
     * it (onPopState then finishes the job); otherwise the parameter is
     * removed from the current entry.
     */
    function close(): void {
        cancelSync();
        options.hide();

        if (pushed) {
            pushed = false;
            window.history.back();

            return;
        }

        if (new URL(window.location.href).searchParams.has(PHOTO_PARAM)) {
            visit(withPhoto(null), false);
        }
    }

    /**
     * Forgets the lightbox entry without touching the history: used when
     * the owner leaves the page from inside the lightbox (Show in folder),
     * so the entry stays behind and Back reopens the photo.
     */
    function abandon(): void {
        cancelSync();
        pushed = false;
    }

    function onPopState(event: PopStateEvent): void {
        if (disposed) {
            return;
        }

        const location = new URL(window.location.href);
        const current = new URL(page.url, location.origin);

        // Another page: Inertia restores it.
        if (pageKey(location) !== pageKey(current)) {
            return;
        }

        // Only the lightbox part moved. Keep Inertia's own handler out of
        // it: it would put back the props saved in that entry, possibly
        // with fewer loaded photos, and reset the scroll position.
        event.stopImmediatePropagation();
        cancelSync();

        const want = location.searchParams.get(PHOTO_PARAM);

        if (want && options.show(want)) {
            // Forward into a lightbox entry: there is one behind it.
            pushed = true;
        } else {
            pushed = false;
            options.hide();
        }

        // Rewrite the reached entry with the current props, so a later
        // Back to it never shows a stale grid.
        visit(want && pushed ? withPhoto(want) : withPhoto(null), false);
    }

    onMounted(() => {
        // Capture phase: runs before Inertia's listener on window.
        window.addEventListener('popstate', onPopState, true);

        const want = new URL(window.location.href).searchParams.get(
            PHOTO_PARAM,
        );

        if (want && !options.show(want)) {
            visit(withPhoto(null), false);
        }
    });

    onBeforeUnmount(() => {
        disposed = true;
        cancelSync();
        window.removeEventListener('popstate', onPopState, true);
    });

    return { open, close, moved, abandon };
}
