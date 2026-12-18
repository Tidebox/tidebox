# Changelog

All notable changes to the Tidebox server and web app are documented in this
file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
The Android app has its own changelog in its repository.

## [Unreleased]

## [0.3.0] - 2026-12-18

### Added

- Settings > Storage > Space for Tidebox: choose how much of the server
  disk Tidebox may use, in GB, with the disk shown as system and other
  apps, Tidebox files and the space still available. It cannot go below
  what is stored or leave less than 10 GB free on the disk; the choice is
  saved in the database over `TIDEBOX_STORAGE_QUOTA`.
- The theme (light, dark, system) is saved on the account: the web app
  and the Android app use the same one, and an open page follows a change
  made elsewhere within seconds. Mobile API: `GET`/`PUT /api/v1/appearance`
  (`appearance_sync`).
- Mobile API: `GET /api/v1/folders/{id}/children?media=hide` lists a
  folder without its photos and videos and says how many were left out
  (`hidden_media`), `media=only` lists just them, newest capture first
  (capability `files_without_media`).
- The "Pair a phone" dialog warns when Tidebox was opened through
  Cloudflare Access: the browser passes its sign-in but the phone app
  cannot, so pairing from that address would fail. It tells you to pair
  from an address the phone reaches directly, such as the Tailscale one.
- Mobile API revision 3 (additive, `api_version` stays 1): People and photo
  cleanup for the Android app. `GET /api/v1/people` and its endpoints list
  the people found in the photos, their photos and faces, and rename,
  hide, merge, choose the cover and move faces, as on the web (capability
  `people`, true when the ML service is configured and the task "faces"
  is allowed). `GET /api/v1/photos/bursts` lists bursts and similar shots
  with each shot's measured quality and the one to keep; the app trashes
  the others with the usual trash endpoints and can keep a group as it is
  (capability `photo_cleanup`). See docs/mobile-api.md.
- Upload links take at most 10 GiB in any 24 hours, all visitors together,
  so a link that leaks cannot fill the disk; the visitor is told to try
  again tomorrow. New setting `TIDEBOX_PUBLIC_UPLOAD_DAILY_BYTES` (default
  `10737418240`, `0` = no daily limit).
- Public share links can be reached from the internet on an instance that
  runs on `php artisan serve` (no nginx), through a Cloudflare Tunnel:
  `deploy/preview/share-router.php` puts PHP's built-in server behind the
  same walls as the nginx share block (only `/s/...` and the files those
  pages need, the visitor's real address from `CF-Connecting-IP`), with a
  user service `deploy/preview/cloudspace-preview-share.service`. New
  setting for it, `TIDEBOX_SHARE_GATEWAY_PEERS` (default `127.0.0.1,::1`).
  See docs/public-share-gateway.md.

### Changed

- The installer installs one fixed release: the copy published with each
  version pulls the images of that version from the public registry
  (`ghcr.io/tidebox/tidebox:X.Y.Z` and `-ml:X.Y.Z`) instead of `latest`,
  and downloads the smart search model from the public release
  `clip-xlmr-b32`. `./tidebox update` moves such an installation to the
  newest release (listed at `https://tidebox.dev/install/latest`), or to
  the one given (`./tidebox update 0.3.0`); images with any other tag are
  only pulled again, as before. Run the installer again on an installed
  folder to get the new `./tidebox` helper.
- The Files view no longer lists photos and videos: they are in Photos,
  and folder item counts leave them out. Search, Recent, Starred, WebDAV
  and the trash still show every file.
- Public share links also limit what one address does across all links at
  once: 240 page views, 20 password attempts, 120 downloads and 600 upload
  chunks a minute, on top of the existing per-link limits.
- On the public share host, pages are sent with
  `Strict-Transport-Security` (that host name only) and a
  Content-Security-Policy that no longer allows the map tile server.

### Fixed

- Mobile API: opening, checking and finalizing uploads count as transfers
  (1200 a minute), not JSON calls (120): a camera backup of small photos
  was refused with 429 after about 60 photos a minute and stopped.
- The "Powered by Tidebox" line under public share pages no longer links
  to the start page, which is a "not found" page on a dedicated share host
  and the sign-in form elsewhere.
- Public share pages no longer link the web-app manifest, which the share
  host does not serve.

### Security

- Visitors who are not signed in (public share pages, sign-in) no longer
  receive the server's storage figures, such as the free disk space.

## [0.2.0] - 2026-12-18

Install with one command (Docker, optional ML service), search photos by
what they show and by the text in them, People, smarter Duplicates with
photo quality and burst cleanup, and a Material 3 redesign of the whole app.

Upgrading from 0.1.0: run `php artisan migrate` (Docker updates run it
for you). The eleven new migrations are all additive and quick (new tables
or nullable columns, no data rewrite) and each has a working `down()`.
New settings are listed with their default in the entry that adds them.

### Added

- One-command installer `install/install.sh` (`curl -fsSL <url>/install.sh | sh`):
  asks the language (Italian or English), checks the machine (offers to
  install Docker on Linux), asks where to keep the files and which port to
  use, offers smart photo search (the ML service) with a recommendation
  from the processor and memory it found, writes a Docker Compose stack
  with random secrets, downloads and checks the ML model when chosen,
  starts it and prints the link that creates the account. A run that
  stopped half way resumes with the same choices when run again. Adds the
  `tidebox` helper (start, stop, status, logs, update, link) in the install
  folder.
- First-run page `/setup`: while no account exists, the owner account is
  created in the browser from the link the installer prints (new setting
  `TIDEBOX_SETUP_TOKEN`, default empty = no setup page).
- First-run wizard in the browser, five steps: language and time zone,
  the account, then optional security (passkey, two-step verification),
  features (smart search, trash retention, file versions) and devices
  (phone pairing, WebDAV address). Afterwards a "First steps" notice on the
  files page ticks off uploading files, connecting the phone and a computer
  and protecting the sign-in. Migration `add_first_run_wizard` adds the
  `server_settings` table, where the wizard's server-wide choices are kept
  over the `.env` values, and marks existing accounts as already onboarded.
- `./tidebox ml on` and `./tidebox ml off` turn smart search on and off
  on a Docker install: "on" downloads the model (sha256 checked), writes
  `COMPOSE_PROFILES=ml` and `TIDEBOX_ML_URL` in `.env` and starts the ML
  service. Running the installer again on an installed folder now
  refreshes the `tidebox` helper, so older installs get the new command.
  On Docker installs Settings > Intelligence shows these steps instead of
  the virtualenv commands, which cannot work inside the container. New
  setting `TIDEBOX_DOCKER` (default `false`; `true` in the Docker image).
- `./tidebox import <folder>` brings a folder of the server into the
  files on a Docker install (mounted read-only into a one-off container,
  read-write only with `--mode=move`), and `./tidebox backup` dumps the
  database on demand. Installs made before this keep their old helper;
  `docs/import.md` gives the equivalent `docker compose` command.
- Docker installs now dump the database every night at 01:30 UTC from the
  scheduler container, so Settings > Backups no longer reports the backup
  as overdue after a day and a half. New setting
  `TIDEBOX_BACKUP_SCHEDULE` (default `false`; `true` in the Docker image);
  bare-metal servers keep their root cron job. New Docker installs keep 7
  dumps instead of 3 (`TIDEBOX_BACKUP_KEEP`); existing ones keep their
  value.
- `docs/RESTORE.md` and `docs/install.md` explain what to copy off a
  Docker install and how to restore it from that copy.
- Servers that never publish the Android app themselves (every Docker
  install) now take new versions from the public release feed on
  tidebox.dev once a day, so paired phones keep updating over the air.
  Only releases for the app's package and signed with the official
  certificate are downloaded, and the file must match the feed's size and
  SHA-256. New command `tidebox:app-fetch`; new settings
  `TIDEBOX_APP_RELEASES_FEED` (default empty, off; set in the Docker image)
  and `TIDEBOX_APP_RELEASES_SIGNING_CERT` (default: the official
  certificate). The feed format is in `docs/mobile-api.md`.
- Desktop sync guide (`docs/desktop-sync.md`): keep a folder of a
  computer in sync with Tidebox through rclone over WebDAV, both ways
  (`rclone bisync` every 10 minutes from the Windows Task Scheduler, a
  systemd timer or a LaunchAgent), with the remote settings, the filters
  that keep Office and macOS lock files out, conflict and deletion
  behaviour, how to check it, and the results of testing it.
- Settings > Intelligence and the optional ML service `tidebox-ml` (folder
  `ml/`, Python, CPU only), on which search by content, text in pictures
  and People are built. The page shows the service's state, switches each
  analysis on or off (faces stays off until switched on), pauses, shows
  progress and can analyse everything again. New settings `TIDEBOX_ML_URL`
  (empty: off, the default), `TIDEBOX_ML_TOKEN`, `TIDEBOX_ML_TASKS`
  (default `clip,ocr,faces`), `TIDEBOX_ML_TIMEOUT` (default 60); new
  tables `ml_analyses` and `ml_settings` (additive migration); new command
  `tidebox:ml-scan`, scheduled every 5 minutes while the service is
  configured; `tidebox:doctor` checks the service. The service itself
  reads `TIDEBOX_ML_TOKEN` (required, at least 24 characters, the same
  value as Tidebox's), `TIDEBOX_ML_HOST` (default `127.0.0.1`),
  `TIDEBOX_ML_PORT` (default `8091`), `TIDEBOX_ML_MODELS_DIR` (default
  `models` in the folder it is started from), `TIDEBOX_ML_MAX_UPLOAD_MB`
  (default 25) and `TIDEBOX_ML_MAX_MEGAPIXELS` (default 80). See
  `docs/ml.md`.
- Settings > Intelligence follows the analysis live: while photos wait,
  the progress bars and counts update every few seconds, with an estimate
  of the time left at the pace of the last hour. A chart shows the photos
  analysed per hour (last 24 hours) or per day (last 7 or 30 days) for
  each feature.
- Search photos by what they show ("dog on the beach", "tramonto"), in any
  language, with the optional ML service: a search field on the gallery,
  a results page, a row of matching photos above the file search results,
  and `GET /api/v1/photos/search` for the app (capability
  `photo_content_search`). Needs the `clip` model files (see `docs/ml.md`).
  New table `ml_embeddings` (additive migration).
- Text in pictures (optional ML service, task "ocr"): the service reads
  the text of every photo (receipts, signs, screenshots, scans) and file
  search finds a picture by the words in it as well as by its name, on the
  web and in the mobile API. The details panel shows "Text in the picture"
  with a copy button; `GET /api/v1/files/{id}/text` returns it (capability
  `picture_text`). It uses RapidOCR with the PP-OCRv6 small models
  (Apache 2.0), installed with the service: no extra download. New table
  `ml_texts` (additive migration).
- People (optional ML service, task "faces", off until switched on in
  Settings > Intelligence): the service finds the faces in every photo and
  Tidebox groups the same person together in Photos > People. Name a
  person, merge two groups of the same person, move a wrong face to
  someone else, hide a person, pick the face used as their photo, and see
  all the photos of someone. It uses OpenCV's YuNet (MIT) and SFace
  (Apache 2.0) models, downloaded with the new `tidebox-ml fetch-models`
  command and checked against pinned SHA-256 sums; the Docker image
  includes them. New tables `ml_faces` and `ml_people` (additive
  migration); tidebox-ml 0.4.0 (reinstall the service and run
  `tidebox-ml fetch-models` to get it). New service setting
  `TIDEBOX_ML_BUNDLED_MODELS_DIR` (default empty; set in the Docker image).
- Duplicates finds copies that are not byte-identical: the same photo
  resized, recompressed or converted (perceptual hashes of the thumbnail,
  confirmed block by block so photos that differ only in a caption are not
  mixed up), the same video re-encoded in another format (five frames
  compared), and the same PDF or DOCX text saved in different files. The
  page shows them in tabs (Identical, Same photo, Same video, Same document)
  with the copies side by side, suggests the copy to keep and says why
  (highest resolution, the original rather than a copy from a messaging app
  or named as a copy, with camera details or position, shared or starred),
  and can apply every suggestion of a page at once. New table
  `file_fingerprints` (additive migration); new command
  `tidebox:fingerprints`, scheduled every 10 minutes; new optional setting
  `TIDEBOX_PDFTOTEXT` (default `pdftotext`, from poppler-utils).
- Duplicates: a "Similar shots" tab groups different photos of the same
  scene taken minutes apart (bursts, retakes), so you can keep the best
  one. Shown only when the ML service has analysed the photos; not counted
  in the space to reclaim.
- Photo quality: every photo gets a sharpness and exposure score, shown
  as "Quality N" on the Duplicates page with notes such as "blurry",
  "dark" or "too bright". It is measured with ffmpeg by
  `tidebox:fingerprints`, without the ML service. New tables
  `file_quality` and `duplicate_dismissals` (additive migrations).
- Duplicates has a Bursts tab: photos taken a few seconds apart that look
  alike are grouped, the sharpest, best exposed shot is pre-selected, and
  one button keeps the chosen shots and moves the rest to the trash (undo
  in the toast). It needs no ML service. "Keep them all" on a burst or a
  group of similar shots hides that group for good (undo in the toast); it
  comes back only if its files change.
- A personal avatar: an icon on a colour, an uploaded picture or one of
  your photos, picked from the account menu ("Change avatar"). Pictures
  are cropped to a square and re-encoded on the server, and kept in the
  database (new table `user_avatars`, new nullable columns on `users`:
  additive migration).
- Folders can have a colour and an icon, picked when the folder is created
  or later with "Customize" in its menu; listings, the grid and the list show
  them. The mobile API returns `color` and `icon` on every FileItem and
  accepts them on `POST /api/v1/folders` and `PATCH /api/v1/files/{id}`
  (capability `folder_appearance`). Migration
  `2026_12_11_100000_add_appearance_to_files` adds two nullable columns and
  rebuilds the change-log triggers (quick, no data rewrite).
- New folder dialog with name, colour, icon, a live preview and "Open the
  folder after creating it", replacing the inline new-folder row.
- Automatic folder classification: while a new folder's name is typed, its
  colour and icon follow what the name says it holds (bills, photos, work,
  school, travel, code and more, in Italian and English) until the owner
  picks them by hand.
- Appearance > Colours: pick the palette of the whole app, from six presets
  (Tide, the default, Ocean, Forest, Lavender, Rose, Amber) or any colour,
  turned into a full Material 3 palette for the light and dark theme. It is
  saved on the account, so every device follows it. Adds a nullable
  `palette` column to `users` (migration `add_palette_to_users`, additive).
- The app's own right-click menu everywhere: the browser's menu no longer
  opens. Empty space in a folder offers New folder, Upload, Select all and
  Details; text fields offer Cut, Copy, Paste and Select all; links offer
  Open, Open in new tab and Copy link; elsewhere Back, Forward and Reload.
  Long-press on a text field on a phone keeps the system's own handles.
- Gentle motion: pages fade in on navigation, the first items of a folder
  appear in a short cascade, items moved to the trash shrink away, and the
  details card, menus and selection bar slide or grow in. Reduced-motion
  settings are respected.
- Settings > About: the running version, what's new (every release of this
  changelog, newest first, folded by version, with its added, changed and
  fixed entries) and the credits, with a link to the author's GitHub
  profile.

### Changed

- Tidebox is licensed under the GNU Affero General Public License v3.0 or
  later (`LICENSE`). Anyone may use, change and share it; whoever offers a
  changed version as a network service must publish its source.
- The "keep this one" suggestion in Duplicates weighs sharpness and
  exposure: between shots it prefers the sharpest, best exposed one; between
  copies of one picture quality only breaks ties after resolution, original
  format and name. `tidebox:fingerprints` now also measures photo quality
  in the time left after the fingerprints (`--no-quality` skips it).
- Duplicates: photos and videos are still compared side by side, with
  lower previews; documents and other files are listed as compact rows,
  so more groups fit on screen.
- Settings > Intelligence writes the setup commands for this server: real
  paths of `ml/` and `.env`, and the shell detected from the user Tidebox
  runs as (bash/zsh, fish or PowerShell), with a picker and a copy button
  per step. tidebox-ml looks for `models/` in the folder it is started
  from.
- New app shell: the sidebar is a floating card with pill-shaped entries
  and one "+ New" menu (new folder and new text or Markdown file on a
  folder listing, upload files, upload a folder) in place of the two upload
  buttons; from desktop width it replaces the toolbar's "+ New", which
  stays on phones. The top bar has no border; the account (avatar, name
  and the account menu, with Settings as a gear next to it) sits at the
  bottom of the sidebar.
- Sidebar entries are organised by what is there: without starred folders
  they come in groups (Files, Recent, Starred; Collections; Clean up) with
  Settings under the storage card; once folders are starred they appear as
  "Quick access" with their colour and icon (the parent's name tells two
  folders of the same name apart), and Trash, Duplicates and Settings become
  a row of icons. The backup warning sits in the storage card.
- Files toolbar: one "+ New" menu (new folder, new text or Markdown file,
  upload files, upload a folder) on the left, and one "View" menu on the
  right with layout, tile size, sort column and direction and the keyboard
  shortcuts; the details toggle stays as its own button.
- The top bar search is a larger filled field with a Filters menu (type,
  date, starred only) that opens the results already filtered; a badge
  counts the filters in use.
- The details panel is a floating card beside the listing, with a large
  preview, chips for kind, size and star, and the facts in a grouped list.
- Selection actions moved to a floating bar at the bottom of the listing
  (move, copy, download, trash, and a menu with the rest); it compacts when
  the column is narrow.
- The file right-click menu shows what it acts on (name, kind, size) and a
  row of quick buttons (share, download, star, rename, trash) above the
  other actions.
- Move and Copy: the dialog follows the design system (dialog surface,
  filter chips, kit inputs and buttons, full screen on phones), shows the
  full path of the chosen folder and offers the last folders used as
  one-tap shortcuts (kept in the browser). When a name is taken, the two
  files are compared side by side (size, date, which one is newer) and the
  choice is a segmented button.
- File preview: files open full screen, like photos. The top bar keeps
  Back, the name with type, size and position, Star, Share and Download;
  the other actions are in its menu. Previous and next sit at the sides
  of the file (under it on a phone).
- Version history: earlier versions are shown on a timeline grouped by
  day, with Restore always in view and Download and Delete in each
  version's menu. The current content sits on top, and the summary and
  history settings follow the list instead of taking room at the bottom.
- Sharing page redesigned: links are listed in two groups, active ones
  first, then the expired ones and those of items in the trash, with filter
  chips (with password, file requests). Each row says in one line what the
  link allows, until when and how often it was used; "Copy link" is at
  hand, the other actions are in a menu, and an expired link offers
  "Renew". Revoking asks through the standard confirmation dialog.
- The Share window follows the same look: existing links are one row each
  (address, what it allows, expiry, visits) with Copy at hand and Edit,
  Open and Revoke in a menu; the form picks the permission with a
  segmented button, the expiry with chips and the password with a switch.
- Add to album: albums are listed with larger covers and "New album" as
  the first row, which opens the name field in place; the window keeps
  its height while searching, so the list does not jump. On a phone it
  is a bottom sheet. Naming or renaming an album uses the standard
  dialog.
- Settings open as a large window over the app (full screen on a phone)
  and were redesigned page by page: a menu with a live summary under each
  entry (two-step verification on, space used, backup late, theme), and
  settings grouped in rounded cards of rows. Closing the window goes back
  to the page it was opened from. Appearance shows previews of the themes;
  Storage a segmented usage bar; Backups a status card with the run button.
- Settings: Backup shows its three parts (database copy, copy off the
  server, integrity check) as coloured tiles next to the overall state;
  the Storage bar shows what the used space is made of (against the
  quota when there is one); Connections is split into "Phones" and
  "Computers and WebDAV" tabs (`?tab=webdav` opens the second). The
  settings window no longer starts with a focus ring on Profile, and the
  space used in its menu follows the app language.
- Sign-in pages: one centred card with the logo and the form, the same on
  a computer and on a phone. The promotional side panel is gone: whoever
  reaches this page already runs Tidebox.
- No more browser-drawn pickers: every drop-down, date, time and colour
  picker is now a Tidebox control in the Material 3 style of the rest of
  the app, the same in every browser, theme and phone. The search filters
  and sort, the Duplicates size filter and the merge option of move / copy
  open rounded menus; a custom search range is picked on a calendar (one
  click for the start, one for the end); a link's custom expiry uses a
  calendar plus an hour and minute field; Settings > Appearance picks any
  colour from a colour area, a hue slider or its hex code.
- Photos > Places is redesigned: a small map on top with a photo pin per
  city (it opens the full Map tab), chips to show a single country, and the
  cities as large photo cards with the name over the picture. Country codes
  replace the flag emoji, which Windows shows as two letters.
- The photo map fills the page with round photo pins and floating zoom
  controls; a pin or cluster opens a floating card (a bottom sheet on
  phones) named after its place, with the region, the number of photos
  and their dates, and the map moves so the place stays in view.
- The photo timeline has rounded tiles with small gaps, a video's length
  in its corner and the star badge; month headers stay on top while their
  photos scroll by and name the places of the month; a selected photo
  shrinks inside a coloured frame. A date rail beside the grid lists every
  month of the library by year and jumps to any of them, also to months
  not loaded yet (the gallery then opens at that month and loads newer
  photos while scrolling up).
- The photo viewer has floating controls: the actions sit in a pill over
  the photo, the filmstrip and the position in a pill at the bottom, and
  the details open as a dark floating card beside the photo, with the
  exposure values as tiles.
- A folder with photos shows a "Files | Gallery" switch in its toolbar
  instead of a lone Gallery button; the folder's gallery shows the same
  switch to go back.
- New logo: a "T" whose crossbar is a wave, with the amber moon beside it.
  The favicon, app icons and every page that shows the logo use it.
- Labels on thumbnails (video length, RAW and other kinds, album cover)
  look the same in every grid; success, error and warning messages
  (sign-in, phone pairing, app passwords) and the shade behind the
  shortcuts and editor dialogs follow the theme colours.
- Toasts are floating pills with a coloured icon for their kind (done,
  error, warning), in the colours of the theme; in the dark theme they
  were black.
- Starred items are marked by a small round badge on the corner of their
  icon (in the grid of files, next to the name) instead of a loose yellow
  star.
- Menus have rounded corners and inner padding: the highlighted entry is a
  rounded pill that no longer touches the menu's edge.
- Buttons keep their shape while pressed (no more corner morph).
- Grid tiles show a faint state layer on hover instead of zooming the
  preview.
- Scrollbars are a thin rounded pill in the theme's colours, without
  arrows, in every browser.
- Strips that scroll sideways on a phone (tabs, chips, breadcrumbs) no
  longer show a scrollbar.

### Fixed

- `tidebox:ml-scan` no longer runs out of memory on long runs: each
  photo sent to the ML service left its bytes in memory until PHP's
  garbage collector happened to run, so a scan of a few hundred photos
  went past a 128 MB `memory_limit` and stopped.
- Settings > Connections told rclone users to pick vendor `other`, with
  which rclone cannot keep modification times and silently skips an edit
  that leaves a file's size unchanged; it now says vendor `owncloud`. The
  same page said WebDAV lock and metadata files are deleted after a week;
  they are deleted a day after their last write.
- Opening the Photos page no longer shifts the layout: the date rail
  months, the undated-photos notice and the content search field come with
  the page, so the rail is drawn in the first frame and never narrows the
  grid; the type chips stay on one scrolling line, the empty ones fade out
  while the others slide into place, and thumbnails fade in. Returning to a
  gallery shows its last counts at once. On phones the notice's button now
  wraps under the text.
- The Photos page no longer reflows every tile while it loads more
  photos: the loading indicator sat beside the grid and took a column
  away. Photos and albums now show placeholder tiles where the next
  photos will appear.
- Setting a folder's colour or icon works again: a typo in the colour list
  made the server fail on every request that read it.
- The menu of a file or folder (right click or the ⋮ button) and the
  app's right-click menu no longer run past the bottom of the window, under
  the taskbar, when opened low on the screen: they open above the pointer
  when there is no room below and, in a very short window, fit its height
  and scroll.
- Escape now closes confirmation dialogs and the New file dialog.
- With the details card open the page no longer scrolls by one pixel.
- Icons no longer change width when the icon font finishes loading, which
  made buttons and tabs shrink a moment after every page load.
- The upload panel's "done" tick uses the theme's success colour instead
  of a fixed green, so it follows the palette and dark theme.
- Local development on Windows: blob writes no longer fail because Windows
  refuses to flush a file opened read-only.

## [0.1.0] - 2026-12-11

First versioned baseline of Tidebox (formerly CloudSpace). Everything below
was built before versioning started and is listed here as one release.

### Added

- File manager: folders, upload (resumable chunked sessions, folder upload,
  drag and drop, conflict policies), download with HTTP Range, streaming zip
  downloads, move and copy with keep both / replace / merge / skip, rename,
  star, trash with retention, file versions with restore, duplicate finder.
- Search: case- and accent-insensitive, multi-term, filters by type, date,
  size and starred, result locations.
- Previews: images with preview renditions, video and audio, PDF, Markdown,
  DOCX, spreadsheets and CSV, an in-browser text and code editor;
  server-side thumbnails for images, videos and PDFs.
- Photos: timeline by capture date, type filters (photos, videos,
  screenshots, selfies, panoramas, RAW), map, places from an offline
  GeoNames dataset, automatic albums (trips, events, on this day, places,
  years, cameras) and manual albums; full-screen viewer with zoom,
  filmstrip, slideshow and metadata panel.
- Sharing: public links with password, expiry and view-only or download
  permission, upload-only links, share management.
- WebDAV endpoint with app passwords, locks and OS client compatibility.
- Mobile API v1 (revision 2) for the Android app: pairing by QR code,
  device tokens, file API, uploads, change feed, shares, albums, photo
  metadata, over-the-air app updates; QR quick sign-in approved from the
  phone.
- Live activity: uploads from other devices shown in real time, listings
  refreshed by themselves.
- Backups: database dump command and backup status in Settings.
- Import command for existing directory trees (Seafile migration).
- Material 3 design system shared with the Android app, light and dark
  themes, English and Italian user interface, installable PWA.
- Docker image, Gitea Actions pipeline and the DEV environment on
  dev.tidebox.dev.
- `VERSION` file as the single source of the server version, exposed as
  `config('app.version')` and as `server.version` in
  `GET /api/v1/capabilities`.

### Security

- Single-user hardening: registration and password reset closed by
  default, trusted proxies limited to the local proxy, security headers and
  a strict Content Security Policy, rate limits on sign-in, public shares and
  WebDAV, quota and free-disk limits enforced while streaming.

[Unreleased]: https://github.com/tidebox/tidebox/compare/v0.3.0...main
[0.3.0]: https://github.com/tidebox/tidebox/releases/tag/v0.3.0
[0.2.0]: https://github.com/tidebox/tidebox/releases/tag/v0.2.0
