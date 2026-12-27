# Photo metadata

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names and the backup dump names
> (`cloudspace-db-*.dump`). Settings are read from `TIDEBOX_*` first and from the
> old `CLOUDSPACE_*` names as a fallback; the old `cloudspace:*` artisan commands
> still work as hidden aliases.

Branch `pkg/photo-intel`. What Tidebox reads from the photos and videos
themselves (EXIF, ffprobe), how it is stored, and the fields the gallery,
the album pages, the lightbox and the mobile API receive.

## Contract: fields of a photo item

Every photo/video item sent to the web gallery (`photos/Index`, the `photos`
scroll prop), to an album page (`photos/Album`, manual and automatic
albums), to the map panel, and every item of the mobile API photo and album
endpoints carries these fields. The names are fixed; a value that is not
known is `null` (never missing, never an empty string or `0` standing for
"unknown").

| Field        | Type                                   | Meaning |
|--------------|----------------------------------------|---------|
| `width`      | `int \| null`                          | Width in pixels **as displayed**: EXIF orientation 5-8 and a video rotation of 90/270 degrees are already applied (width and height swapped). |
| `height`     | `int \| null`                          | Height in pixels as displayed (same rule). |
| `media_kind` | `string \| null`                       | One of `photo`, `video`, `screenshot`, `selfie`, `panorama`, `raw`, `live`, `animated`, `scan`. `null` while the file has not been inspected yet (right after an upload, before the queued job ran). |
| `duration`   | `float \| null`                        | Length in seconds (videos, and animated images when known). |
| `camera`     | `{make, model, lens} \| null`          | Each member is `string \| null`; the object is `null` when all three are unknown. `make` is cleaned up ("Apple", "SAMSUNG" as written), `model` never repeats the make. |
| `exposure`   | `{focal_length_mm, aperture, exposure_time, iso, flash} \| null` | `focal_length_mm`: `float \| null` (real, not 35 mm equivalent). `aperture`: `float \| null`, the f-number (`1.8` means f/1.8). `exposure_time`: `float \| null`, in seconds (`0.008` = 1/125 s; show `1/round(1/x)` when below 1). `iso`: `int \| null`. `flash`: `bool \| null`, whether the flash fired. The object is `null` when all five are unknown. |
| `gps`        | `{lat, lng, alt} \| null`              | Decimal degrees (WGS84, south/west negative) and altitude in metres (`float \| null`, below sea level negative). `null` when the file has no position. |
| `place`      | `{city, region, country, country_code} \| null` | Offline reverse geocoding of `gps` (GeoNames). Names in the request locale (Italian or English); `region` is the first-level division (Lombardia, California) and may be `null`; `country_code` is ISO 3166-1 alpha-2 upper case. `null` without `gps` or when nothing lies within 100 km. |
| `taken_at`   | `string \| null`                       | Capture date, ISO 8601 in UTC (the web gallery sends `2025-06-12T10:31:05.000000Z`, the mobile API `2025-06-12T10:31:05+00:00`). |

The items keep every field they had before (`id`, `name`, `kind` =
`image`/`video`, `url`, `preview_url`, `thumb_url`, `download_url`,
`mime_type`, `size`, `size_raw`, `parent_id`, `is_starred` on the web; the
`FileItem` fields in the API).

TypeScript shape (in `resources/js/components/photos/types.ts`):

```ts
export type MediaKind =
    | 'photo' | 'video' | 'screenshot' | 'selfie' | 'panorama'
    | 'raw' | 'live' | 'animated' | 'scan';

export interface PhotoCamera { make: string | null; model: string | null; lens: string | null }
export interface PhotoExposure {
    focal_length_mm: number | null;
    aperture: number | null;
    exposure_time: number | null;
    iso: number | null;
    flash: boolean | null;
}
export interface PhotoGps { lat: number; lng: number; alt: number | null }
export interface PhotoPlace {
    city: string | null;
    region: string | null;
    country: string | null;
    country_code: string | null;
}

// added to Photo:
width: number | null;
height: number | null;
media_kind: MediaKind | null;
duration: number | null;
camera: PhotoCamera | null;
exposure: PhotoExposure | null;
gps: PhotoGps | null;
place: PhotoPlace | null;
taken_at: string | null;
```

### How `media_kind` is decided

One value per file, the first rule that matches:

1. `video` - a `video/*` file.
2. `raw` - a camera raw format (mime `image/x-canon-cr2`, `image/x-nikon-nef`,
   ..., or the extensions cr2, cr3, nef, nrw, arw, srf, sr2, dng, orf, rw2,
   raf, pef, srw, 3fr, erf, kdc, mos, mrw, x3f, rwl, iiq).
3. `animated` - a GIF with more than one frame, an animated WebP (`ANIM`
   chunk) or an APNG (`acTL` chunk).
4. `screenshot` - no camera in EXIF and either "screenshot" (also
   "Screen Shot", "Schermata", "Bildschirmfoto", "Captura de pantalla",
   "Capture d'écran") in the name or the parent folder's name, or a PNG/WebP
   whose dimensions are those of a common phone, tablet or monitor screen.
5. `selfie` - the EXIF lens model names the front camera ("front", "FaceTime").
6. `panorama` - XMP says so (`UsePanoramaViewer`, equirectangular
   projection) or the long side is at least 2.2 times the short side
   (with at least 2000 pixels on the long side).
7. `live` - a Google/Samsung motion photo (XMP `MotionPhoto`/`MicroVideo`
   marker, Samsung `MotionPhoto_Data`).
8. `scan` - the name, the EXIF software or the camera model points at a
   scanner app or a flatbed scanner (CamScanner, Adobe Scan, Genius Scan,
   "scan", "Scansione").
9. `photo` - anything else.

## Storage

Table `media_metadata`, one row per inspected photo or video, keyed by
`file_id` (deleted with the file). `source_path` is the blob path
(`files.disk_path`) the row was read from: a row whose file now has another
blob (an overwrite, a restored version) is stale and is read again.

Columns: `width`, `height` (as stored in the file), `orientation` (EXIF
1-8), `camera_make`, `camera_model`, `lens`, `focal_length`, `aperture`,
`exposure_time`, `iso`, `flash`, `gps_lat`, `gps_lng`, `gps_alt`,
`duration`, `video_codec`, `media_kind`, `place_id` (GeoNames id),
`place_city`, `place_city_it`, `place_region`, `place_region_it`,
`place_country` (ISO code), `inspected_at`.

What another service knew about a photo is in the table `media_facts`, written
by an import (`docs/import.md`): `file_id`, `source`, `source_path`, `loose`,
`taken_at`, `gps_lat`, `gps_lng`, `gps_alt`, `description`. A file has a row
for each content it had since (`source_path` is the `disk_path` it is about),
so an older version that is restored finds its own again.
`MediaMetadata::preferred()` has the rule for the date: the one in the
content, unless there is none or the service's is more than 24 hours away. A
`loose` row only fills a gap: new content gets one from the content it
replaces (`File::replaceContents()`), an edited copy or the video of a live
photo from its photo. A position is taken from `media_facts` when the content
has none. Copies take what is known about their content along, copies for
another account only the date.

`media_metadata` is filled by:

- `App\Listeners\QueueMediaInspection` on every new content (upload, editor,
  WebDAV, copies, overwrite, restored version), which queues
  `App\Jobs\InspectMedia` after the transaction commits. An upload never
  waits for it and never fails because of it.
- `php artisan tidebox:media-scan` (capture dates, then the details of
  every photo and video without a current row; resumable, in batches,
  `--limit=` bounds a run, `--force` reads everything again,
  `--places` only recomputes places from the stored positions). The
  scheduler runs it nightly at 03:50 with `--limit=20000`.

## Places

`App\Services\Geo\ReverseGeocoder` finds the nearest populated place in a
GeoNames dump bundled in `resources/geo/` (cities with at least 1000
inhabitants, sections of cities and historical places left out; 162,468
places, 3.2 MB gzip, with their population: a district of a big city is
reported as the city when the position lies within the city's built-up radius), through a one-degree grid. Italian names come from the
GeoNames alternate names, country names from CLDR (pre-built into
`countries.json`). No request leaves the server. `scripts/geonames/build.php`
rebuilds the files.

Data: GeoNames (https://www.geonames.org/), licensed under CC BY 4.0. The
Places tab shows the attribution.

## Automatic albums

Computed, never stored as albums. See `App\Services\AutoAlbums`. Each one has
a key that describes its content by itself (so a link keeps working when the
cache is rebuilt):

| Key                          | Album |
|------------------------------|-------|
| `trip_2025-06-12_2025-06-15` | Every photo and video of those days (local dates): a trip |
| `event_<from>_<to>`          | A burst of photos within a few hours (UNIX seconds) |
| `yearago_2025-12-09`         | "Un anno fa oggi" |
| `onthisday_12-09`            | "In questo giorno", every past year |
| `year_2024`                  | One year |
| `city_<geonameid>`           | One place (city) |
| `country_<CC>`               | One country |
| `kind_<media_kind>`          | Video, Screenshot, Selfie, Panorami, RAW, ... |
| `camera_<base64url>`         | One camera (make and model) |

The list is cached per user and rebuilt when the gallery changed (the
scheduler checks every hour, `tidebox:auto-albums`). A trip is a run of
consecutive days (one day without geotagged photos may sit in between)
whose geotagged photos are more than 50 km from home; home is the city the
owner chose on the Automatic albums tab, else the most frequent city of all
photos.

The trip and event thresholds (`App\Services\AutoAlbums`): a trip has at
least 10 photos and lasts two days or more (or has 15 photos on its one
day); an event has at least 20 photos, at most 45 minutes apart, within
8 hours of one day, and is not part of a trip. Places and cameras need 5
photos; country albums appear when there is more than one country.

"Salva come album" (web, `POST /photos/auto/{key}/save {name}`) makes a
manual album with the photos of an automatic one (at most 20,000, newest
first); the files are referenced, never copied. The home place is chosen
with `PATCH /photos/auto/home {place_id|null}` (only a place where some of
the owner's photos were taken; `null` goes back to the automatic one) and
stored in `users.photo_settings`.

## Web pages

The Photos page has five tabs:

| Tab              | Route            | Page                     |
|------------------|------------------|--------------------------|
| Cronologia       | `/photos?kind=`  | `photos/Index` (type chips) |
| Mappa            | `/photos/map`    | `photos/Map`             |
| Luoghi           | `/photos/places` | `photos/Places`          |
| Album automatici | `/photos/auto`   | `photos/AutoAlbums`      |
| Album            | `/photos/albums` | `photos/Albums`          |

An automatic album opens in `photos/Album` with an `auto` prop
(`{key, type, from, to, save_max}`): read-only, with "Salva come album"
and "Aggiungi all'album".

The map uses Leaflet and Leaflet.markercluster (npm) and the tiles of
`https://tile.openstreetmap.org` with the OpenStreetMap attribution; the
Content-Security-Policy allows that host in `img-src` and nothing else.
The tiles are requested with `referrerpolicy=strict-origin-when-cross-origin`
(the OSM tile policy asks for a Referer; only the origin is sent). Points
come from `GET /photos/map/points` (`[id, lat, lng, thumbnail version,
video]`), the photos of a cluster from `POST /photos/map/items {ids}`.

Mobile API: see "Photos and albums" in [mobile-api.md](mobile-api.md)
(feature `photo_metadata`).

## After deploying

```sh
php artisan migrate                       # media_metadata, users.photo_settings
php artisan tidebox:media-scan         # details and places of the existing photos (resumable)
php artisan tidebox:auto-albums --force
```

The queue worker must run the `thumbs` queue (it already does for
thumbnails): new uploads are inspected there.
