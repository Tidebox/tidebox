import { router } from '@inertiajs/vue3';
import type { FileActionDef } from '@/files/registry';
import { isOwn } from '@/lib/files';
import type { FileItem } from '@/lib/files';

/**
 * "Open as gallery": the photos and videos of a folder in the Photos page
 * (lightbox, month headers, infinite scroll) instead of the listing.
 */

/** The gallery of one folder; with `subfolders` the folders below it too. */
export function galleryHref(
    folder: Pick<FileItem, 'id'>,
    subfolders = false,
): string {
    const params = new URLSearchParams({ folder: folder.id });

    if (subfolders) {
        params.set('subfolders', '1');
    }

    return `/photos?${params.toString()}`;
}

const actions: FileActionDef[] = [
    {
        key: 'open-as-gallery',
        icon: 'photo_library',
        labelKey: 'photos.openAsGallery',
        group: 'open',
        order: 30,
        placement: 'item',
        // Folders outside the trash; the trash view has its own page.
        // The folder gallery is part of the user's own Photos.
        visible: ({ item }) =>
            item.type === 'folder' && !item.trashed_at && isOwn(item),
        run: ({ item }) => router.visit(galleryHref(item)),
    },
];

export default actions;
