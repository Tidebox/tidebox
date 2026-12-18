# Installing Tidebox

One command, on a Linux server (or a Mac) with Docker:

```sh
curl -fsSL https://tidebox.dev/install.sh | sh
```

Each release publishes its own installer: `RELEASE` and `PUBLIC_REPO` at
the top of the script are stamped by `scripts/release/export.sh`, so the
copy at `https://tidebox.dev/install.sh` (the newest release) and at
`https://tidebox.dev/install/X.Y.Z.sh` (every release, kept) install the
images of that same version, `ghcr.io/<PUBLIC_REPO>:X.Y.Z` and
`ghcr.io/<PUBLIC_REPO>-ml:X.Y.Z`. The model files are assets of the GitHub
release tagged with the model's name (`clip-xlmr-b32`). To check the script
first:

```sh
curl -fsSL -o install.sh https://tidebox.dev/install/X.Y.Z.sh
curl -fsSL https://github.com/<PUBLIC_REPO>/releases/download/vX.Y.Z/SHA256SUMS | sha256sum -c --ignore-missing
sh install.sh
```

Releases are published from the maintainers' repository: its
`scripts/release/` writes the public copy, the files of the GitHub release
and the website's copy of the installer.

The script is `install/install.sh`. It:

1. asks the language (Italian or English, the system one proposed);
2. checks the machine: system, x86-64, Docker (on Linux it offers Docker's
   official script when Docker is missing), Docker Compose v2, the
   processor (threads, AVX2) and the memory Docker has; uses `sudo` for
   Docker when the user is not in the `docker` group;
3. asks where to keep the files (lists big disks under `/mnt`, `/media`,
   `/srv`, `/data` with their free space) and which port to answer on (the
   first free one from 8080);
4. offers smart photo search (the optional ML service, `docs/ml.md`) with
   a recommendation from the hardware: recommended with AVX2, 6 GB of RAM
   and 4 threads or more (default yes); possible below that (default no);
   not recommended without AVX2, under ~3.5 GB of RAM or 3 GB of free disk.
   It also estimates the first analysis (10,000 photos);
5. writes `~/tidebox` (`/opt/tidebox` as root): `docker-compose.yml`, a
   private `.env` (mode 600, random `APP_KEY`, database password and setup
   code) and the `tidebox` helper;
6. with smart search, downloads the model (~630 MB, into
   `<data>/ml-models`, every file checked against the sha256 of its
   manifest; a second run resumes) and the ML image;
   starts PostgreSQL, migrates, takes a first backup, starts the ML
   service, the app, the worker and the scheduler, waits until it answers;
7. prints the link that creates the first account (an admin):
   `/setup?token=...`.

Nothing is overwritten: run again on an installed folder (it has a
`.installed` marker), it only refreshes the `tidebox` helper (so an older
install gets the commands added since, such as `ml`) and says how to manage
it. A run that stopped
half way (no image, no network) resumes with the same choices and secrets
when the same command runs again. It never asks for a password except `sudo`'s.

## First run

While no account exists, the sign-in page leads to `/setup`. Only the
link with the setup code (`TIDEBOX_SETUP_TOKEN` in `.env`) shows the form:
the code is checked once, kept in the session and dropped from the
address. Once the first account exists, `/setup` is gone. Lost the link?
`./tidebox link` in the install folder prints it again.

The first run is a wizard of five steps:

1. **Welcome** (`/setup`): language and time zone (the browser's is
   proposed; it sets `tidebox.media_timezone`, photo dates and automatic
   albums);
2. **Account** (`/setup`): name, e-mail, password; then signed in;
3. **Security** (`/welcome`): a passkey, two-step verification;
4. **Features**: smart search on or paused (when the ML service is
   installed), how long the trash keeps items (7, 30, 90 days), how many
   versions per file (none, 10, 30);
5. **Devices**: pair the phone (QR), the WebDAV address for a computer.

Steps 3 to 5 can be skipped one by one or all at once. Afterwards the
files page shows a **First steps** notice (upload files, connect the phone,
connect a computer, protect the sign-in) that ticks each one when done and
goes away when all are done or it is closed.

Choices of the wizard that concern the whole server (an admin's wizard
only: members skip them) are stored in the database (`server_settings`)
and override the `.env` values (`TIDEBOX_MEDIA_TIMEZONE`,
`TIDEBOX_TRASH_RETENTION_DAYS`, `TIDEBOX_VERSIONS_KEEP`); a setting never
chosen keeps its `.env` value.

## Managing it

In the install folder:

| Command | What |
| --- | --- |
| `./tidebox status` | the four containers and their health |
| `./tidebox logs [service]` | follow the logs (app, worker, scheduler, postgres) |
| `./tidebox stop` / `start` | stop, start (also after editing `.env`) |
| `./tidebox update [X.Y.Z]` | move release-tagged images to the newest release (read from `https://tidebox.dev/install/latest`) or to the one given, pull, back up the database, migrate, restart; images with another tag are only pulled again |
| `./tidebox backup` | dump the database now |
| `./tidebox import <folder> [options]` | bring a folder of this server into an account's files (`docs/import.md`; with several accounts add `--user=<e-mail>`) |
| `./tidebox ml on` / `off` | smart search: download the model, switch the ML service on and start it; or switch it off (the model stays) |
| `./tidebox link` | the setup link (or the address once set up) |

Data: `<data>/storage` (files, thumbnails, backups in `storage/backups`) and
`<data>/postgres`. Other names for the server (a domain, a Tailscale name)
go in `TIDEBOX_TRUSTED_HOSTS` in `.env`.

## More people

The first account is an admin. Under Settings > Users it invites other
people with a one-time link (the server sends no e-mail), sets their
storage quota, and makes password reset links. Accounts, roles, quotas,
disabling, deleting, sharing between accounts and recovery from the shell:
[users.md](users.md).

## Backups

The scheduler dumps the database every night at 01:30 UTC into
`<data>/storage/backups/db` and keeps the last 7 (`TIDEBOX_BACKUP_KEEP`);
`./tidebox update` and `./tidebox backup` add one each. Those dumps sit on
the same disk as your files: copy the install folder (its `.env` holds the
key that encrypts two-step secrets) and `<data>/storage` to another disk or
machine regularly. Never copy `<data>/postgres` while it runs: the dumps are
what restores the database. How to restore: `docs/RESTORE.md`, section
*Docker install*.

## Android app updates

The scheduler checks the public release feed (`https://tidebox.dev/android/latest.json`)
once a day and keeps new versions of the Android app on this server, so a
paired phone updates itself from here. Only releases signed with the
official certificate are taken (`docs/mobile-api.md`, *Release feed*). To
turn it off, set `TIDEBOX_APP_RELEASES_FEED=` (empty) in `.env` and
`./tidebox start`; check by hand with
`docker compose run --rm --no-deps app php artisan tidebox:app-fetch --strict`.

## Smart search later

The `ml` service is always in `docker-compose.yml`, started only when
`COMPOSE_PROFILES=ml` in `.env`. To turn it on after installing:

```sh
./tidebox ml on
```

It downloads the model files of `clip-xlmr-b32` into
`<data>/ml-models/clip-xlmr-b32` (~630 MB, each file checked against the
sha256 of the manifest; files already there are kept), sets
`COMPOSE_PROFILES=ml` and `TIDEBOX_ML_URL=http://ml:8091` in `.env` (and a
token if there is none), pulls the ML image and starts the service. Then
Settings > Intelligence shows it active. `./tidebox ml off` empties those
two settings and stops the service; the model stays on disk.

A helper written by an older installer does not know `ml`: run the
installer again on the same folder, it refreshes the helper and changes
nothing else. Settings > Intelligence shows these steps on Docker installs
(the image sets `TIDEBOX_DOCKER=true`).

By hand: put the model files in `<data>/ml-models/clip-xlmr-b32`, set the
two settings, then `./tidebox start`. The service has no port on the host:
only the app reaches it, with `TIDEBOX_ML_TOKEN`; it gets that token and
nothing else from `.env`.

## Settings for automation

| Variable | Default |
| --- | --- |
| `TIDEBOX_DIR` | `~/tidebox`, `/opt/tidebox` as root |
| `TIDEBOX_DATA` | `<install folder>/data` |
| `TIDEBOX_PORT` | first free port from 8080 |
| `TIDEBOX_ML` | `1` or `0`: smart search (the recommendation) |
| `TIDEBOX_ML_IMAGE` | the published ML image |
| `TIDEBOX_MODELS_URL` | where the model files are downloaded from |
| `TIDEBOX_IMAGE` | the published image |
| `TIDEBOX_NAME` | Docker Compose project name, `tidebox` |
| `TIDEBOX_LANG` | `it` or `en`, from `LANG` |
| `TIDEBOX_YES=1` | accept every proposal, ask nothing |

## Syncing a computer

There is no desktop client of its own: a computer keeps a folder in sync
with rclone over WebDAV, started by the system scheduler. The tested
recipe (Windows, with notes for Linux and macOS) is in
[desktop-sync.md](desktop-sync.md). WebDAV uploads of large files need
the Docker image or another runtime that streams request bodies, not
`php artisan serve`.

## Not covered yet

- Installing without Docker (bare metal: `deploy/install.sh` is still the
  owner's production recipe, not a generic installer).
- ARM (Raspberry Pi): the image is x86-64 only.
- HTTPS: put a reverse proxy (Caddy, Traefik, nginx, Tailscale serve) in
  front of the port.
