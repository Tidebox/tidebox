import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { toast } from 'vue-sonner';
import type { FileActionDef } from '@/files/registry';
import { i18n } from '@/i18n';

// Read through the instance on every call: the locale can change.
const t = (key: string, count?: number): string =>
    count === undefined ? i18n.global.t(key) : i18n.global.t(key, count);

/**
 * "Remove from my list" on the "Shared with me" page: the user gives the
 * access back. Nothing is deleted; the owner can share the item again.
 */
const actions: FileActionDef[] = [
    {
        key: 'leave-share',
        icon: 'person_remove',
        labelKey: 'sharedWithMe.leave',
        group: 'danger',
        order: 20,
        placement: ['item', 'bulk'],
        visible: ({ view, items }) =>
            view === 'shared' && items.every((item) => !!item.grant),
        run: async ({ items, files }) => {
            const grants = items
                .map((item) => item.grant?.id)
                .filter((id): id is string => !!id);
            let left = 0;

            for (const id of grants) {
                try {
                    await axios.delete(`/shared/${encodeURIComponent(id)}`);
                    left++;
                } catch {
                    toast.error(t('sharedWithMe.leaveFailed'));
                    break;
                }
            }

            files.selection.clear();
            router.reload({ only: ['items', 'itemsMeta'] });

            if (left > 0) {
                toast(t('sharedWithMe.left', left));
            }
        },
    },
];

export default actions;
