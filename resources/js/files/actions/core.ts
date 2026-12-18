import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FileActionDef } from '@/files/registry';
import { i18n } from '@/i18n';
import { downloadUrl } from '@/lib/files';
import type { FileItem } from '@/lib/files';
import { markLeaving } from '@/lib/motion';
import { downloadAsZip, folderZipUrl } from '@/lib/zipDownload';

// Read through the instance on every call: the locale can change.
const t = (key: string, count?: number): string =>
    count === undefined ? i18n.global.t(key) : i18n.global.t(key, count);

function isShared(item: FileItem): boolean {
    return (item.shares_count ?? 0) > 0;
}

/** After a delete: say what happened and offer to take it back. */
function trashed(ids: string[]): void {
    toast(t('files.trashedToast', ids.length), {
        action: {
            label: t('files.undo'),
            onClick: () =>
                router.post(
                    '/files/bulk',
                    { action: 'restore', ids },
                    { preserveScroll: true },
                ),
        },
    });
}

const actions: FileActionDef[] = [
    {
        key: 'open',
        icon: (item) => (item.type === 'folder' ? 'folder_open' : 'visibility'),
        labelKey: 'files.open',
        group: 'open',
        order: 10,
        placement: 'item',
        run: ({ item, files }) => files.openItem(item),
    },
    {
        key: 'rename',
        icon: 'drive_file_rename_outline',
        labelKey: 'common.rename',
        group: 'organize',
        order: 10,
        placement: 'item',
        run: ({ item, files }) => files.startRename(item),
    },
    {
        key: 'customize-folder',
        icon: 'palette',
        labelKey: 'files.folderDialog.customize',
        group: 'organize',
        order: 15,
        placement: 'item',
        visible: ({ item }) => item.type === 'folder' && !item.trashed_at,
        run: ({ item, files }) => {
            files.customizingFolder.value = item;
        },
    },
    {
        key: 'star',
        // One glyph for both states; the fill says whether it is starred.
        icon: 'star',
        iconFill: (item) => item.is_starred,
        labelKey: (item) =>
            item.is_starred ? 'files.removeStar' : 'files.star',
        group: 'organize',
        order: 20,
        placement: ['item', 'preview'],
        run: ({ item }) =>
            router.patch(
                `/files/${item.id}`,
                { is_starred: !item.is_starred },
                { preserveScroll: true },
            ),
    },
    {
        key: 'share',
        icon: (item) => (isShared(item) ? 'link' : 'share'),
        labelKey: (item) =>
            isShared(item) ? 'files.manageSharing' : 'common.share',
        group: 'share',
        order: 10,
        placement: ['item', 'preview'],
        run: ({ item, ui }) => ui.open('share', { fileId: item.id }),
    },
    {
        key: 'download',
        icon: 'download',
        labelKey: (item) =>
            item.type === 'folder' ? 'files.downloadZip' : 'common.download',
        group: 'transfer',
        order: 10,
        placement: 'item',
        // A folder comes as a ZIP whose entry times are in the browser's zone.
        href: ({ item }) =>
            item.type === 'folder'
                ? folderZipUrl(downloadUrl(item))
                : downloadUrl(item),
    },
    {
        key: 'bulk-download',
        icon: 'download',
        labelKey: 'common.download',
        group: 'transfer',
        order: 10,
        placement: 'bulk',
        // Posted, not a GET: up to 500 ids do not fit in a URL. One file
        // comes as itself, anything else as a streamed ZIP.
        run: ({ items }) => downloadAsZip(items.map((item) => item.id)),
    },
    {
        key: 'trash',
        icon: 'delete',
        labelKey: 'files.moveToTrash',
        group: 'danger',
        order: 10,
        danger: true,
        placement: ['item', 'bulk'],
        run: ({ items }) => {
            const ids = items.map((item) => item.id);

            // The items shrink away while the request runs; any still
            // listed afterwards (an error) come back.
            markLeaving(ids, true);

            // Trashed ids drop out of the selection with the listing.
            router.post(
                '/files/bulk',
                { action: 'trash', ids },
                {
                    preserveScroll: true,
                    onSuccess: () => trashed(ids),
                    onFinish: () => markLeaving(ids, false),
                },
            );
        },
    },
];

export default actions;
