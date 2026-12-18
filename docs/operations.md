# Tidebox operations

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names, the backup dump names
> (`cloudspace-db-*.dump`) and the Android package `app.cloudspace`. Settings are
> read from `TIDEBOX_*` first and from the old `CLOUDSPACE_*` names as a fallback;
> the old `cloudspace:*` artisan commands still work as hidden aliases.

How the production instance runs, how it is deployed and rolled back, where
the logs are and what to do when an alert arrives. Everything here is in the
repository under `deploy/`; nothing in this document changes the host by
itself.

## Topology

```
phone / laptop (tailnet)
   │  https://<host>.ts.net:8444
   ▼
tailscale serve  (TLS)  ──►  nginx 127.0.0.1:8000  ──►  php-fpm pool "cloudspace"
                              deploy/nginx/cloudspace.conf   /run/php/cloudspace.sock
                                                             deploy/php-fpm/cloudspace.conf
cloudspace-queue.service      php artisan queue:work database --queue=default,thumbs
cloudspace-scheduler.service  php artisan schedule:work
cloudspace-health.timer       /usr/local/sbin/cloudspace-health.sh every 5 minutes
```

| What | Where |
| --- | --- |
| Code (owned by `cloudspace`, 755/644) | `/opt/cloudspace` |
| Configuration (mode 600) | `/opt/cloudspace/.env` (template `deploy/env.production.example`) |
| Deploy source (bare mirror) | `/srv/git/cloudspace.git` |
| Home of the `cloudspace` user | `/var/lib/cloudspace` |
| Deploy and rollback log (root-owned) | `/var/log/cloudspace-deploys.log` |
| Root scripts (root-owned copies, see "Root scripts") | `/usr/local/sbin/cloudspace-*`, `/usr/local/sbin/backup-cloudspace.sh` |
| Blobs (with the `.cloudspace-store` sentinel) | `/mnt/hdd/cloudspace/blobs` |
| Upload scratch, PHP temp, nginx body temp | `/mnt/hdd/cloudspace/tmp`, `.../tmp/php`; nginx body temp `/mnt/hdd/cloudspace-nginx-tmp` (root-created, owned by www-data, outside the app-owned tree) |
| Import drop folder | `/mnt/hdd/cloudspace/import` |
| Database dumps | `/mnt/backup-usb/cloudspace` |

Everything large lives on `/mnt/hdd`. The queue, the scheduler and php-fpm are
bound to `mnt-hdd.mount`: when the volume disappears they stop instead of
writing into the empty mount point, and the store sentinel makes the
application refuse writes as well.

## Runtime limits

| Setting | Value | Why |
| --- | --- | --- |
| php-fpm workers | `pm = ondemand`, 12 children, idle 30 s | every download, video stream, thumbnail and WebDAV transfer holds a worker for its length |
| `request_terminate_timeout`, `max_execution_time` | 0 | long transfers are never cut by PHP |
| `max_input_time` | 3600 s | a slow upload chunk may take long to arrive |
| `memory_limit` | 256M (pool), queue worker restarts above 192 MB | |
| `post_max_size` | 64M | a resumable-upload chunk (at most `TIDEBOX_UPLOAD_MAX_CHUNK`, 32 MiB) is one request body |
| `upload_max_filesize` | 8M | only the small client thumbnail of an upload is a multipart file |
| `upload_tmp_dir`, `sys_temp_dir`, `TMPDIR` | `/mnt/hdd/cloudspace/tmp/php` | spooled bodies never land on the NVMe |
| `opcache.validate_timestamps` | 0 | code changes only through `deploy.sh`, which reloads php-fpm |
| nginx `client_max_body_size` | 64m, unlimited under `/dav` | |
| nginx buffering | `fastcgi_request_buffering off`, `fastcgi_buffering off` | bodies are streamed both ways; chunked request bodies are still buffered by nginx, in `/mnt/hdd/cloudspace-nginx-tmp` |
| nginx timeouts | 3600 s (read, send, body) | |
| gzip | only `/build/` assets | compression would break byte ranges of stored files |
| Queue worker | `--tries=1 --max-time=3600 --memory=192`, Nice 10, `MemoryMax=512M` | |
| Scheduler | `schedule:work`, Nice 10, `MemoryMax=1G` | its children (fsck, thumbnail backfill) run in the same cgroup |

`public/.user.ini` carries the same PHP values for any other FastCGI setup;
the pool's `php_admin_value` lines win in production.

`tidebox:doctor` reads the pool values from
`/etc/php/8.3/fpm/pool.d/cloudspace.conf`, so keep them as
`php_admin_value[...]` lines when editing the pool.

### Values that depend on measurements

`docs/runtime-findings.md` (package W2-P10, the staging measurements) did not
exist when these files were written, so the plan defaults are used:
`post_max_size` 64M, all temp directories on `/mnt/hdd`, timeouts 3600 s,
and `TIDEBOX_FORCE_ROOT_URL=true` in the production template (every
generated URL is pinned to `APP_URL`, which is right whatever headers
`tailscale serve` forwards). When the measurements exist, revisit these
four values.

## First installation

The owner runs these himself, one block at a time, outside the 01:00-02:30
backup window. Packages first: `php8.3-fpm`, `nginx`, `postgresql`,
`composer`, `nodejs`/`npm`, `ffmpeg`, `poppler-utils`.

```sh
# 1. user, mirror, checkout, data directories, pool, site, units, root
#    scripts. Run it from YOUR OWN checkout (the development checkout at the
#    release tag), never from /opt/cloudspace.
sudo deploy/install.sh

# 2. production database and role (example)
sudo -u postgres createuser --pwprompt cloudspace_prod
sudo -u postgres createdb --owner cloudspace_prod cloudspace_prod

# 3. configuration: fill in APP_URL and DB_PASSWORD, never print the file
sudoedit /opt/cloudspace/.env

# 4. publish a release to the mirror (from the development checkout)
git remote add production /srv/git/cloudspace.git   # once
git tag v1.0.0 && git push production v1.0.0

# 5. first deploy (generates APP_KEY when it is empty: store it in the
#    password manager immediately, see "APP_KEY escrow")
sudo cloudspace-deploy v1.0.0 --first-run

# 6. the first account (an admin; it invites the others from
#    Settings > Users, see docs/users.md)
sudo -u cloudspace php /opt/cloudspace/artisan tidebox:user <email>
```

`install.sh` is idempotent: run it again after changing a file under
`deploy/` (pool, site, units, root scripts); it never touches `.env`, the
blobs or the database.

## Root scripts

`/opt/cloudspace` belongs to the `cloudspace` user. A script that root runs
from that tree would let whoever can write the application (a bug in it, a
compromised dependency) run code as root. So every script that runs as root
is a root-owned copy in `/usr/local/sbin`, installed by `deploy/install.sh`
from the owner's own checkout:

| Copy | Source | Runs |
| --- | --- | --- |
| `/usr/local/sbin/cloudspace-deploy` | `deploy/deploy.sh` | by hand, `sudo cloudspace-deploy <tag>` |
| `/usr/local/sbin/cloudspace-rollback` | `deploy/rollback.sh` | by hand |
| `/usr/local/sbin/cloudspace-restore-drill` | `deploy/restore-drill.sh` | by hand, after a change to the backup chain |
| `/usr/local/sbin/backup-cloudspace.sh` | `deploy/backup-cloudspace.sh` | root crontab, 01:30 |
| `/usr/local/sbin/cloudspace-health.sh` | `deploy/health.sh` | `cloudspace-health.timer`, `cloudspace-alert@.service` |
| `/usr/local/sbin/cloudspace-manifest-fs` | `deploy/manifest-fs.sh` | by hand, Seafile migration (as root, on the root-owned export) |

Rules they follow, and that every new root script must follow:

- each refuses to start when its own file, or the directory it is in, can be
  written by `cloudspace` (and when it lives under `/opt/cloudspace`);
- everything that touches the application (git, composer, npm, artisan,
  `pg_restore`/`psql` with the application's role, the release's
  `deploy/smoke.sh`) runs as `cloudspace`; root only reads exit codes;
- root never creates, changes the owner or mode of, or appends to a path
  inside a directory `cloudspace` can write (a planted symbolic link would
  redirect it): such paths are handled as `cloudspace`, or with
  `mkdir`/`chown -h`, which never follow a link.

The copies change only when `install.sh` runs again. When a release ships
root scripts that differ from the installed copies, `cloudspace-deploy` says
so at the end; review the change (`git diff <old tag> <new tag> -- deploy/`)
and run `sudo deploy/install.sh` from your checkout at the new tag.

## Deploy

```sh
git tag v1.0.1 && git push production v1.0.1     # development checkout
sudo cloudspace-deploy v1.0.1
```

`deploy.sh` refuses to run during the 01:00-02:30 UTC backup window
(`--ignore-window` overrides) and while `tidebox:import` runs. Order:

1. fetch the tags from the mirror;
2. `php artisan down` (before the code changes, so no request runs mixed code);
3. checkout, `composer install --no-dev`, `npm ci`, `npm run build`;
4. `tidebox:backup --label=predeploy`: the deploy stops when the dump fails;
5. `migrate --force`, `optimize`;
6. reload php-fpm, restart queue and scheduler, `php artisan up`;
7. ownership check of `storage/` and `bootstrap/cache`, `tidebox:doctor`,
   `deploy/smoke.sh` (as `cloudspace`).

Everything that touches the application runs as `cloudspace`, never as root.
Each deploy is appended to `/var/log/cloudspace-deploys.log` with the
previous release, whether migrations ran and the predeploy dump; the last
line of the deploy output prints the exact rollback command.

When a step fails the site stays in maintenance mode and the script prints
the rollback command.

## Rollback

The deploy output and `/var/log/cloudspace-deploys.log` name the exact
command for the release just deployed. Two cases:

```sh
# code only (the failed release ran no migration: "migrated=0" in the log)
sudo cloudspace-rollback v1.0.0

# code and database (a migration ran): the predeploy dump of the failed deploy
sudo cloudspace-rollback v1.0.0 /mnt/backup-usb/cloudspace/db/cloudspace-db-20270101-120000-predeploy.dump
```

What `cloudspace-rollback` does, in order: maintenance mode; stops the queue
and the scheduler (no job may run against a database being replaced);
checks out the previous tag and builds it (`composer install --no-dev`,
`npm ci`, `npm run build`, all as `cloudspace`); with a dump, asks for
confirmation (type `ROLLBACK`, or pass `--yes`) and restores it with
`pg_restore --clean --if-exists --single-transaction --exit-on-error` as
`cloudspace` with the application's role; lists tables the failed release
created (they are not in the dump; drop them before deploying that release
again); `optimize`, reload php-fpm, start queue and scheduler, `up`; then
`tidebox:fsck --quick`, `tidebox:doctor` and the smoke test.

Exit code 0: rolled back and every check passed. 1: a step failed (the site
stays in maintenance mode; the output names the step). 3: rolled back, but a
check after it failed (read its output above).

Rows written after the dump are gone; files uploaded in between keep their
bytes on disk and show up in `php artisan tidebox:fsck --orphans` (the
weekly `--delete-orphans` moves them into quarantine after a day).

### Choosing the dump

The predeploy dump is the one written by the deploy being undone; it is in
the deploy log line (`dump=...`) and in Settings > Backups (label
`predeploy`). Never use an older nightly dump for a rollback unless the
predeploy dump is missing: everything after it would be lost.

### Rehearsal (once, before real data goes in)

Right after the first production deploy, while the database is still empty
(or on a staging instance set up with `install.sh`; `TIDEBOX_DIR` points
the scripts at another checkout):

1. On a throw-away branch add a migration that creates a table
   (`rollback_rehearsal`), tag it `v0.0.0-rehearsal`, push it to the mirror
   and deploy it with `sudo cloudspace-deploy v0.0.0-rehearsal`.
2. Check the deploy log line: `migrated=1 dump=<path>`.
3. `sudo cloudspace-rollback <previous tag> <that dump>`; expect the warning
   "tables not in the dump ... rollback_rehearsal", exit code 0.
4. `sudo -u cloudspace php /opt/cloudspace/artisan tidebox:fsck --quick`
   exits 0; `migrate:status` shows no pending migration of the old release.
5. Drop the rehearsal table and delete the tag.

## Checks

```sh
sudo -u cloudspace php /opt/cloudspace/artisan tidebox:doctor          # exit 1 on any failure
sudo -u cloudspace php /opt/cloudspace/artisan tidebox:doctor --json
sudo -u cloudspace bash /opt/cloudspace/deploy/smoke.sh                  # curl only, safe any time
sudo systemctl start cloudspace-health.service && journalctl -u cloudspace-health -n 20
```

`tidebox:doctor` checks: production environment, debug off, APP_KEY,
database reachable with no pending migration, blob root writable with the
sentinel, at least 20 GiB free (`--min-free-gb`), scratch/`upload_tmp_dir`/
`sys_temp_dir` on the blob device, `post_max_size` above the upload chunk,
registration closed, trusted proxies not `*`, secure session cookie, PHP
extensions, ffmpeg/ffprobe (pdftoppm advised), not root, storage writable,
config/routes/events cached, scheduler heartbeat younger than 15 minutes,
no backup alert. `--first-run` turns a missing heartbeat and a backup alert
into warnings; `--no-env-check` skips the environment and cache checks on a
development checkout.

## Alerts

All alerts go through the host notifier `/usr/local/sbin/app-notify.sh`
(section `cloudspace`), which delivers to the management app or queues on
disk when the app is down.

| Source | When | Origin label |
| --- | --- | --- |
| `cloudspace-alert@<unit>.service` | the queue, the scheduler or php8.3-fpm enters the failed state (`OnFailure=`) | `cloudspace:unit:<unit>` |
| `cloudspace-health.timer` | `/up` not 200, a service not active, `/mnt/hdd` or the sentinel missing, heartbeat older than 15 minutes; once when it breaks, once when it recovers | `cloudspace:health` |
| scheduled task failed | any scheduled command exits non-zero (`App\Support\ScheduleAlerts`) | `cloudspace:schedule:<command>` |

Scheduled tasks run as `cloudspace`, which cannot call the root-only
notifier: their alerts are written to
`/opt/cloudspace/storage/app/alerts/*.json` and forwarded (then deleted) by
the next health run, so they arrive within 5 minutes. They are also logged
in `storage/logs`.

The heartbeat is `/opt/cloudspace/storage/app/scheduler-heartbeat`,
rewritten every 5 minutes by the scheduler.

## Logs

| What | Where |
| --- | --- |
| Application (daily files, 30 days) | `/opt/cloudspace/storage/logs/laravel-YYYY-MM-DD.log` |
| Output of the last run of each scheduled task | `/opt/cloudspace/storage/logs/schedule-*.log` |
| Queue worker, scheduler, health | `journalctl -u cloudspace-queue`, `-u cloudspace-scheduler`, `-u cloudspace-health` |
| php-fpm (worker warnings, pool) | `journalctl -u php8.3-fpm`, `/var/log/php8.3-fpm.log` |
| nginx | `/var/log/nginx/cloudspace.access.log`, `/var/log/nginx/cloudspace.error.log` |
| Deploys and rollbacks | `/var/log/cloudspace-deploys.log` |
| Nightly database backup | `/var/log/backup-cloudspace.log` |
| Long commands started with `systemd-run` | `journalctl -u <unit name>` |

## Units

```sh
systemctl status cloudspace-queue cloudspace-scheduler php8.3-fpm nginx
systemctl list-timers cloudspace-health.timer
sudo systemctl restart cloudspace-queue cloudspace-scheduler   # after editing .env: deploy.sh is better
```

The queue worker exits every hour (`--max-time=3600`) and systemd starts it
again; that is normal. Both long-running units restart on any exit; after 10
crashes in 10 minutes systemd gives up and the alert unit fires.

## Backups

Two parts, both nightly (times UTC; details and restores in
`docs/RESTORE.md`):

| Time | What | Where |
| --- | --- | --- |
| 01:30 | `/usr/local/sbin/backup-cloudspace.sh`: database dump (`tidebox:backup` as `cloudspace`), verified with `pg_restore -l`, then `tidebox:doctor` and `tidebox:fsck --quick`; result mail | `/mnt/backup-usb/cloudspace/db/` |
| 01:45 | existing S3 sync of `/mnt/backup-usb` (carries the dumps offsite; no `.env`, no blobs) | S3 |
| 02:15 | existing restic job to t1700, extended below: blobs, the backup directory, `.env`; touches the marker the Backups page reads | t1700 |

### Root crontab line

```sh
sudo crontab -e
# add:
30 1 * * * /usr/local/sbin/backup-cloudspace.sh >> /var/log/backup-cloudspace.log 2>&1
```

Test it once by hand (no success mail; a failure is always mailed):

```sh
sudo /usr/local/sbin/backup-cloudspace.sh --no-mail; echo "exit $?"
```

Expected: a line `dump ok: cloudspace-db-<date>-<time>.dump (<size>, <n>s,
<k> kept): pg_restore -l: <n> tabelle, presenti users files file_versions
shares, SHA-256 uguale al manifest` and `exit 0` (`exit 3` means the dump
is good but `tidebox:doctor` or `tidebox:fsck` reported something: the
mail and the log show which). The script never prunes (only
`tidebox:backup` deletes dumps beyond `TIDEBOX_BACKUP_KEEP`) and never
copies `.env` into the backup directory, which is synced to S3 unencrypted.

`/etc/logrotate.d/homeserver-backups` rotates the other backup logs: if it
lists the files one by one (`sudo cat /etc/logrotate.d/homeserver-backups`),
add `/var/log/backup-cloudspace.log` to it.

### restic: the diff for `/usr/local/sbin/backup-restic-t1700.sh`

The script is root-only and shared with the other services, so the change
is applied by hand. Written against the structure of the script as of
2026-12-05 (variables `PATHS`, `EXCLUDES`, exit code in `RC`); adapt the
context lines if it changed since:

```diff
-PATHS=(/mnt/hdd/seafile-data /mnt/hdd/minio /mnt/hdd/archivio-personale /mnt/backup-usb)
+PATHS=(/mnt/hdd/seafile-data /mnt/hdd/minio /mnt/hdd/archivio-personale /mnt/backup-usb
+       /mnt/hdd/cloudspace /opt/cloudspace/.env)
 EXCLUDES=(
   ...
   --exclude /mnt/backup-usb/lost+found
+  --exclude /mnt/hdd/cloudspace/tmp       # upload scratch, PHP and nginx temp files
+  --exclude /mnt/hdd/cloudspace/import    # import drop folder (sources being imported)
 )
@@ after the "case $RC" block that sets STATO, before the result mail @@
+# Tidebox shows the age of this marker in Settings > Backups. Only after
+# a complete run, and written as cloudspace: root never writes into a
+# directory the application owns.
+if [ "$RC" -eq 0 ]; then
+  runuser -u cloudspace -- touch /mnt/backup-usb/cloudspace/restic-ok \
+    || echo "$(date '+%F %T') could not touch the Tidebox marker"
+fi
```

`/mnt/hdd/cloudspace` holds the blobs (write-once, random names: each night
only new files are sent) and `/opt/cloudspace/.env` (with `APP_KEY`; the
restic repository is encrypted, this is the second copy of the key besides
the password manager). `/mnt/backup-usb` is already in the list, so the
dumps are in every snapshot too. Before the Seafile import adds about
295 GB, check that the repository on t1700 has room for it.

Then:

```sh
sudo bash -n /usr/local/sbin/backup-restic-t1700.sh && echo syntax ok
sudo /usr/local/sbin/backup-restic-t1700.sh --no-mail        # outside 01:00-02:30
ls -l --time-style=+%F_%T /mnt/backup-usb/cloudspace/restic-ok   # just now
```

and the next day Settings > Backups shows the off-machine copy as recent.
The restore drill (`sudo cloudspace-restore-drill`, `docs/RESTORE.md`)
proves the chain end to end; run it after the first nightly cycle and after
every change to it.

### APP_KEY escrow

`APP_KEY` encrypts the two-factor secrets and is needed to read a restored
database. Right after the first deploy:

```sh
sudo grep '^APP_KEY=' /opt/cloudspace/.env     # prints only that line
```

Store the value in the password manager (entry "Tidebox APP_KEY", with
the date). Its only other copy is `/opt/cloudspace/.env` inside the
encrypted restic repository. Never paste it anywhere else, never put it in
`/mnt/backup-usb` (synced to S3 in clear). If `APP_KEY` ever changes,
update the entry the same day. The restic repository password and the SSH
key for t1700 are escrowed the same way: without them no restic snapshot
can be read.

## Disaster recovery

When the server or its data disk is lost. Order matters: each step needs
the one before.

1. **Machine.** Install Ubuntu, Tailscale (same node name if possible, so
   `APP_URL` stays valid), and mount the new data disk at `/mnt/hdd`.
2. **Packages.** `php8.3-fpm` (with the extensions `tidebox:doctor`
   lists), `nginx`, `postgresql` 16, `composer`, `nodejs`/`npm`, `ffmpeg`,
   `poppler-utils`, `restic`.
3. **restic access.** The repository password and the SSH key for t1700
   from the password manager into `/root/.config/restic-t1700.pass` and
   `/root/.ssh/restic_t1700` (mode 600).
4. **Restore from restic** (newest snapshot): `/mnt/hdd/cloudspace` (the
   blobs), `/mnt/backup-usb/cloudspace` (the dumps) and
   `/opt/cloudspace/.env`, each with `restic restore latest --include
   <path> --target /` (`docs/RESTORE.md`, "Full restore").
5. **Install.** From a fresh clone of the repository at the release tag:
   `sudo deploy/install.sh` (creates the user and directories, keeps the
   restored `.env`; check `APP_KEY` against the password manager).
   `sudo chown -R cloudspace: /mnt/hdd/cloudspace/blobs /mnt/backup-usb/cloudspace`.
6. **Database.** Create the role and database with the password from
   `.env`, load the newest dump (`docs/RESTORE.md`, step 5 of "Full
   restore").
7. **Code.** Push the release tag to the new mirror and
   `sudo cloudspace-deploy <tag> --first-run` (runs the migrations a newer
   release needs).
8. **Check.** `tidebox:fsck --checksums --orphans` (detached, see "Long
   commands"), compare the counts with the dump's manifest, sign in.
9. **Backups again.** The root crontab line, the restic diff, the health
   timer is already enabled; the next morning Settings > Backups is green;
   run the restore drill.

## Post-go-live change procedure

Every repository change after go-live:

1. A branch; the change; `npm run types:check`, `npm run build`, and the
   owner's own check on the development instance.
2. Merge, tag (`v1.2.3`), `git push production v1.2.3`.
3. `sudo cloudspace-deploy v1.2.3`: it dumps the database before migrating
   and prints the rollback command.
4. Never during an import, a restore drill, a long `systemd-run` job or the
   01:00-02:30 backup window (`cloudspace-deploy` refuses the window and a
   running import by itself).
5. When `deploy/` changed: review it and run `sudo deploy/install.sh` from
   your checkout at the new tag (the deploy output says when root scripts
   differ).
6. If anything is wrong: "Rollback" above.

## Monitoring

Built in, nothing to set up:

- `cloudspace-health.timer` every 5 minutes (`/up`, services, volume,
  scheduler heartbeat), with one alert when it breaks and one when it
  recovers; unit failures and failed scheduled tasks ("Alerts" above);
- the nightly backup mail with `tidebox:doctor` and `tidebox:fsck
  --quick`; the weekly `fsck --quick` on Sunday 05:00;
- Settings > Backups and its warning in the sidebar (dump, restic marker,
  integrity check).

Optional, recommended: an external monitor that notices when the whole
server is down (the health timer runs on the server itself). In the uptime
tool on t1700 (on the tailnet): an HTTP(s) monitor on
`https://<tailnet host>:8444/up`, every 60 s, expecting 200, with its own
notification channel. With the public share gateway, a second monitor on
`https://share.<domain>/up` from outside.

## Long commands

Imports, `fsck --checksums`, the thumbnail backfill of a large import and
the media scan run for hours. Start them detached as transient units, so a
closed SSH session does not kill them and they run at low priority:

```sh
sudo systemd-run --unit=cloudspace-fsck-full --remain-after-exit \
    -p User=cloudspace -p Group=cloudspace \
    -p WorkingDirectory=/opt/cloudspace -p Environment=HOME=/var/lib/cloudspace \
    -p Nice=10 -p IOSchedulingClass=idle -p TimeoutStopSec=15min \
    /usr/bin/php artisan tidebox:fsck --checksums

journalctl -u cloudspace-fsck-full -f          # follow; Ctrl+C stops following only
systemctl status cloudspace-fsck-full          # "active (exited)" + status=0 when done
sudo systemctl stop cloudspace-fsck-full       # cancel (SIGTERM: import and fsck finish the current file first),
                                               # also needed before reusing the unit name
```

The output stays in the journal (`journalctl -u <unit> > file` to keep
it). Use one unit name per job (`cloudspace-import-<library>`,
`cloudspace-thumbs`, ...). Never start them during the 01:00-02:30 backup
window or while a restic run is active, and never two heavy jobs at once.

## WebDAV clients and rclone

Each transfer holds one of the 12 php-fpm workers, so keep the parallelism
of sync tools low. Recommended rclone flags:

```sh
rclone sync <src> cloudspace:<dst> --transfers 2 --checkers 4 --retries 3
```

Desktop sync (two-way `rclone bisync` on a timer, remote settings,
filters, scheduled task) is described and tested in
[desktop-sync.md](desktop-sync.md). Use vendor `owncloud` for the remote.

## Optional: X-Accel-Redirect

Off by default. It lets nginx send stored files instead of PHP (frees the
worker during downloads) but gives nginx read access to the blob tree. The
steps are in the comment block at the end of `deploy/nginx/cloudspace.conf`;
measure under rclone load first.
