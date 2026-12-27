# Changelog

All notable changes to the Tidebox server and web app are documented in this
file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
The Android app has its own changelog in its repository.

## [Unreleased]

## [0.6.0] - 2026-12-28

Tidebox makes its own backups and restores a whole server from them with one
command, imports the exports of other clouds, writes e-mails, and works with
the new Android app, now open source.

Updating from an older version with Docker: run the installer again, as the
same user (`curl -fsSL https://tidebox.dev/install.sh | sh`, or
`... | TIDEBOX_DIR=<folder> sh` if Tidebox is not in the usual folder). On an
installed folder it only refreshes the `tidebox` command. Then run
`./tidebox update` in that folder. In this order the update also adds the new
`backup` service; if you updated first, run the installer and
`./tidebox update` once more. Then each phone needs the new app once (see
Changed). Without Docker: install restic and the OpenSSH client if you want
the new backups, and add `backup` to the queues of the worker
(`docs/backups.md`). The four database migrations are additive and quick, and
each has a working `down()`.

### Added

- Backups of the whole server, made by Tidebox itself with restic: every
  night the database is dumped, then the files of every account (with
  versions and trash), the dump and what a restore needs (APP_KEY, the
  server settings) go into an encrypted, deduplicated snapshot. Thumbnails
  and previews are left out because they are made again. Destinations: a
  second disk of the same computer (`./tidebox backup disk /media/disk`),
  another server over SFTP, signed in with a key of Tidebox's own and
  trusted only with the host key you confirmed, or S3-compatible storage
  (`./tidebox backup add sftp|s3 ...`), from the terminal or from
  Settings > Backups.
- One recovery key opens every backup. It is made with the first
  destination and shown once, in the terminal or on the page
  (`./tidebox backup key` gives it again, and so do Download and Show in
  Settings > Backups after your password). Keep it away from the server: without it
  the backups cannot be read.
- Retention: 7 daily, 4 weekly and 12 monthly backups by default
  (`TIDEBOX_BACKUP_KEEP_DAILY`, `TIDEBOX_BACKUP_KEEP_WEEKLY`,
  `TIDEBOX_BACKUP_KEEP_MONTHLY`); the space of removed backups is freed on
  Sundays. A weekly check reads 5 % of the stored data back
  (`TIDEBOX_BACKUP_CHECK_SUBSET`). The backup runs at
  `TIDEBOX_BACKUP_TIME` (default `01:30`) in the time zone chosen at the
  first run.
- Settings > Backups shows whether your files are safe, where the backups
  go and how each destination is doing (last backup, free space on the
  disk), and the last runs with the reason of any failure. From the page
  you add a disk, another server (the page shows its host key to compare
  and the line for its `authorized_keys`) or S3 storage, test and check a
  destination, turn it off or remove it, choose the time of the nightly
  backup and how many to keep, and download the recovery key. "Back up
  now" hands the backup to the backup service and the page follows it
  with a progress bar. In Docker the disk is still chosen in the terminal
  (`./tidebox backup disk`), since only the backup service sees it.
- Restore a whole server from its backups with one command on a new
  computer: `curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore`
  installs Tidebox as usual, then asks where the backups are (a disk,
  another server, S3 storage), the recovery key and which backup, brings
  back the files, the database and APP_KEY, checks every file and starts
  Tidebox; you sign in with your old account. In an installed Tidebox that
  has no accounts yet, `./tidebox restore` does the same. It never runs
  into a server with accounts, which keeps running, reads the backups
  without writing to them, and a restore cut short starts again where it
  stopped. Thumbnails are made again in the background. Backups then go on
  into the same destinations (switched off when another Tidebox runs on the
  same computer): other servers over SFTP get the line of the new computer's
  SSH key, shown at the end of the restore and by `./tidebox backup test`
  when a server refuses it.
- Recover files from a backup in Settings > Backups: choose a backup, look
  through your own files as they were then (by folder, by name, or only
  what is not there any more) and bring back the ones you need. They come
  back in a new folder, "Recovered on <date>", and nothing you have now is
  replaced; photos and videos show in Photos. For admins, each with their
  own files only. Next to it, "If the server breaks" shows how to restore
  everything on another computer.
- New commands: `tidebox:backup-run`, `tidebox:backup-check`,
  `tidebox:backup-destination` (list, add, test, enable, disable, init,
  remove, key) and `tidebox:restore`; in the helper,
  `./tidebox backup now|disk|list|add|test|init|enable|disable|remove|key|check`
  and `./tidebox restore`.
- New `backup` service in `docker-compose.yml`, added to existing installs
  by the `./tidebox update` of this version's helper: the same image working
  only the backup queue, with 1 GB of memory, and the only service that sees
  the backup disk (`TIDEBOX_BACKUP_DISK`, mounted at `/backup-disk`). A backup refuses to
  write when the disk is not connected, so an unplugged disk never fills
  the system disk.
- The Docker image includes restic and the OpenSSH client.
- E-mail and alerts (Settings, for admins): connect a mailbox, also one you
  already use, and Tidebox can write to you. The mailbox is saved only once
  a test message went out through it, otherwise the page says what is wrong;
  its password is stored encrypted. `MAIL_*` in `.env` still works, and the
  mailbox saved on the page wins over it.
- Alerts by e-mail: a backup that failed or is late, damaged backups or
  files, and space running out (less than `TIDEBOX_ALERT_LOW_SPACE_GB`,
  default 20, or less than a tenth of a smaller disk). One e-mail when a
  problem appears and one when it is over, never one a day. They go to the
  first admin, or to up to five addresses.
- Invites and password reset links can be sent by e-mail from Settings >
  Users. The page still shows the link to copy, and says whether the e-mail
  went out.
- "Forgot your password?" on the sign-in page, off until an admin switches it on
  in Settings > E-mail and alerts: a link by e-mail, valid for one hour and
  only once. The page gives the same answer whether or not the account
  exists.
- New command `tidebox:alerts` (every 15 minutes; `--list` shows what every
  check says without sending), and an `e-mail` line in `tidebox:doctor`.
  One additive database migration (`server_alerts`).
- `tidebox:import` takes ZIP archives as they are (`--from=zip`, `google` or
  `icloud`), so an export of another cloud goes in without unpacking it
  first. The archives are read before anything is written, to say what they
  hold, the space needed and which parts seem to be missing. Every file is
  checked against the archive's checksum, nothing that exists is replaced,
  and an interrupted import goes on where it was, also after a power cut.
  New settings with their defaults: `TIDEBOX_IMPORT_MAX_ENTRIES` (500000),
  `TIDEBOX_IMPORT_KEEP_DAYS` (30), `TIDEBOX_IMPORT_STEP_SECONDS` (60) and
  `TIDEBOX_IMPORT_STEP_MEDIA` (200). One additive database migration
  (`imports`, `import_archives`, `import_entries`).
- Exports of Google Photos (`tidebox:import <folder> --from=google`) keep
  what Google knew about the photos: date, place, description, favourites
  and albums, also when a photo and its information are in different parts of
  the export. A photo that is in its year and in albums is stored once.
  Photos already in the account are not stored again, they only gain what
  they did not have. The trash is never imported; the archive is, unless
  `--skip-archived` is given to `tidebox:import-archives`. Written from
  public descriptions of the format and not yet tried on a real export. One
  additive database migration (`media_facts`, `import_folders`).
- Settings > Import, for every account: bring photos and files from Google,
  iCloud or any other service with the ZIP archives it gives. Add them from
  the computer (also by dropping them on the page) or from the files that
  are in Tidebox already, see what they hold, what is there already, what
  seems to be missing and whether it fits, choose what to bring (albums,
  favourites and descriptions, archived photos) and whether the archives are
  deleted afterwards. The server does the work and the page can be closed;
  an import can be stopped and continued, and the page says which files did
  not come in and why.
- Exports of iCloud Photos (`tidebox:import <folder> --from=icloud`, or
  Settings > Import) keep the date, the favourites and the albums, which
  Apple gives as lists of file names. Photos go to a folder for each year.
  Deleted photos are never imported, hidden ones only when asked for
  (`--with-hidden` of `tidebox:import-archives`, or the switch on the page),
  because here they would be seen among the others. Where several photos have
  the same name and it is not clear which one a list means, nothing is
  guessed: the list is kept as a file and the page says how many. Written
  from public descriptions of the format and not yet tried on a real export.
- `./tidebox import` takes ZIP archives, one or many
  (`./tidebox import ~/Downloads/takeout-*.zip --from=google`), next to a
  folder, and has a help of its own (`./tidebox import help`).
  `tidebox:import` and `tidebox:import-archives` take several archives,
  too. Archives whose names are
  those of a Google or iCloud export are not imported as ordinary ZIPs
  without asking, because their dates and albums would be lost. An empty
  path and Tidebox's own folders are refused. An installed Tidebox gets this
  helper from the installer, run again on the same folder.
- The description a photo had at another service is shown in its details, in
  Photos and in Files.

### Changed

- The Android app has a new id, `dev.tidebox.app`, from version 1.7.0: for
  Android it is another app than the one up to 1.6.0 (`app.cloudspace`), which
  will not update to it. To move over, once per phone: update the server
  first, let the uploads of the old app finish, install the new one from
  Settings > Connections, pair the phone again, turn the camera backup and the
  offline files on again, then uninstall the old one. Nothing changes on the
  server, and photos already there are not uploaded twice.
- The server takes and publishes releases of the new app only
  (`TIDEBOX_ANDROID_PACKAGE`, default `dev.tidebox.app`), keeps the releases of
  the old one it already has, and offers each app only its own. With Docker
  the new app arrives by itself during the night, or at once with
  `docker compose run --rm --no-deps app php artisan tidebox:app-fetch --strict`;
  until then Settings > Connections still shows the old one. Without Docker,
  publish it with `tidebox:app-release` after updating the server.
- `GET /api/v1/app/android/latest` takes `package`, the id of the app that
  asks. Without it the answer is the newest release of `app.cloudspace`, as
  the app up to 1.6.0 expects.
- New versions of the Android app come from a new address,
  `https://tidebox.dev/android/dev.tidebox.app/latest.json`, which the Docker
  image sets by itself. If your `.env` sets `TIDEBOX_APP_RELEASES_FEED` to the
  old one, remove the line or change it: that feed stays at 1.6.0.
- `TIDEBOX_PASSWORD_RESET=true` now also needs outgoing mail: without it
  "Forgot your password?" stays closed instead of accepting requests it cannot
  answer. Links sent by an older version stop working after the update; ask
  for a new one.
- With a backup destination set up, the nightly database dump is part of
  the backup and no longer runs on its own. The backup alert in the app
  also turns on when the last backup to a destination failed, or the last
  good one is older than `TIDEBOX_BACKUP_STALE_AFTER_HOURS`; a destination
  added less than that ago, with no backup yet, does not raise it.
- Password reset links not used yet stop working as soon as the password or
  the e-mail address of the account changes, on the page, with another link
  or with `tidebox:user --reset-password`.
- The nightly database dump now runs at its time in the server's time
  zone (the one chosen at the first run), not in UTC: on a server in
  Rome it moves from 02:30 to 01:30 local time. The Sunday check of the
  files moves the same way, to 05:00 local time.
- Installing a second Tidebox in another folder of the same computer gives
  it a Docker name of its own (`tidebox-2`), so it no longer takes over the
  containers of the first. `TIDEBOX_NAME` still wins.

### Fixed

- The arrow of drop-down menus in Settings pointed up while they were
  closed.
- The installer no longer stops with "port taken" on a host whose only
  port tool is the BusyBox `lsof` (Alpine without `ss`): it now falls back
  to `netstat` there.
- `./tidebox start` and the installer repair a Tidebox that runs but does not
  answer because its port was taken when it first started: Docker leaves such
  a container without its network, also once the port is free.

## [0.5.0] - 2026-12-22

### Added

- The installer asks how people reach the server, right after the port:
  from the home network (as before, the default), with your own domain,
  or with Tailscale. Unattended installs choose with `TIDEBOX_ACCESS`
  (`local`, `domain`, `tailscale`; default `local`), `TIDEBOX_DOMAIN`,
  `TIDEBOX_ACME_EMAIL` (optional) and `TIDEBOX_TAILSCALE_PORT` (optional).
- Automatic HTTPS with your own domain: the installer checks what the
  name resolves to and that ports 80 and 443 are free, reminds you to
  forward them on the router, and starts Caddy, which gets and renews the
  certificate (new optional `proxy` service, profile `https`, a `Caddyfile`
  next to `docker-compose.yml`, certificates in `<data>/caddy`). If the
  certificate does not come within 90 seconds it says why (DNS, ports not
  forwarded, rate limit) without failing the install: Caddy keeps trying.
- Private HTTPS through Tailscale, with no domain and no router changes:
  `tailscale serve` in background mode on port 443 of the machine's
  Tailscale name (or the first free of 8443-8449); when the tailnet has
  HTTPS certificates off, the link to enable them is shown.
- `./tidebox address` shows the mode, the address and the state of its
  HTTPS; `./tidebox address local | domain <name> [--email <address>] |
  tailscale [--port N]` switches mode with the same checks, keeps the old
  `.env` as `.env.bak`, and brings a `docker-compose.yml` written by an
  older installer up to date first (the old one as
  `docker-compose.yml.bak`). Run the installer again on the folder to get
  the new helper.
- New `.env` keys: `TIDEBOX_ACCESS` (`local`), `TIDEBOX_HTTP_BIND` (empty:
  every address, IPv4 and IPv6; `127.0.0.1` behind Caddy or Tailscale, so
  the app's port answers on the server only), `TIDEBOX_SUBNET` (the
  stack's own Docker network, the first free of `172.31.250.0/24` …
  `172.31.254.0/24`, `10.250.250.0/24`), `TIDEBOX_DOMAIN` (empty),
  `TIDEBOX_ACME_EMAIL` (empty), `TIDEBOX_TAILSCALE_HTTPS_PORT` (empty).
  With HTTPS the installer also sets `SESSION_SECURE_COOKIE=true` and
  trusts forwarded headers from loopback and that subnet only
  (`TRUSTED_PROXIES`); the home-network mode keeps loopback only. Moving an
  older install to HTTPS restarts it once on the new network (files and
  database stay).
- When the certificate is late, the installer says how to reach Tidebox
  meanwhile (an `ssh -L` tunnel to `http://localhost:8080`) and how to go
  back (`./tidebox address local`).
- Tidebox runs on 64-bit ARM: Raspberry Pi 4 and 5, other ARM boards and
  servers, and Macs with Apple chips. Both images, the app and the smart
  search service, are now published for `linux/arm64` as well as
  `linux/amd64` under the same tags, and Docker picks the right one. The
  installer accepts ARM, shows the board and core, and on ARM boards
  recommends smart search only with 8 GB of RAM and 4 threads (it is
  slower there). A Raspberry Pi needs the 64-bit Raspberry Pi OS (the
  32-bit one is refused with a clear message) and should keep the files
  and the database on an SSD over USB, not on the SD card.

### Changed

- `./tidebox ml on` / `off` add or remove `ml` in `COMPOSE_PROFILES`
  instead of overwriting it, so they keep the `https` profile of a domain.

## [0.4.1] - 2026-12-19

### Fixed

- WebDAV answered every request with an error after the 0.4.0 update:
  sabre/dav 4.7.1, taken in with the security update of the
  dependencies, added the `Depth` argument to folder copies. Copies of a
  whole folder work as before; a copy with a finite `Depth` (such as `0`,
  the folder alone) now honours it.

## [0.4.0] - 2026-12-18

### Added

- Admin role, the first step towards more than one account per server
  (families, small teams). New column `users.is_admin` (default false); the
  migration makes the oldest existing account an admin, so a one-person
  install keeps working exactly as before. The first account made by
  `/setup` or by `php artisan tidebox:user` is an admin;
  `tidebox:user <email> --admin` / `--no-admin` changes the role and
  refuses to leave the installation without an admin.
- Personal storage quota per account: new column `users.storage_quota`
  (bytes, null = none), set with `tidebox:user <email> --quota=<GB>`
  (`0` or `none` removes it). A write is refused when it would exceed the
  account's quota or the server allocation, counted across all accounts.
  Set it on the Users page (below) or from the shell.
- Settings > Users, for admins only (403 for members, hidden from their
  settings): every account with its role, state (active, disabled, being
  deleted) and space used against its personal quota, the invites nobody
  used yet, and the space every account uses against the server
  allocation. From there an admin changes a role (the installation always
  keeps an active admin, the same rule as `tidebox:user --no-admin`),
  sets or clears a personal quota, disables or enables an account, makes
  a password reset link and deletes an account. Every action that
  changes an account or makes a link asks for a recent password
  confirmation, like the page itself.
- Invites: "Invite someone" makes a one-time link `/invite/{token}`
  (valid 7 days) with an optional e-mail and name, the role and the
  personal quota. The admin copies it and sends it themselves: the server
  sends no mail. The link is shown once (only its SHA-256 is stored); a
  lost link is replaced with "Make a new link", which voids the old one;
  invites can be revoked. The invite page is for guests only, rate
  limited, and creates the account, signs the person in and opens the
  welcome wizard (numbered "Step 1 of 3": the two `/setup` steps do not
  apply). An admin invite stops working once the admin who made it is
  demoted or disabled (their open invites are revoked then). Open
  registration stays closed.
- Password reset links: an admin makes a one-time link `/reset/{token}`
  (valid 24 hours, stored hashed) for an account whose owner forgot the
  password. Setting the new password signs the account out of every
  browser; paired phones and WebDAV app passwords keep working unless the
  admin ticks "Also sign out phones and apps" when making the link (for a
  lost or stolen device), which removes them at once. Disabling an
  account revokes its open reset links. Reset by e-mail stays closed.
- Disabled accounts: new column `users.disabled_at`. A disabled account
  cannot sign in (password, passkey, quick sign-in), its browser sessions
  are signed out (the sign-in page says why, as a warning), its device
  tokens get `403 account_disabled` on the mobile API (new capability
  flag `features.account_disabled_error`; temporary, the app keeps its
  token), its WebDAV app passwords and the app's signed download links
  are refused, and its public links answer 404, until an admin enables
  it again. Nothing is deleted.
  Admins cannot disable themselves or the last active admin.
- Deleting an account: only a disabled one, after typing its e-mail
  address. A queued job (new column `users.deleting_at`, shown as
  "Deletion in progress") deletes its files, versions, trash, shares,
  albums, devices, app passwords and upload sessions the way the trash
  purge does, then removes what is left in the account's own folders of
  the blob store (`cloudspace/{uid}/`, `previews/{uid}/`) only when no
  other row points into them. Runs on the `default` queue, once per
  account (asking again while it runs queues nothing). Needs a queue
  worker. Admins cannot delete themselves.
- New table `account_links` (invite and password reset links) and the
  daily `tidebox:prune-account-links` (04:45, `routes/schedule/users.php`),
  which deletes links that expired or were used more than 30 days ago.
- Sharing with people of the same server: Share now has a "People" tab
  next to "Link". The owner searches the active accounts by name or
  e-mail and gives each one "Can view" (browse, preview, download, ZIP,
  copy into their own files) or "Can edit" (also upload, create folders,
  rename, move inside the shared folder, save in the editor, restore
  versions, delete into the owner's trash), changes it or removes it.
  Everything inside stays the owner's and counts against the owner's
  storage. Sharing, public links, moving or deleting the shared item
  itself, stars and deleting versions stay with the owner; there is no
  resharing. Items shared with people show a people badge in the
  listings, their people in the details panel, and a "Shared with
  people" list on the Sharing page.
- "Shared with me" in the sidebar: what other accounts shared with you,
  with the owner and your access. Shared folders open in the normal file
  listing (the path starts at the shared folder, actions follow your
  access) and "Remove from my list" gives an item back. Search finds
  items inside shared folders and says whose they are; photos, the
  duplicate finder, recent, starred and storage figures stay your own.
  A disabled or deleted account neither reaches nor shares anything, and
  deleting an account removes the shares it gave and received. WebDAV
  still shows each account only its own files; the mobile API reaches
  shared items too (below). Migration: new table `file_grants` and a
  nullable column `upload_sessions.uploaded_by` (additive).
- How people sharing behaves at the edges: when a folder and a folder
  inside it are both shared with the same person, the higher access
  wins; moving a shared item to the trash hides it from its people, and
  restoring it restores its shares. Earlier versions of a shared file are
  listed and downloaded only with "Can edit". Saves, replacing uploads
  and copies by someone a file is shared with always coalesce (at most one
  new version per `TIDEBOX_VERSIONS_MIN_INTERVAL`), so they cannot push
  the owner's older versions out faster than normal editing. Uploads
  someone has open into your folders count against your storage; together
  they may reserve at most half of the room you have left, and they are
  cancelled as soon as their share is removed, narrowed to "Can view" or
  left. An item you cannot reach answers 404, as if it did not exist.
  Known limitation: the server does not yet record which person changed
  a shared file.
- Mobile API: people sharing for the apps (capability `people_sharing`).
  `GET /api/v1/shared` lists what other accounts shared with the device's
  account, with `owner`, `permission` and `shared_at`. Folder listings,
  file details, downloads (ranges too), thumbnails and previews accept
  shared items; with "Can edit" also uploads, new folders, rename, move
  inside the shared tree, delete into the owner's trash and versions, with
  the same rules and limits as the web app (the owner's quota, the
  uploader recorded). Copying a shared item into your own files works
  with "Can view". Shared items carry `owner`, `can` and `permission`
  (and `parent_id` null on the shared item itself); your own items are
  unchanged. A reachable item the share does not allow
  this for answers `403 permission_denied` (new code); anything else
  stays `404`. Stars, public and signed links, photos, the trash list and
  the changes feed stay the owner's own; search finds shared items by
  name only with `shared=1`. WebDAV stays owner-only.
- `docs/users.md`, a guide for whoever runs a server with several
  accounts: roles and the last-admin rule, invite and reset links, the
  two-level storage quota with examples, disabling versus deleting,
  sharing between accounts, recovery with `tidebox:user` and what stays
  admin-only. The install, operations and restore guides no longer
  describe Tidebox as single-user.

### Changed

- `TIDEBOX_STORAGE_QUOTA` (and Settings > Storage > Space for Tidebox) is
  now the server allocation: what Tidebox may use on the disk for every
  account together, no longer a limit per account. With one account
  nothing changes. The allocation can no longer be set below what all
  accounts store together.
- Server-wide settings are for admins only: Settings > Storage shows the
  server disk and Space for Tidebox to admins only, and only they can
  change the allocation. Members are not told the server's free disk
  space anywhere: without a limit the sidebar and Settings > Storage show
  no free figure, WebDAV reports the "unknown" available size, and
  `GET /api/v1/storage` answers `disk_free` and `disk_reserve` as `null`; Settings > Backups is hidden and answers 403 to
  members; Settings > Intelligence no longer shows members the address of
  the ML service or the setup commands (with the server's paths and
  shell), but they keep their own switches, pause and progress. The
  welcome wizard of a member skips trash retention and versions kept,
  which apply to the whole server.
- The storage figures (sidebar, Settings > Storage, WebDAV quota) and the
  mobile API's `quota` of `GET /api/v1/storage` and
  `limits.storage_quota` of `GET /api/v1/capabilities` now mean the
  account's effective limit: its personal quota or what the server
  allocation leaves it (its own usage plus the space still free in the
  shared allocation), whichever is smaller. With one account this is the
  allocation, as before; a member's figure moves as the other accounts
  fill the shared space. `limits.storage_quota` is `0` when the request
  has no valid device token.
- A write refused because the shared allocation is full says that
  Tidebox's space on this server is full instead of blaming the account's
  quota (the API code stays `quota_exceeded`).
- E-mail addresses are unique whatever their case and are stored
  lowercase (setup, invites, Settings > Profile, `tidebox:user`). The
  migration lowercases existing addresses and adds a unique index on
  `lower(email)`; it stops, changing nothing, if two accounts have
  addresses that differ only in case, and lists their ids to fix first.
- Upload sessions that are open but not finished count against the
  shared allocation for every account, so two accounts can no longer
  start uploads that together do not fit and lose the second one at the
  end.
- Smart search analysis (`tidebox:ml-scan`) takes the accounts in turns
  of up to 10 photos each instead of one account after the other, so one
  large library no longer uses every run while the other accounts wait.
  Each run starts with the account after the one served last, so even a
  very small budget (`--limit`, `--seconds`) reaches every account.
  `--chunk` is now the size of a turn (default 10, was 100 rows per
  query).

### Security

- Quick sign-in: on a server with more than one account, a request opened
  without an e-mail (bound to nobody) is no longer listed to every
  account's phones and can no longer be approved or denied by id; only its
  secret (scanning the QR code or the `/q/` link) reaches it. With one
  account nothing changes.
- Backups are managed by admins (the `is_admin` role) instead of whichever
  account has the lowest id.
- Dependency updates for published security advisories, all within the
  current major versions (no configuration change):
  - Server: Laravel 13.48 (request validation and JSON body denial of
    service, open redirect, URL injection through forwarded headers),
    Symfony 7.4.27 (crafted multipart uploads, Cache-Control header ReDoS),
    the passkey stack (WebAuthn, CBOR and X.509 parsing that a crafted
    passkey could make hang or mis-validate), Guzzle 7.19 and PSR-7 2.13
    (proxy and host handling on outgoing requests, such as to the ML
    service), CommonMark 2.10 (Markdown denial of service).
  - Web app: DOMPurify 3.5.1 (sanitiser bypasses; it cleans the Markdown
    and Word previews), the XML parser behind Word previews (a crafted
    `.docx` could freeze the viewer's tab), axios 1.22, vue-i18n 11.5 and
    Vue 3.5.48.
  - Build tools: Vite 8.4 fixes development-server flaws (files outside
    the project readable, remote code execution when the dev server is
    exposed on the network). They never affected the built app that
    Tidebox serves, only a machine running `npm run dev`.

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

[Unreleased]: https://github.com/tidebox/tidebox/compare/v0.6.0...main
[0.6.0]: https://github.com/tidebox/tidebox/releases/tag/v0.6.0
[0.5.0]: https://github.com/tidebox/tidebox/releases/tag/v0.5.0
[0.4.1]: https://github.com/tidebox/tidebox/releases/tag/v0.4.1
[0.4.0]: https://github.com/tidebox/tidebox/releases/tag/v0.4.0
[0.3.0]: https://github.com/tidebox/tidebox/releases/tag/v0.3.0
[0.2.0]: https://github.com/tidebox/tidebox/releases/tag/v0.2.0
