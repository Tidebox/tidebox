import type { Photo } from '@/components/photos/types';
import { formatDate, formatNumber } from '@/composables/useFormat';
import { i18n } from '@/i18n';

/**
 * The capture metadata of a photo or video, as the gallery sends it (see
 * docs/photo-metadata.md). Every field can be null or missing: an item
 * that was never analysed has none of them, a screenshot has no camera, a
 * photo without GPS has no place. The viewer hides what is missing.
 */
export interface PhotoCamera {
    make?: string | null;
    model?: string | null;
    lens?: string | null;
}

export interface PhotoExposure {
    focal_length_mm?: number | string | null;
    aperture?: number | string | null;
    /** Seconds (0.004) or a fraction as text ("1/250"). */
    exposure_time?: number | string | null;
    iso?: number | string | null;
    /** Fired or not; some sources send the EXIF text or code. */
    flash?: boolean | number | string | null;
}

export interface PhotoGps {
    lat?: number | null;
    lng?: number | null;
    alt?: number | null;
}

export interface PhotoPlace {
    city?: string | null;
    region?: string | null;
    country?: string | null;
    country_code?: string | null;
}

export interface PhotoMetadata {
    width?: number | null;
    height?: number | null;
    media_kind?: string | null;
    /** Seconds, for a video. */
    duration?: number | null;
    camera?: PhotoCamera | null;
    exposure?: PhotoExposure | null;
    gps?: PhotoGps | null;
    place?: PhotoPlace | null;
    taken_at?: string | null;
}

type Loose = Record<string, unknown>;

function isObject(value: unknown): value is Loose {
    return typeof value === 'object' && value !== null;
}

/**
 * The metadata of an item. The fields are read from the item itself and,
 * as a fallback, from a nested `metadata` or `meta` object, so the viewer
 * works whichever shape the gallery settles on.
 */
export function photoMeta(photo: Photo | null | undefined): PhotoMetadata {
    if (!photo) {
        return {};
    }

    const loose = photo as unknown as Loose;
    const nested = [loose.metadata, loose.meta].find(isObject) ?? {};

    const pick = <T>(key: keyof PhotoMetadata): T | null => {
        const own = loose[key];

        if (own !== undefined && own !== null) {
            return own as T;
        }

        const inner = nested[key];

        return inner === undefined || inner === null ? null : (inner as T);
    };

    return {
        width: positive(pick<number>('width')),
        height: positive(pick<number>('height')),
        media_kind: pick<string>('media_kind'),
        duration: positive(pick<number>('duration')),
        camera: objectOrNull<PhotoCamera>(pick('camera')),
        exposure: objectOrNull<PhotoExposure>(pick('exposure')),
        gps: objectOrNull<PhotoGps>(pick('gps')),
        place: objectOrNull<PhotoPlace>(pick('place')),
        taken_at: pick<string>('taken_at') ?? photo.taken_at,
    };
}

function positive(value: unknown): number | null {
    const number = typeof value === 'string' ? Number(value) : value;

    return typeof number === 'number' && Number.isFinite(number) && number > 0
        ? number
        : null;
}

function objectOrNull<T>(value: unknown): T | null {
    return isObject(value) ? (value as T) : null;
}

function text(value: unknown): string {
    return typeof value === 'string' ? value.trim() : '';
}

function capitalise(value: string): string {
    return (
        value.charAt(0).toLocaleUpperCase(i18n.global.locale.value) +
        value.slice(1)
    );
}

// ── Dates ───────────────────────────────────────────────────────────────────

/** "Saturday, December 5, 2026" / "Sabato 5 dicembre 2026". */
export function longDate(value: string | null | undefined): string {
    const formatted = formatDate(value, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });

    return formatted ? capitalise(formatted) : '';
}

/** "5:30 PM" / "17:30". */
export function shortTime(value: string | null | undefined): string {
    return formatDate(value, { hour: 'numeric', minute: '2-digit' });
}

// ── Place ───────────────────────────────────────────────────────────────────

/** "Bologna, Italy"; the region stands in for a missing city. */
export function placeLabel(place: PhotoPlace | null | undefined): string {
    if (!place) {
        return '';
    }

    const local = text(place.city) || text(place.region);
    const country = text(place.country);

    return [local, country].filter((part) => part !== '').join(', ');
}

/** Every part of the place, most specific first, without repeats. */
export function placeLines(place: PhotoPlace | null | undefined): string[] {
    if (!place) {
        return [];
    }

    const parts = [text(place.city), text(place.region), text(place.country)];

    return parts.filter((part, i) => part !== '' && parts.indexOf(part) === i);
}

export interface Coordinates {
    lat: number;
    lng: number;
    alt: number | null;
}

export function coordinates(
    gps: PhotoGps | null | undefined,
): Coordinates | null {
    const lat = Number(gps?.lat);
    const lng = Number(gps?.lng);

    if (
        gps?.lat === null ||
        gps?.lat === undefined ||
        gps?.lng === null ||
        gps?.lng === undefined ||
        !Number.isFinite(lat) ||
        !Number.isFinite(lng) ||
        Math.abs(lat) > 90 ||
        Math.abs(lng) > 180
    ) {
        return null;
    }

    const alt = Number(gps.alt);

    return {
        lat,
        lng,
        alt:
            gps.alt === null || gps.alt === undefined || !Number.isFinite(alt)
                ? null
                : alt,
    };
}

/** "44.4949° N, 11.3426° E". */
export function coordinatesLabel(point: Coordinates): string {
    const lat = `${Math.abs(point.lat).toFixed(4)}° ${point.lat >= 0 ? 'N' : 'S'}`;
    const lng = `${Math.abs(point.lng).toFixed(4)}° ${point.lng >= 0 ? 'E' : 'W'}`;

    return `${lat}, ${lng}`;
}

export function openStreetMapUrl(point: Coordinates): string {
    const lat = point.lat.toFixed(6);
    const lng = point.lng.toFixed(6);

    return `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lng}#map=15/${lat}/${lng}`;
}

// ── Camera and exposure ─────────────────────────────────────────────────────

/**
 * "Apple iPhone 15 Pro"; the make is left out when the model already
 * starts with it ("Canon EOS R6", not "Canon Canon EOS R6").
 */
export function cameraLabel(camera: PhotoCamera | null | undefined): string {
    const make = text(camera?.make);
    const model = text(camera?.model);

    if (!model) {
        return make;
    }

    if (!make || model.toLowerCase().startsWith(make.toLowerCase())) {
        return model;
    }

    // "NIKON CORPORATION" + "NIKON Z 6": the first word is enough.
    const brand = make.split(/\s+/)[0];

    if (model.toLowerCase().startsWith(brand.toLowerCase())) {
        return model;
    }

    return `${make} ${model}`;
}

export function lensLabel(camera: PhotoCamera | null | undefined): string {
    return text(camera?.lens);
}

function numeric(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? value : null;
    }

    if (typeof value === 'string' && value.trim() !== '') {
        const parsed = Number(value);

        return Number.isFinite(parsed) ? parsed : null;
    }

    return null;
}

/** "ƒ/1.8". */
export function apertureLabel(value: unknown): string {
    const number = numeric(value);

    if (number !== null && number > 0) {
        return `ƒ/${formatNumber(Math.round(number * 10) / 10)}`;
    }

    return text(value);
}

/** "1/250 s", "0.5 s", "2 s". */
export function exposureTimeLabel(value: unknown): string {
    const raw = text(value);

    if (raw.includes('/')) {
        return raw.endsWith('s') ? raw : `${raw} s`;
    }

    const seconds = numeric(value);

    if (seconds === null || seconds <= 0) {
        return raw;
    }

    if (seconds < 0.5) {
        return `1/${Math.round(1 / seconds)} s`;
    }

    return `${formatNumber(Math.round(seconds * 10) / 10)} s`;
}

/** "24 mm". */
export function focalLengthLabel(value: unknown): string {
    const number = numeric(value);

    if (number !== null && number > 0) {
        return `${formatNumber(Math.round(number * 10) / 10)} mm`;
    }

    return text(value);
}

/** "ISO 100". */
export function isoLabel(value: unknown): string {
    const number = numeric(value);

    if (number !== null && number > 0) {
        return `ISO ${Math.round(number)}`;
    }

    return text(value);
}

/**
 * Whether the flash fired: true, false, or null when unknown. EXIF stores
 * a bit field whose lowest bit is "fired"; text values are matched loosely.
 */
export function flashFired(value: unknown): boolean | null {
    if (typeof value === 'boolean') {
        return value;
    }

    if (typeof value === 'number' && Number.isFinite(value)) {
        return (value & 1) === 1;
    }

    const raw = text(value).toLowerCase();

    if (!raw) {
        return null;
    }

    if (/^\d+$/.test(raw)) {
        return (Number(raw) & 1) === 1;
    }

    if (/(did not|not fired|no flash|off|non scattato)/.test(raw)) {
        return false;
    }

    if (/(fired|on|scattato)/.test(raw)) {
        return true;
    }

    return null;
}

// ── Size ────────────────────────────────────────────────────────────────────

/** "12.2 MP" for a photo of 4032 × 3024. */
export function megapixels(
    width: number | null,
    height: number | null,
): string {
    if (!width || !height) {
        return '';
    }

    const mp = (width * height) / 1_000_000;

    return `${formatNumber(mp >= 10 ? Math.round(mp) : Math.round(mp * 10) / 10)} MP`;
}

/** "4032 × 3024". */
export function dimensionsLabel(
    width: number | null,
    height: number | null,
): string {
    return width && height ? `${width} × ${height}` : '';
}

/** "0:42", "12:05", "1:02:03". */
export function durationLabel(seconds: number | null | undefined): string {
    if (
        seconds === null ||
        seconds === undefined ||
        !Number.isFinite(seconds)
    ) {
        return '';
    }

    const total = Math.max(0, Math.round(seconds));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

// ── Browser support ─────────────────────────────────────────────────────────

const DISPLAYABLE = new Set([
    'image/jpeg',
    'image/jpg',
    'image/pjpeg',
    'image/png',
    'image/webp',
    'image/gif',
    'image/avif',
    'image/bmp',
]);

/**
 * True when the browser can draw the original itself, so it can replace
 * the rendition when zooming in (a HEIC or RAW original cannot).
 */
export function originalIsDisplayable(photo: Photo): boolean {
    return (
        photo.kind === 'image' &&
        photo.url !== null &&
        DISPLAYABLE.has((photo.mime_type ?? '').toLowerCase())
    );
}
