import { markImplicitSelection } from '@/composables/useFileDetails';
import type { ActionTarget, FileActionDef } from '@/files/registry';

/**
 * "Details": opens the details side panel (files/panels/details.vue) on
 * the item, or on the selection when run from the bulk bar. The panel
 * follows the selection, so an item that is not selected yet becomes the
 * selection; the panel clears that selection again when it is closed.
 */
function showDetails({ item, placement, files, ui }: ActionTarget) {
    if (placement === 'item') {
        const selected = files.selection.selected.value;

        if (selected.size !== 1 || !selected.has(item.id)) {
            files.selection.selected.value = new Set([item.id]);
            markImplicitSelection(item.id);
        }
    }

    ui.openPanel('details');
}

const actions: FileActionDef[] = [
    {
        key: 'details',
        icon: 'info',
        labelKey: 'details.action',
        group: 'info',
        order: 5,
        placement: ['item', 'bulk'],
        run: showDetails,
    },
];

export default actions;
