import type { FileActionDef } from '@/files/registry';
import { isOwn } from '@/lib/files';
import type { FileItem } from '@/lib/files';

/**
 * "Add to album" for photos and videos of any listing (files, starred,
 * search) and in the preview. Albums only reference the files: nothing is
 * moved or copied. Items that cannot go in an album (folders, other kinds
 * of file) are left out of the request.
 */

/** A photo or video outside the trash: what an album can hold. */
export function canGoInAlbum(item: FileItem): boolean {
    const mime = (item.mime_type ?? '').toLowerCase();

    return (
        item.type === 'file' &&
        !item.trashed_at &&
        (mime.startsWith('image/') || mime.startsWith('video/'))
    );
}

const actions: FileActionDef[] = [
    {
        key: 'add-to-album',
        icon: 'photo_album',
        labelKey: 'albums.add.action',
        group: 'organize',
        order: 60,
        placement: ['item', 'bulk', 'preview'],
        // Albums hold the user's own photos only.
        visible: ({ items }) => items.every(isOwn) && items.some(canGoInAlbum),
        run: ({ items, ui }) =>
            ui.open('add-to-album', {
                ids: items.filter(canGoInAlbum).map((item) => item.id),
            }),
    },
];

export default actions;
