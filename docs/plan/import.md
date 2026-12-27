# Import from other clouds: plan (0.6.0)

Status: approved 2026-12-27 with a mockup (Settings > Import: where from and
archives, check, progress and result). I1 to I5 are written, I2 and I4 on
simulated exports only: no real one yet. The website guide comes with the
release.

## Goal

People leave a big cloud with a set of archives they downloaded. Unpacked by
hand those lose what matters: a photo's date, place, album and favourite sit
in a separate file next to it. 0.6.0 reads the archives as they are, shows
what is inside before copying anything, and puts photos and files in Tidebox
with dates, places, albums and favourites right.

What exists: `tidebox:import` brings a *directory of the server* into an
account (`docs/import.md`). It knows nothing about archives or the files next
to the photos, and needs a shell.

## Decisions

- **From archives, not from a live connection.** Since 31 March 2025 the
  Google Photos API gives an app only what that app uploaded, so the export
  is the way out that works for everybody. No account of another service is
  ever connected, no password asked.
- **Three sources in 0.6.0:** Google (Takeout: Photos and Drive), iCloud
  (privacy.apple.com: Photos and Drive), and any ZIP (Dropbox, OneDrive,
  Nextcloud and others give a folder as a ZIP): folders, names, dates.
- **ZIP only.** A ZIP has an index, so it can be checked in seconds and read
  entry by entry without unpacking it to disk. A `.tgz` must be read whole
  for each look: the page says to ask for ZIP.
- **Archives are ordinary files.** They are uploaded to a folder
  "Import archives" with the resumable upload Tidebox already has, or picked
  among the files already there (WebDAV, desktop). They count towards the
  space like any file. On the server, `tidebox:import` takes a folder of
  archives, for exports on a disk.
- **Check first, across all the parts.** The first pass reads every index and
  every information file (JSON, CSV), because a photo and its information may
  be in different parts. It writes nothing but its own list, and shows
  counts, space needed, what is already in Tidebox by name and size, photos
  without information, and which parts seem to be missing.
- **One photo once.** The export repeats a photo in its year and in each of
  its albums. Same content (SHA-256) in the account means one file; the
  albums point to it. That includes photos the phone already backed up: they
  are not copied, they only gain albums, favourite, description and a date or
  place they did not have.
- **Which date wins.** The one inside the photo, unless there is none or the
  service has one more than 24 hours away (somebody corrected it there).
  Place: the one inside the photo, else the service's (0,0 means none).
  These facts go in a table of their own, so that reading the photo again
  never loses them. The file itself is never rewritten.
- **Where things land:** `Imported/<source>/...`, photos by year. Photos show
  up in Photos as always. Deleting that folder undoes the copy.
- **In slices.** The import is a queued job that works for about a minute,
  saves where it is and goes to the back of the queue, so uploads,
  thumbnails and copies of other people go on meanwhile. It survives a
  restart and an update; "Stop" and "Continue" use the same state.
- **Nothing is deleted unless asked.** With "Delete the archives" an archive
  goes only after each of its files is stored with a matching checksum. When
  the space is not enough for archives and content together, the page
  proposes it and works one archive at a time.
- **For every account,** each into its own space and quota, not only admins.
- **Code of our own.** The best known importers are under licences Tidebox
  cannot take code from (immich-go is AGPL): formats are taken from public
  descriptions and real exports, never from their source.

## Safety of the archives

An archive is input from outside. Names go through `FileName` (no `..`, no
absolute paths, no links); entries are read as streams with their declared
size as the limit; the total is compared with quota and free disk before the
start and while writing; information files over 1 MB and archives with more
than 500,000 entries are refused; an encrypted or damaged entry is reported
and the rest goes on.

## Data (one additive migration)

- `imports`: id, user, source, options, counts, status (`checking`, `ready`,
  `running`, `stopped`, `done`, `failed`), target folder, times.
- `import_archives`: import, file (or path on the server), size, status.
- `import_entries`: import, archive, path, size, what it is, facts (date,
  place, albums, favourite, description), state, resulting file. Deleted 30
  days after the end; the counts and the list of errors stay.
- `media_facts`: file, taken at, place, description, source. Used by
  `MediaMetadata` and `MediaInspection`; the mobile API needs no change
  because the photo fields stay the same.

## Phases

**I1, the engine with any ZIP.** Tables, archive reader, check, slices,
duplicates by content, stop and continue; Google Drive and iCloud Drive
folders; `tidebox:import` with archives. Done when an archive over 4 GB and
one with 100,000 entries go in with a worker of 512 MB, killed and resumed
half way, and the manifest matches.

**I2, Google Photos.** Information files with every known name variant
(shortened names, `(1)` in either place, edited copies, video part of a live
photo), dates, places, descriptions, favourites, albums (translated folder
names too), archived photos as a choice, trash always left out.

**I3, Settings > Import** as in the mockup, phone width, dark theme, Italian
and English; description in the photo details.

**I4, iCloud Photos.** `Photo Details*.csv`, albums, favourites; hidden and
deleted photos left out and counted.

**I5, documents and review.** `docs/import.md`, `./tidebox import` with
archives, independent review; the website guide at release time.

## To verify on real exports

The descriptions found do not agree on, or do not say: how the current
`.supplemental-metadata.json` names are shortened, translated names of year
folders and album files, the date format of the iCloud CSV, how shared
albums and partner photos look. I2 and I4 start from a small real export
(some albums, one edited photo, one live photo, one photo without a place),
kept outside the repository and deleted afterwards. Without one, the phase
is built on the public descriptions and marked as not verified.

## Not in 0.6.0

`.tgz`; direct connections (WebDAV or API of another service); names of
people (Tidebox has its own faces); comments, shares and permissions of the
old service; Google Docs are taken as the Office files Takeout makes.

## Risks

- **Space:** until the archives are deleted an import takes about twice their
  size. The check says so before starting.
- **Time:** hundreds of GB take hours, thumbnails and faces longer; the page
  shows files and GB done, not a promise of the end.
- **Compressed copies:** photos a service saved in reduced quality differ
  from the originals of the phone, so both stay; the Duplicates page finds
  them.
- **Formats change without notice:** what is not recognised is imported as
  plain files and counted, never dropped.
