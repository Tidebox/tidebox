import axios from 'axios';
import {
    addItems,
    destroy,
    list,
    removeItems,
    show,
    store,
    update,
} from '@/actions/App/Http/Controllers/AlbumsController';

/**
 * Client of the album endpoints (AlbumsController). Every change answers
 * JSON; errors carry a machine code that albumErrorKey() maps to a
 * message of the `albums` namespace.
 */

export interface AlbumCover {
    id: string;
    kind: 'image' | 'video';
    thumb_url: string | null;
}

/** One album, as listed in the Albums tab and the "Add to album" dialog. */
export interface AlbumSummary {
    id: string;
    name: string;
    /** Photos and videos shown (the trashed ones are not counted). */
    count: number;
    /** The cover chosen by the owner; null when it is automatic. */
    cover_file_id: string | null;
    /** What the tile shows: the chosen cover or the newest item. */
    cover: AlbumCover | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface AddResult {
    album: AlbumSummary;
    /** Newly added. */
    added: number;
    /** Already in the album. */
    already: number;
    /** Not a photo or video of the owner outside the trash. */
    ignored: number;
}

export interface RemoveResult {
    album: AlbumSummary;
    removed: number;
}

/** Longest album name (Album::NAME_MAX). */
export const ALBUM_NAME_MAX = 120;

/** Ids per request (AlbumsController::MAX_IDS); larger selections are split. */
const IDS_PER_REQUEST = 5000;

/** Machine codes of the albums endpoints and their message keys. */
const CODE_KEYS: Record<string, string> = {
    invalid_name: 'albums.errors.invalid_name',
    invalid_ids: 'albums.errors.invalid_ids',
    invalid_cover: 'albums.errors.invalid_cover',
    nothing: 'albums.errors.nothing',
    not_found: 'albums.errors.not_found',
};

export function albumHref(id: string): string {
    return show.url(id);
}

function chunks(ids: string[]): string[][] {
    const unique = [...new Set(ids)];
    const parts: string[][] = [];

    for (let i = 0; i < unique.length; i += IDS_PER_REQUEST) {
        parts.push(unique.slice(i, i + IDS_PER_REQUEST));
    }

    return parts;
}

export async function fetchAlbums(): Promise<AlbumSummary[]> {
    const response = await axios.get<{ albums: AlbumSummary[] }>(list.url());

    return response.data.albums ?? [];
}

function sum(total: AddResult | null, next: AddResult): AddResult {
    if (!total) {
        return next;
    }

    return {
        album: next.album,
        added: total.added + next.added,
        already: total.already + next.already,
        ignored: total.ignored + next.ignored,
    };
}

/** Adds photos and videos to an album, a few thousand per request. */
export async function addToAlbum(
    albumId: string,
    ids: string[],
): Promise<AddResult> {
    let total: AddResult | null = null;

    for (const part of chunks(ids)) {
        const response = await axios.post<AddResult>(addItems.url(albumId), {
            ids: part,
        });

        total = sum(total, response.data);
    }

    if (!total) {
        throw new Error('nothing to add');
    }

    return total;
}

/** A new album, with these photos and videos in it. */
export async function createAlbum(
    name: string,
    ids: string[] = [],
): Promise<AddResult> {
    const [first = [], ...rest] = chunks(ids);
    const response = await axios.post<AddResult>(store.url(), {
        name,
        ids: first,
    });
    let total = response.data;

    for (const part of rest) {
        const next = await axios.post<AddResult>(addItems.url(total.album.id), {
            ids: part,
        });

        total = sum(total, next.data);
    }

    return total;
}

/** Takes items out of an album; the files stay where they are. */
export async function removeFromAlbum(
    albumId: string,
    ids: string[],
): Promise<RemoveResult> {
    let album: AlbumSummary | null = null;
    let removed = 0;

    for (const part of chunks(ids)) {
        const response = await axios.delete<RemoveResult>(
            removeItems.url(albumId),
            { data: { ids: part } },
        );

        album = response.data.album;
        removed += response.data.removed;
    }

    if (!album) {
        throw new Error('nothing to remove');
    }

    return { album, removed };
}

export async function renameAlbum(
    albumId: string,
    name: string,
): Promise<AlbumSummary> {
    const response = await axios.patch<{ album: AlbumSummary }>(
        update.url(albumId),
        { name },
    );

    return response.data.album;
}

/** Chooses the cover; null goes back to the newest item. */
export async function setAlbumCover(
    albumId: string,
    fileId: string | null,
): Promise<AlbumSummary> {
    const response = await axios.patch<{ album: AlbumSummary }>(
        update.url(albumId),
        { cover_file_id: fileId },
    );

    return response.data.album;
}

/** Deletes the album; its photos and videos are not touched. */
export async function deleteAlbum(albumId: string): Promise<void> {
    await axios.delete(destroy.url(albumId));
}

/** The `albums.errors.*` key of a failed request. */
export function albumErrorKey(error: unknown): string {
    if (axios.isAxiosError(error)) {
        const code = (error.response?.data as { code?: unknown } | undefined)
            ?.code;

        if (typeof code === 'string' && Object.hasOwn(CODE_KEYS, code)) {
            return CODE_KEYS[code];
        }

        const status = error.response?.status;

        if (status === 404 || status === 403) {
            return 'albums.errors.not_found';
        }

        if (!error.response) {
            return 'albums.errors.offline';
        }
    }

    return 'albums.errors.generic';
}

/** Trims the name and folds runs of white space, as the server does. */
export function cleanAlbumName(name: string): string {
    return name.replace(/\s+/gu, ' ').trim();
}
