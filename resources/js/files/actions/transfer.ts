import type { FileActionDef } from '@/files/registry';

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
        run: ({ items, ui }) =>
            ui.open('move-copy', { ids: items.map((item) => item.id) }),
    },
];

export default actions;
