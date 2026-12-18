import type { FileActionDef } from '@/files/registry';
import { isEditableText } from '@/lib/fileKinds';
import { canDo } from '@/lib/files';

/**
 * "Edit": opens a text or code file straight in the editor (the preview
 * with edit mode on). In the preview itself the viewer has its own Edit
 * button, so the action is offered in the context menu only.
 */
const actions: FileActionDef[] = [
    {
        key: 'edit-text',
        icon: 'edit_note',
        labelKey: 'editor.editAction',
        group: 'open',
        order: 20,
        placement: 'item',
        visible: ({ item }) =>
            item.type === 'file' &&
            canDo(item, 'edit') &&
            isEditableText(item.name, item.mime_type, item.size_raw),
        run: ({ item, ui }) =>
            ui.open('preview', { fileId: item.id, edit: true }),
    },
];

export default actions;
