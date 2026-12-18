import { router } from '@inertiajs/vue3';
import type { FileActionDef } from '@/files/registry';
import { folderUrl } from '@/lib/files';
import type { FileItem } from '@/lib/files';

/**
 * "Open location": from a search result or a starred item to the folder
 * that holds it, where the item is scrolled into view and outlined (see
 * files/banners/RevealItem.vue, which reads the `reveal` parameter).
 */

/** Name of the query parameter that asks the folder listing to show an item. */
export const REVEAL_PARAM = 'reveal';

/** The folder of an item, with the item to bring into view. */
export function locationHref(
    item: Pick<FileItem, 'id'> & { parent_id?: string | null },
): string {
    const params = new URLSearchParams({ [REVEAL_PARAM]: item.id });

    return `${folderUrl(item.parent_id ?? null)}?${params.toString()}`;
}

/**
 * Click handler for a location line drawn as a link: a plain click is an
 * Inertia visit, a click that asks for a new tab or window (modifier keys,
 * middle button) is left to the browser. It never reaches the row, whose
 * own click selects or opens the item.
 */
export function visitLocation(
    event: MouseEvent,
    item: Pick<FileItem, 'id'> & { parent_id?: string | null },
): void {
    event.stopPropagation();

    if (
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    event.preventDefault();
    router.visit(locationHref(item));
}

const actions: FileActionDef[] = [
    {
        key: 'open-location',
        icon: 'location_on',
        labelKey: 'search.location.open',
        group: 'open',
        order: 20,
        placement: ['item', 'preview'],
        // The folder listing is the location itself. The topmost item of
        // a share has no location the user can open (it is the owner's).
        visible: ({ view, item }) =>
            (view === 'search' || view === 'starred') &&
            (!item.can || !!item.parent_path),
        run: ({ item }) => router.visit(locationHref(item)),
    },
];

export default actions;
