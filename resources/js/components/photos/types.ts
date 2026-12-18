/** What a file is, worked out from its metadata (docs/photo-metadata.md). */
export type MediaKind =
    | 'photo'
    | 'video'
    | 'screenshot'
    | 'selfie'
    | 'panorama'
    | 'raw'
    | 'live'
    | 'animated'
    | 'scan';

export interface PhotoCamera {
    make: string | null;
    model: string | null;
    lens: string | null;
}

export interface PhotoExposure {
    /** Real focal length in millimetres (not the 35 mm equivalent). */
    focal_length_mm: number | null;
    /** f-number: 1.8 means f/1.8. */
    aperture: number | null;
    /** Seconds: 0.008 is 1/125 s. */
    exposure_time: number | null;
    iso: number | null;
    /** Whether the flash fired. */
    flash: boolean | null;
}

export interface PhotoGps {
    lat: number;
    lng: number;
    /** Metres, null when unknown. */
    alt: number | null;
}

/** Offline reverse geocoding (GeoNames), names in the page locale. */
export interface PhotoPlace {
    city: string | null;
    region: string | null;
    country: string | null;
    country_code: string | null;
}

/** The type chips of the timeline (PhotoTimeline::CHIPS). */
export type PhotoChip =
    | 'all'
    | 'photo'
    | 'video'
    | 'screenshot'
    | 'selfie'
    | 'panorama'
    | 'raw';

/**
 * One photo or video of the gallery, as sent by PhotosController (and the
 * album pages). The metadata fields follow docs/photo-metadata.md and are
 * null when unknown.
 */
export interface Photo {
    id: string;
    name: string;
    kind: 'image' | 'video';
    mime_type: string | null;
    /** Size formatted by the server (English); prefer formatBytes(size_raw). */
    size: string;
    size_raw: number | null;
    /** The original; null for a row without content. */
    url: string | null;
    /** Mid-size rendition of a large photo, or the original (versioned). */
    preview_url: string | null;
    download_url: string | null;
    /** Thumbnail of a photo, poster frame of a video. */
    thumb_url: string | null;
    /** Capture date (UTC, ISO 8601); the server orders by it, newest first. */
    taken_at: string | null;
    parent_id: string | null;
    is_starred: boolean;
    /** Pixels as displayed (EXIF orientation / video rotation applied). */
    width: number | null;
    height: number | null;
    /** Null until the file has been inspected. */
    media_kind: MediaKind | null;
    /** Seconds (videos). */
    duration: number | null;
    camera: PhotoCamera | null;
    exposure: PhotoExposure | null;
    gps: PhotoGps | null;
    place: PhotoPlace | null;
}

/** The `photos` scroll prop: one or more merged pages. */
export interface PhotoPage {
    data: Photo[];
    previous_cursor: string | null;
    next_cursor: string | null;
    current_cursor: string | number;
}

/** The folder shown as a gallery (?folder=). */
export interface GalleryFolder {
    id: string;
    name: string;
    parent_id: string | null;
}

/** The cover of an album tile. */
export interface TileCover {
    id: string;
    kind: 'image' | 'video';
    thumb_url: string | null;
}

/** One automatic album (App\Services\AutoAlbums), as listed. */
export interface AutoAlbum {
    key: string;
    type:
        | 'trip'
        | 'event'
        | 'year_ago'
        | 'on_this_day'
        | 'city'
        | 'country'
        | 'year'
        | 'kind'
        | 'camera';
    section:
        | 'memories'
        | 'trips'
        | 'events'
        | 'places'
        | 'years'
        | 'kinds'
        | 'cameras';
    title: string;
    count: number;
    /** UTC ISO dates of trips and events. */
    from: string | null;
    to: string | null;
    cover: TileCover | null;
}

/** An automatic album shown in the album page. */
export interface AutoAlbumInfo {
    key: string;
    type: AutoAlbum['type'];
    from: string | null;
    to: string | null;
    /** Most photos "Save as album" copies. */
    save_max: number;
}

/** Where trips are measured from. */
export interface HomePlace {
    place_id: number;
    city: string | null;
    country_code: string | null;
    /** True when worked out (the city with most photos), false when chosen. */
    automatic: boolean;
}

export interface PlaceCity {
    id: number;
    name: string;
    region: string | null;
    count: number;
    album_key: string;
    cover: TileCover | null;
    /** Centre of the city's photos (web Places page only). */
    lat?: number | null;
    lng?: number | null;
}

export interface PlaceCountry {
    code: string;
    name: string;
    count: number;
    album_key: string;
    cover: TileCover | null;
    cities: PlaceCity[];
}

/** A person of the People tab (ML task "faces", App\Services\Ml\MlFaces). */
export interface Person {
    id: number;
    /** null until the owner names the person */
    name: string | null;
    hidden: boolean;
    photos: number;
    faces: number;
    cover_face_id: number | null;
    /** the small picture of the cover face */
    cover_url: string | null;
}

/** One person, with the years of its photos (the person page). */
export interface PersonDetails extends Person {
    /** YYYY-MM-DD of the oldest and newest photo with a date */
    from: string | null;
    to: string | null;
}

/** A face of a person (its Faces tab). */
export interface PersonFace {
    id: number;
    file_id: string;
    url: string;
}
