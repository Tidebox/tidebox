import axios from 'axios';
import {
    home as homeAction,
    save as saveAction,
    show,
} from '@/actions/App/Http/Controllers/Photos/AutoAlbumsController';
import type { HomePlace } from '@/components/photos/types';

/** Client of the automatic album endpoints (Photos\AutoAlbumsController). */

export interface SaveResult {
    album: { id: string; name: string };
    added: number;
    /** The new album's page. */
    url: string;
}

export function autoAlbumHref(key: string): string {
    return show.url(key);
}

/** Turns an automatic album into a manual one (its photos are referenced, not copied). */
export async function saveAutoAlbum(
    key: string,
    name: string,
): Promise<SaveResult> {
    const response = await axios.post<SaveResult>(saveAction.url(key), {
        name,
    });

    return response.data;
}

/** Chooses the home place (null: automatic); the trips are worked out again. */
export async function setHomePlace(
    placeId: number | null,
): Promise<HomePlace | null> {
    const response = await axios.patch<{ home: HomePlace | null }>(
        homeAction.url(),
        { place_id: placeId },
    );

    return response.data.home;
}
