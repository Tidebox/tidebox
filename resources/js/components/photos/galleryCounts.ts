import type { PhotoChip } from '@/components/photos/types';

/**
 * The counts of a gallery last seen in this tab: the deferred props start
 * empty on every visit, so a return to the same gallery (another tab and
 * back, a jump on the date rail) shows these at once, and the fresh ones
 * replace them when they arrive. Memory only: a reload starts empty.
 */
export type GalleryCounts = {
    total?: number;
    undated?: number;
    kindCounts?: Partial<Record<PhotoChip, number>>;
};

const seen = new Map<string, GalleryCounts>();

/** The key of a gallery, or of one of its chips when given. */
export function galleryCountsKey(
    folderId: string | null,
    subfolders: boolean,
    chip?: PhotoChip,
): string {
    return `${folderId ?? ''}|${subfolders ? 1 : 0}|${chip ?? '*'}`;
}

export function rememberedCounts(key: string): GalleryCounts {
    return seen.get(key) ?? {};
}

export function rememberCounts(key: string, counts: GalleryCounts): void {
    const merged = { ...seen.get(key) };

    for (const [name, value] of Object.entries(counts)) {
        if (value !== undefined) {
            (merged as Record<string, unknown>)[name] = value;
        }
    }

    seen.set(key, merged);
}
