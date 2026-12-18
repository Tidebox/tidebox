import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FileActionDef } from '@/files/registry';
import { i18n } from '@/i18n';
import { canDo, downloadUrl, isOwn } from '@/lib/files';
import type { FileItem } from '@/lib/files';
import { markLeaving } from '@/lib/motion';
import { downloadAsZip, folderZipUrl } from '@/lib/zipDownload';

// Read through the instance on every call: the locale can change.
const t = (key: string, count?: number): string =>
    count === undefined ? i18n.global.t(key) : i18n.global.t(key, count);

function isShared(item: FileItem): boolean {
    return (item.shares_count ?? 0) > 0;
}

/** Ids per request to /files/bulk (the server takes at most this many). */
const BULK_MAX = 1000;

/**
 * Posts a bulk action in parts of BULK_MAX ids, one after the other;
 * `done` runs once, after the last part, with whether every part went
 * through.
 */
function postBulk(
    action: 'trash' | 'restore',
    ids: string[],
    done?: (ok: boolean) => void,
): void {
    const parts: string[][] = [];

    for (let start = 0; start < ids.length; start += BULK_MAX) {
        parts.push(ids.slice(start, start + BULK_MAX));
    }

    let ok = true;

    const next = (index: number): void => {
        router.post(
            '/files/bulk',
            { action, ids: parts[index] },
            {
                preserveScroll: true,
                onError: () => {
                    ok = false;
                },
                onFinish: () => {
                    if (ok && index + 1 < parts.length) {
                        next(index + 1);
                    } else {
                        done?.(ok);
                    }
                },
            },
        );
    };

    next(0);
}

/**
 * After a delete: say what happened and offer to take it back. Items of a
 * folder someone shared went to the owner's trash: only the owner can
 * restore them, so there is no Undo.
 */
function trashed(ids: string[], own: boolean): void {
    if (!own) {
        toast(t('files.trashedToOwnerToast', ids.length));

        return;
    }

    toast(t('files.trashedToast', ids.length), {
        action: {
            label: t('files.undo'),
            onClick: () => postBulk('restore', ids),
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
        visible: ({ item }) => canDo(item, 'rename'),
        run: ({ item, files }) => files.startRename(item),
    },
    {
        key: 'customize-folder',
        icon: 'palette',
        labelKey: 'files.folderDialog.customize',
        group: 'organize',
        order: 15,
        placement: 'item',
        visible: ({ item }) =>
            item.type === 'folder' && !item.trashed_at && canDo(item, 'rename'),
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
        // Stars are the user's own list: not on someone else's items.
        visible: ({ item }) => isOwn(item),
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
        // Only the owner shares (no resharing).
        visible: ({ item }) => isOwn(item),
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
        visible: ({ items }) => items.every((item) => canDo(item, 'delete')),
        run: ({ items }) => {
            const ids = items.map((item) => item.id);
            const own = items.every(isOwn);

            // The items shrink away while the request runs; any still
            // listed afterwards (an error) come back.
            markLeaving(ids, true);

            // Trashed ids drop out of the selection with the listing.
            postBulk('trash', ids, (ok) => {
                markLeaving(ids, false);

                if (ok) {
                    trashed(ids, own);
                }
            });
        },
    },
];

export default actions;
