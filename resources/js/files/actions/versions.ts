import type { FileActionDef } from '@/files/registry';

/**
 * Version history of a file: in the context menu of a file and as a
 * history button in the preview header. Opens overlays/versions.vue.
 */
const actions: FileActionDef[] = [
    {
        key: 'versions',
        icon: 'history',
        labelKey: 'versions.action',
        group: 'info',
        order: 10,
        placement: ['item', 'preview'],
        visible: ({ item }) => item.type === 'file',
        run: ({ item, ui }) => ui.open('versions', { fileId: item.id }),
    },
];

export default actions;
