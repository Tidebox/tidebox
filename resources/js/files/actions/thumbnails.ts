import { router } from '@inertiajs/vue3';
import type { FileActionDef } from '@/files/registry';
import { fileExtension, isOwn } from '@/lib/files';
import type { FileItem } from '@/lib/files';

/**
 * "Regenerate thumbnail": asks the server for a new thumbnail of images,
 * videos and PDFs (one item from the context menu, or the selection from
 * the bulk bar). The server answers with a toast and makes the thumbnails
 * in the background; the listing is reloaded once a moment later so they
 * show up without a manual refresh.
 */

/** Never thumbnailed by the server (see App\Services\ThumbnailGenerator). */
const EXCLUDED = ['svg', 'svgz', 'heic', 'heif', 'hif'];
const PLAYLISTS = [
    'm3u',
    'm3u8',
    'pls',
    'xspf',
    'mpd',
    'ffconcat',
    'sdp',
    'cue',
];

const IMAGE = [
    'jpg',
    'jpeg',
    'jpe',
    'jfif',
    'png',
    'apng',
    'webp',
    'gif',
    'bmp',
    'tif',
    'tiff',
    'avif',
];
const VIDEO = [
    'mp4',
    'm4v',
    'mov',
    'qt',
    'webm',
    'mkv',
    'avi',
    'ogv',
    'wmv',
    'asf',
    'flv',
    'mpg',
    'mpeg',
    'mpe',
    'mts',
    'm2ts',
    '3gp',
    '3g2',
    'vob',
];

const RELOAD_AFTER_MS = 6000;

function canHaveThumbnail(item: FileItem): boolean {
    if (item.type !== 'file') {
        return false;
    }

    const ext = fileExtension(item.name);
    const mime = (item.mime_type ?? '').toLowerCase();

    if (
        EXCLUDED.includes(ext) ||
        PLAYLISTS.includes(ext) ||
        mime === 'image/svg+xml' ||
        mime.startsWith('image/hei')
    ) {
        return false;
    }

    return (
        mime.startsWith('image/') ||
        mime.startsWith('video/') ||
        mime === 'application/pdf' ||
        IMAGE.includes(ext) ||
        VIDEO.includes(ext) ||
        ext === 'pdf'
    );
}

let reloadTimer: ReturnType<typeof setTimeout> | null = null;

function regenerate(items: FileItem[]): void {
    const ids = items.filter(canHaveThumbnail).map((item) => item.id);

    if (ids.length === 0) {
        return;
    }

    router.post(
        '/files/thumbs/regenerate',
        { ids },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                const url = window.location.href;

                if (reloadTimer) {
                    clearTimeout(reloadTimer);
                }

                // Only while the same listing is still on screen.
                reloadTimer = setTimeout(() => {
                    reloadTimer = null;

                    if (window.location.href === url) {
                        router.reload();
                    }
                }, RELOAD_AFTER_MS);
            },
        },
    );
}

const actions: FileActionDef[] = [
    {
        key: 'regenerate-thumbnail',
        icon: 'image',
        labelKey: 'thumbs.regenerate',
        group: 'info',
        order: 80,
        placement: 'item',
        visible: ({ item }) => isOwn(item) && canHaveThumbnail(item),
        run: ({ item }) => regenerate([item]),
    },
    {
        key: 'bulk-regenerate-thumbnails',
        icon: 'image',
        labelKey: 'thumbs.regenerateBulk',
        group: 'info',
        order: 80,
        placement: 'bulk',
        visible: ({ items }) =>
            items.every(isOwn) && items.some(canHaveThumbnail),
        run: ({ items }) => regenerate(items),
    },
];

export default actions;
