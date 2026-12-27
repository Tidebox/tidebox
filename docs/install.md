# Installing Tidebox

One command, on a Linux server (or a Mac) with Docker:

```sh
curl -fsSL https://tidebox.dev/install.sh | sh
```

To bring back a whole server from its backups on a new computer, the same
installer with `restore` ([Restoring a whole server](#restoring-a-whole-server)):

```sh
curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore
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
2. checks the machine: system, a 64-bit platform (x86-64 or ARM; a 32-bit
   system, such as the 32-bit Raspberry Pi OS, is refused with a pointer to
   the 64-bit one; when Docker's own architecture differs from `uname -m`,
   Docker's wins), Docker (on Linux it offers Docker's official script when
   Docker is missing), Docker Compose v2, the processor (model, threads,
   AVX2 on x86; on ARM the board and core, e.g. Cortex-A76 on a Raspberry
   Pi 5) and the memory Docker has; uses `sudo` for Docker when the user is
   not in the `docker` group;
3. asks where to keep the files (lists big disks under `/mnt`, `/media`,
   `/srv`, `/data` with their free space), which port to answer on (the
   first free one from 8080) and how people reach it (see
   [How you reach it](#how-you-reach-it): the home network, your own
   domain with automatic HTTPS, or Tailscale);
4. offers smart photo search (the optional ML service, `docs/ml.md`) with
   a recommendation from the hardware: recommended with AVX2 (or an Apple
   M chip), 6 GB of RAM and 4 threads or more (default yes); possible below
   that (default no); not recommended on x86 without AVX2, under ~3.5 GB of
   RAM or 3 GB of free disk. On ARM boards (Raspberry Pi and the like) it
   is recommended only with 8 GB of RAM and 4 threads, possible below that.
   It also estimates the first analysis (10,000 photos; on ARM boards an
   estimate, not a measurement);
5. writes `~/tidebox` (`/opt/tidebox` as root): `docker-compose.yml`, a
   private `.env` (mode 600, random `APP_KEY`, database password and setup
   code), the `tidebox` helper and the empty `backup-disk` folder (see
   [Backups](#backups));
6. with smart search, downloads the model (~630 MB, into
   `<data>/ml-models`, every file checked against the sha256 of its
   manifest; a second run resumes) and the ML image;
   starts PostgreSQL, migrates, takes a first backup, starts the ML
   service, the app, the worker, the scheduler and the backup service
   (and Caddy with a domain), waits until it answers and, with a domain,
   for the HTTPS certificate;
7. prints the link that creates the first account (an admin):
   `/setup?token=...`, on the HTTPS address when there is one.

Nothing is overwritten: run again on an installed folder (it has a
`.installed` marker), it only refreshes the `tidebox` helper (so an older
install gets the commands added since, such as `ml`) and says how to manage
it. A run that stopped
half way (no image, no network) resumes with the same choices and secrets
when the same command runs again, and brings what the first run wrote up
to date as `./tidebox update` does (the `backup` service, its folder and
setting, the helper). It never asks for a password except `sudo`'s.

## Supported platforms

- **x86-64** (`linux/amd64`): any 64-bit PC or server.
- **64-bit ARM** (`linux/arm64`): Raspberry Pi 4 and 5 with the **64-bit**
  Raspberry Pi OS (or another 64-bit system), other ARM boards and servers,
  and Macs with Apple chips through Docker Desktop.

Both images (`ghcr.io/<PUBLIC_REPO>` and `-ml`) are published for both
platforms under the same tags; Docker pulls the right one. 32-bit systems
are not supported.

On a Raspberry Pi, keep the files and the database on an SSD over USB, not
on the SD card: the card is slow and wears out under a database. Choose a
folder on the SSD when the installer asks where to keep the files (it
lists disks mounted under `/mnt`, `/media`, `/srv` and `/data`). Smart
photo search on a Pi wants 8 GB of RAM and is slow (`docs/ml.md`).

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
| `./tidebox status` | the containers and their health |
| `./tidebox logs [service]` | follow the logs (app, worker, scheduler, backup, postgres) |
| `./tidebox stop` / `start` | stop, start (also after editing `.env`) |
| `./tidebox update [X.Y.Z]` | move release-tagged images to the newest release (read from `https://tidebox.dev/install/latest`) or to the one given, add what newer installers write (the `backup` service), pull, back up the database, migrate, restart; images with another tag are only pulled again |
| `./tidebox backup [now \| disk \| list \| add \| remove \| test \| key \| check]` | backups of files and database, now or every night ([Backups](#backups)) |
| `./tidebox restore [disk [<folder>] \| sftp [user@host:/folder] [--port=22] \| s3 [<endpoint>/<bucket>]]` | bring back the files and the database of a backup, while this Tidebox has no accounts ([Restoring a whole server](#restoring-a-whole-server)) |
| `./tidebox import <folder or ZIPs> [options]` | bring a folder of this server, or the archives of another service, into an account's files (`docs/import.md`, `./tidebox import help`; with several accounts add `--user=<e-mail>`) |
| `./tidebox ml on` / `off` | smart search: download the model, switch the ML service on and start it; or switch it off (the model stays) |
| `./tidebox address [local \| domain <name> \| tailscale]` | how people reach it: alone, the mode, the address and the state of its HTTPS; with a mode, switch to it ([How you reach it](#how-you-reach-it)) |
| `./tidebox link` | the setup link (or the address once set up) |

Data: `<data>/storage` (files, thumbnails, database dumps in
`storage/backups`), `<data>/postgres` and, with a domain, `<data>/caddy`
(certificates); backups made by Tidebox go to the destinations of
[Backups](#backups). Other
names for the server go in `TIDEBOX_TRUSTED_HOSTS` in `.env`;
`./tidebox address` adds the domain or the Tailscale name by itself.

## How you reach it

The installer asks it after the port; `./tidebox address` shows it and
changes it later. Three ways (`TIDEBOX_ACCESS` in `.env`):

| Mode | Address | What it needs |
| --- | --- | --- |
| `local` (default) | `http://<LAN address>:<port>` | nothing: the home network only, no HTTPS |
| `domain` | `https://cloud.example.org` | a name of yours whose DNS record (A, and AAAA if you have IPv6) points to your home's public address, TCP ports 80 and 443 forwarded on the router to this server, and both ports free on it |
| `tailscale` | `https://<machine>.<tailnet>.ts.net` | Tailscale installed and logged in on the server (`tailscale up`), MagicDNS and HTTPS certificates enabled for the tailnet; only your devices on Tailscale reach it |

**Domain.** The name must be public: no IP address, no `localhost`, no
`.local`, `.lan`, `.internal`, `.home.arpa`. Before starting, the installer
checks that ports 80 and 443 are free on this server (if not, it says
which and that mode stops there), shows what the name resolves to here (no
outside service is asked; a name that does not resolve yet is only a
warning, DNS can take a while), and reminds you to forward both ports on
the router (it never opens router ports itself). Caddy (image
`caddy:2`, service `proxy` of `docker-compose.yml`, profile `https`) gets
and renews the certificate; its settings are in `Caddyfile` next to
`docker-compose.yml`, the certificates in `<data>/caddy`. An e-mail for the
certificate authority is optional. After the start it waits up to 90
seconds for the certificate; when it does not come, it says why from
Caddy's log (the name points elsewhere or nowhere, port 80 or 443 not
reachable from outside, too many requests) and carries on: Caddy keeps
trying by itself, and the https link works as soon as the certificate
exists. Meanwhile the app's port answers on the server only; from your
computer, `ssh -L 8080:127.0.0.1:<port> <user>@<server>` and then
`http://localhost:8080` reach it (the setup link too, with
`http://localhost:8080` in place of `https://<domain>`: browsers accept the
HTTPS-only cookie on `localhost`). `./tidebox address local` goes back to
the home network. Large uploads and downloads stream through Caddy with no
size limit; a transfer may pause for up to an hour.

**Tailscale.** Offered only when the `tailscale` command is there and
logged in. It runs `tailscale serve --bg --https=443
http://127.0.0.1:<port>` (with `sudo` unless you are root or the Tailscale
operator), which stays across reboots. When port 443 of the machine's
Tailscale name already serves something else, it proposes the first free
one of 8443-8449 and the address carries it (`https://<name>:8443`). When
HTTPS certificates are not enabled for the tailnet, Tailscale gives a link
to enable them: open it, then run `./tidebox address tailscale`. The entry
is made once `.env` exists; a run that stops right there makes it again
when resumed.

The stack runs on its own Docker network with a fixed subnet,
`TIDEBOX_SUBNET` (the installer takes the first of `172.31.250.0/24` …
`172.31.254.0/24`, `10.250.250.0/24` that overlaps no Docker network and no
route of the server). In both HTTPS modes the app's port is published on
`127.0.0.1` only (`TIDEBOX_HTTP_BIND=127.0.0.1`), so nothing on the network
reaches it except through Caddy (on that network) or `tailscale serve`
(through Docker's port forward, from that network's gateway); the
forwarded headers (client address, https) are trusted from loopback and
that subnet only (`TRUSTED_PROXIES=127.0.0.1,::1,<subnet>`), and the
sign-in cookie is HTTPS only (`SESSION_SECURE_COOKIE=true`). In the
home-network mode `TIDEBOX_HTTP_BIND` is empty (every address, IPv4 and
IPv6) and `TRUSTED_PROXIES` stays `127.0.0.1,::1`.

Switching later, in the install folder:

```sh
./tidebox address                                   # mode, address, certificate or serve entry
./tidebox address domain cloud.example.org [--email you@example.org]
./tidebox address tailscale [--port 8443]
./tidebox address local
```

It runs the same checks, copies `.env` to `.env.bak` and rewrites only
`APP_URL`, `TIDEBOX_ACCESS`, `TIDEBOX_DOMAIN`, `TIDEBOX_ACME_EMAIL`,
`TIDEBOX_TRUSTED_HOSTS` (names you added stay), `TRUSTED_PROXIES`,
`SESSION_SECURE_COOKIE`, `TIDEBOX_HTTP_BIND`, `TIDEBOX_SUBNET`,
`COMPOSE_PROFILES` (keeping `ml`) and `TIDEBOX_TAILSCALE_HTTPS_PORT`;
writes or removes the `Caddyfile`; leaving the domain, stops and removes
the Caddy container; leaving Tailscale, removes the `tailscale serve` entry
this install made, and only that one (the whole port when our `/` is the
only path on it, otherwise just our path); starts the stack and checks the
new address. `address tailscale` keeps the current Tailscale port unless
`--port` asks for another.

A `docker-compose.yml` written by an older installer is brought up to date
first, the old file kept as `docker-compose.yml.bak`: the app's port line
becomes `"${TIDEBOX_HTTP_BIND:+${TIDEBOX_HTTP_BIND}:}${TIDEBOX_HTTP_PORT:-8080}:8080"`;
for `domain` and `tailscale` the `proxy` service is added at the end of
`services:` and a `networks:` section with the fixed subnet at the end of
the file. Adding the network means `docker compose down` (never `-v`) and
up again, so Tidebox restarts once; it is done only when the file has no
named volumes (every volume the installer writes is a folder of the
server). In every mode, and on `./tidebox update`, the `backup` service
([Backups](#backups)) is added too when it is missing: at the end of
`services:`, or before the `networks:` section when that is the only one
after it. The new file must pass `docker compose config` before it
replaces the old one. `address domain|tailscale` changes nothing at all
(no `.bak`, no `.env` change) and says why when the file was edited by
hand: the port line is neither the old one nor the current one; or there
is no `proxy` service (directly under `services:`) and `services:` is not
the last section; or the file already has its own `networks:` section; or
it has named volumes. Without a `backup` service, every mode and
`./tidebox update` also stop at a file with no `x-app: &app`, or with
sections other than `networks:` after `services:` (`update` then goes on
with the rest). Then bring it in line with a file written by the current
installer by hand.
A helper written by an older installer does not know `address`: run the
installer again on the same folder.

## More people

The first account is an admin. Under Settings > Users it invites other
people with a one-time link, sets their storage quota, and makes password
reset links. With a mailbox connected under Settings > E-mail and alerts
Tidebox can send those links, offer "Forgot your password?", and write to you
when a backup fails or space runs out: [email.md](email.md). Accounts, roles, quotas,
disabling, deleting, sharing between accounts and recovery from the shell:
[users.md](users.md).

## Backups

Tidebox backs up the files and the database by itself, every night, with
restic: encrypted, to a second disk of this computer, another server over
SFTP, or S3-compatible storage. What a backup holds, the destinations,
errors and restoring by hand: [backups.md](backups.md).

Until a destination is set up, the scheduler only dumps the database every
night at 01:30 (server time zone) into `<data>/storage/backups/db` and keeps the last 7
(`TIDEBOX_BACKUP_KEEP`); `./tidebox update` takes one before it migrates.
Those dumps sit on the same disk as your files. Never copy
`<data>/postgres` while it runs: the dumps are what restores the database.
How to restore: [Restoring a whole server](#restoring-a-whole-server) for the
backups Tidebox makes; the dumps alone: `docs/RESTORE.md`, section *Docker install*.

The backups run in the `backup` service of `docker-compose.yml`: the same
image working only the backup jobs, with 1 GB of memory, and the only
service that sees the backup disk. `./tidebox update` adds it to an
install made before it, with the `backup-disk` folder and
`TIDEBOX_BACKUP_DISK=` in `.env`. The commands, in the install folder:

| Command | What |
| --- | --- |
| `./tidebox backup` or `backup now [--destination=ID]` | back up now to every enabled destination (with none yet, only the database dump) |
| `./tidebox backup disk` | the backup disk in use, and the disks mounted at `/mnt`, `/media`, `/media/<user>/<label>`, `/run/media/<user>/<label>` (on a Mac `/Volumes`), with file system, size and free space; the disk of Tidebox's files is marked |
| `./tidebox backup disk <folder>` | use the disk mounted there ([The backup disk](#the-backup-disk)) |
| `./tidebox backup disk --off` | stop using it; its destination then reports the disk as missing until `./tidebox backup remove <id>` |
| `./tidebox backup list` | the destinations and their last backup |
| `./tidebox backup add sftp user@host:/folder [--port=22]` | another server over SFTP (it shows the line for that server's `authorized_keys`) |
| `./tidebox backup add s3 <endpoint>/<bucket>[/prefix] --access-key=<key> [--region=<region>]` | S3-compatible storage (it asks the secret key) |
| `./tidebox backup test <id>` / `remove <id>` | try a destination, or forget it (its backups stay there) |
| `./tidebox backup key` | show the recovery key |
| `./tidebox backup check` | read part of each backup back |

They run `tidebox:backup-run`, `tidebox:backup-destination` and
`tidebox:backup-check` in a one-off container of the `backup` service.
With the first destination Tidebox shows the **recovery key**: keep it
away from the server (a password manager, on paper). Without it no backup
can be opened, by you or by anyone.

### Restoring a whole server

On a new computer with Docker (the old one broke, or its disk did):

```sh
curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore
```

The installer asks the same as a new install (language, folder, port, how
people reach it, smart search), sets everything up without making an
account, and runs `./tidebox restore`, which asks:

1. where the backups are: a disk plugged into this computer (the folder
   where it is mounted, the one holding `tidebox-backup/`; the disk then
   stays the backup disk), another server over SFTP (`user@host:/folder`
   and its SSH port: this computer makes a new SSH key, and shows the line to add to that
   server's `authorized_keys` after you confirm its host key), or S3
   storage (endpoint, bucket, keys);
2. the recovery key;
3. which backup (the newest is proposed).

It then brings the files back into `<data>/storage/blobs` (a restore cut
short starts again where it stopped), loads the database of the backup,
puts the old server's `APP_KEY` into `.env`, brings the schema up to
date, voids the phone apps' sync cursors (`tidebox:file-changes --reset`),
checks every file (`tidebox:fsck`) and starts Tidebox. You sign in with
your old account. Thumbnails are not in a backup: they are made again in
the background. When the address changed, phones and programs connected
to the old one must connect again. Backups go on into the same
destinations; other servers over SFTP need the line of this computer's
new key, shown at the end, in their `authorized_keys`, and after a
restore from another server the backup disk is chosen again with
`./tidebox backup disk <folder>`.

`./tidebox restore` alone does the same in an installed Tidebox, only
while it has **no accounts** (a fresh install, or one whose data folder
was lost): it never replaces a server in use, and leaves it running. To
restore next to one, install a second Tidebox in another folder:
`curl -fsSL https://tidebox.dev/install.sh | TIDEBOX_DIR=~/tidebox-2 sh -s -- restore`.
If the other one runs, the new one starts with its backups off, because two servers must not write into
the same ones. For the same reason keep the old server off after a restore on
another computer. A backup made by a newer
Tidebox needs `./tidebox update X.Y.Z` first. The questions need a
terminal, so `TIDEBOX_YES=1` does not apply.

### The backup disk

Docker cannot see the computer's disks, so the disk is chosen here.
`./tidebox backup disk /mnt/backup`:

1. refuses a folder on the same file system as `TIDEBOX_DATA_DIR` or as
   `/`: a backup on the disk it protects is lost with it, and a mount
   point with no disk mounted is a folder of the system disk. It also
   refuses FAT32 disks (no files over 4 GB, no permissions);
2. makes `tidebox-backup/` there, owned by the containers' user (uid 1000;
   with `sudo` when your user may not, and it says why; not on a Mac,
   where Docker Desktop maps owners), with the marker file
   `tidebox-backup/.tidebox-backup-disk` in it;
3. checks from a container that uid 1000 can write there. exFAT and NTFS
   disks have no owners of their own: mount them with `uid=1000,gid=1000`;
4. sets `TIDEBOX_BACKUP_DISK` in `.env` to that folder and recreates the
   `backup` service, which mounts it at `/backup-disk` (when the service
   does not start, the old value comes back);
5. adds the disk as a destination (`tidebox:backup-destination add disk`;
   with the first destination, the recovery key appears).

While no disk is chosen, the service mounts the empty `backup-disk` folder
of the install folder. A backup writes nothing where the marker is
missing, so a disk that is not plugged in never fills the system disk.

Mount the disk always at the same place: a disk that shows up at another
folder after a restart is not seen until `./tidebox backup disk` runs
again. For example, in `/etc/fstab` (the UUID from `blkid`):

```
UUID=<uuid>  /mnt/backup  ext4  defaults,nofail  0  2
```

`nofail` lets the server start without the disk. Give the mount point
itself, not a folder inside the disk, and prefer a fixed one to the
desktop's `/media/<user>/<label>`: Docker does not start the `backup`
service while its folder does not exist (`./tidebox start` and `update`
warn about it). On Linux the disk is mounted with `bind.propagation:
rslave`, so a disk mounted at that folder after the service started is
seen; it is left out with Docker Desktop, and where the folder's mount is
private, as Docker would refuse it. A disk that is unplugged while the
service runs stays held by it: stop the service first
(`docker compose stop backup`), and run `./tidebox start` once the disk is
back.

## Android app updates

The scheduler checks the public release feed
(`https://tidebox.dev/android/dev.tidebox.app/latest.json`) once a day and
keeps new versions of the Android app on this server, so a paired phone
updates itself from here. Only releases signed with the
official certificate are taken (`docs/mobile-api.md`, *Release feed*). To
turn it off, set `TIDEBOX_APP_RELEASES_FEED=` (empty) in `.env` and
`./tidebox start`; check by hand with
`docker compose run --rm --no-deps app php artisan tidebox:app-fetch --strict`.

## Smart search later

The `ml` service is always in `docker-compose.yml`, started only when
`COMPOSE_PROFILES` in `.env` lists `ml` (comma separated, e.g. `ml,https`
with a domain). To turn it on after installing:

```sh
./tidebox ml on
```

It downloads the model files of `clip-xlmr-b32` into
`<data>/ml-models/clip-xlmr-b32` (~630 MB, each file checked against the
sha256 of the manifest; files already there are kept), adds `ml` to
`COMPOSE_PROFILES` and sets `TIDEBOX_ML_URL=http://ml:8091` in `.env` (and a
token if there is none), pulls the ML image and starts the service. Then
Settings > Intelligence shows it active. `./tidebox ml off` takes `ml` out
of `COMPOSE_PROFILES`, empties `TIDEBOX_ML_URL` and stops the service; the
model stays on disk.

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
| `TIDEBOX_ACCESS` | `local`, `domain` or `tailscale`; `local` |
| `TIDEBOX_DOMAIN` | the name for `domain`, e.g. `cloud.example.org` (required with it) |
| `TIDEBOX_ACME_EMAIL` | e-mail for the certificate authority, none |
| `TIDEBOX_TAILSCALE_PORT` | HTTPS port on Tailscale: 443, else the first free of 8443-8449 |
| `TIDEBOX_SUBNET` | the stack's network: first free of `172.31.250.0/24` … `172.31.254.0/24`, `10.250.250.0/24` |
| `TIDEBOX_ML` | `1` or `0`: smart search (the recommendation) |
| `TIDEBOX_ML_IMAGE` | the published ML image |
| `TIDEBOX_MODELS_URL` | where the model files are downloaded from |
| `TIDEBOX_IMAGE` | the published image |
| `TIDEBOX_NAME` | Docker Compose project name: `tidebox`, or `tidebox-2`… when another folder of this computer already uses it |
| `TIDEBOX_LANG` | `it` or `en`, from `LANG` |
| `TIDEBOX_YES=1` | accept every proposal, ask nothing |
| `TIDEBOX_RESTORE=1` | the same as `restore`: bring back a server from its backups (asks in the terminal) |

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
- HTTPS certificates for names used only inside the home network (no
  ports open to the outside): they need a DNS challenge with your DNS
  provider's API keys. Use Tailscale, or your own reverse proxy in front of
  the port.
