import type { FileActionDef } from '@/files/registry';
import { canDo } from '@/lib/files';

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
        // Earlier contents are for those who may change the file.
        visible: ({ item }) => item.type === 'file' && canDo(item, 'edit'),
        run: ({ item, ui }) => ui.open('versions', { fileId: item.id }),
    },
];

export default actions;
