import { router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount } from 'vue';
import { markArrived, onChanges } from '@/composables/useLiveActivity';
import type { ActivityChanges } from '@/composables/useLiveActivity';

/**
 * Keeps the listing on screen in step with what other clients do: when
 * the live activity (composables/useLiveActivity.ts) reports changes that
 * touch it, the page's list props are reloaded in place (an Inertia
 * partial reload: scroll position, selection and open panels stay), and
 * the items that were not there before are highlighted for a moment.
 *
 *  - a folder: when an item in it was added, changed or removed, when one
 *    of the items shown changed (moved away, trashed, renamed), or when
 *    the folder itself did;
 *  - Starred, search results (first page only: more pages loaded would be
 *    lost), the trash: on any change;
 *  - Photos: on any change, but only while the timeline is scrolled near
 *    its top (reloading it from the top under the reader's eyes would
 *    throw them back); otherwise it waits until they scroll up.
 *
 * Installed once, by AppLayout.
 */

/** Wait this long after the last change before reloading. */
const SETTLE_MS = 400;

/** At most one reload this often. */
const MIN_GAP_MS = 1_500;

/** Photos are reloaded only within this many pixels of the top. */
const PHOTOS_TOP_PX = 400;

type Props = Record<string, unknown>;

function listedIds(props: Props): Set<string> {
    const items = Array.isArray(props.items) ? props.items : [];

    return new Set(
        items
            .map((item) => (item as { id?: unknown }).id)
            .filter((id): id is string => typeof id === 'string'),
    );
}

function scrolledNearTop(): boolean {
    const main = document.getElementById('shell-main');

    return !main || main.scrollTop <= PHOTOS_TOP_PX;
}

export function useLiveRefresh(): void {
    const page = usePage();

    let pending = false;
    /** The address the pending reload is for. */
    let pendingPath = '';
    let timer: ReturnType<typeof setTimeout> | null = null;
    let lastReload = 0;
    let visiting = false;

    const offStart = router.on('start', () => {
        visiting = true;
    });

    const offFinish = router.on('finish', () => {
        visiting = false;
    });

    /** Whether the changes touch what this page shows. */
    function affects(changes: ActivityChanges): boolean {
        const props = page.props as Props;
        const broad = changes.reset || changes.overflow;

        switch (page.component) {
            case 'files/Index': {
                const view = (props.view as string | undefined) ?? 'files';

                if (view === 'search') {
                    return Number(props.page ?? 1) <= 1;
                }

                if (view !== 'files' || broad) {
                    return true;
                }

                const folder = props.folder as { id?: string } | null;
                const folderKey = folder?.id ?? 'root';

                if (changes.folders.includes(folderKey)) {
                    return true;
                }

                const shown = listedIds(props);

                return changes.ids.some(
                    (id) => id === folder?.id || shown.has(id),
                );
            }

            case 'trash/Index':
            case 'photos/Index':
                return true;

            default:
                return false;
        }
    }

    function reload(): void {
        timer = null;

        // A change seen on one page is not owed to the next one: it loads fresh.
        if (!pending || page.url.split('?')[0] !== pendingPath) {
            pending = false;

            return;
        }

        // A navigation or another reload is under way: its answer is
        // fresh anyway, but check again once it is done.
        const wait = MIN_GAP_MS - (Date.now() - lastReload);

        if (visiting || wait > 0) {
            timer = setTimeout(reload, Math.max(wait, 300));

            return;
        }

        const props = page.props as Props;
        const component = page.component;

        if (component === 'photos/Index') {
            if (!scrolledNearTop()) {
                // Kept pending: tried again with the next change or tick.
                timer = setTimeout(reload, 3_000);

                return;
            }

            pending = false;
            lastReload = Date.now();

            const only = ['photos', 'total', 'undated', 'kindCounts'].filter(
                (key) => key in props,
            );

            if (only.length > 0) {
                router.reload({ only, reset: ['photos'] });
            }

            return;
        }

        pending = false;
        lastReload = Date.now();

        const only = ['items', 'itemsMeta', 'storage', 'has_more'].filter(
            (key) => key in props,
        );

        if (!only.includes('items')) {
            return;
        }

        const before = listedIds(props);
        const folderBefore = (props.folder as { id?: string } | null)?.id;

        router.reload({
            // A reload keeps the scroll position and the page's state
            // (selection, open panels) by itself.
            only,
            onSuccess: () => {
                const after = page.props as Props;

                if (
                    page.component !== component ||
                    (after.folder as { id?: string } | null)?.id !==
                        folderBefore
                ) {
                    return;
                }

                markArrived(
                    [...listedIds(after)].filter((id) => !before.has(id)),
                );
            },
        });
    }

    const off = onChanges((changes) => {
        if (!affects(changes)) {
            return;
        }

        pending = true;
        pendingPath = page.url.split('?')[0];

        if (timer !== null) {
            clearTimeout(timer);
        }

        timer = setTimeout(reload, SETTLE_MS);
    });

    onBeforeUnmount(() => {
        off();
        offStart();
        offFinish();

        if (timer !== null) {
            clearTimeout(timer);
        }
    });
}
