import type { FileActionDef } from '@/files/registry';
import { canDo, isOwn } from '@/lib/files';

/**
 * "Move to…" for one item (context menu) and for the selection (bulk bar),
 * in every listing: files, starred and search results.
 */
const actions: FileActionDef[] = [
    {
        key: 'move',
        icon: 'drive_file_move',
        labelKey: 'transfer.moveTo',
        group: 'organize',
        order: 30,
        placement: ['item', 'bulk'],
        // Items of a shared folder move only within it, and never together
        // with the user's own.
        visible: ({ items, view }) =>
            items.every((item) => canDo(item, 'move')) &&
            (items.every(isOwn) || (view === 'files' && !items.some(isOwn))),
        run: ({ items, ui }) =>
            ui.open('move-copy', { ids: items.map((item) => item.id) }),
    },
];

export default actions;
