# Backups and restore

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names and the backup dump names
> (`cloudspace-db-*.dump`). Settings are read from `TIDEBOX_*` first and from the
> old `CLOUDSPACE_*` names as a fallback; the old `cloudspace:*` artisan commands
> still work as hidden aliases.

Tidebox keeps your data in two places, and a backup needs both:

| What | Where | Backed up by |
| --- | --- | --- |
| File contents (blobs) | the root of the `cloudspace` disk (`TIDEBOX_ROOT`) | the host's off-machine job (restic) |
| Everything else: accounts, folders, names, versions, trash, shares, app passwords, devices | the database | `php artisan tidebox:backup` (a dump), then copied by the same restic job |

The blob store is write-once with random file names, so restic copies only what is new each night.
What restic cannot reconstruct is the database: that is what the dump is for. The dump alone is **not**
a backup of your files.

Settings > Backups shows both absolute paths the host job must include, the state of the last dump,
of the off-machine copy and of the last integrity check, and warns in the sidebar when any of them is
failing or stale.

## What runs when

The two host jobs and the trash purge run in UTC. The Sunday check, and the dump of the Docker
install, run in the server's time zone, the one chosen at the first run.

| Time | What | Who |
| --- | --- | --- |
| 01:30 nightly | `php artisan tidebox:backup` writes `<backup.path>/db/cloudspace-db-<Ymd>-<His>.dump` and prunes beyond `TIDEBOX_BACKUP_KEEP` (30); the script verifies it and mails the result | `/usr/local/sbin/backup-cloudspace.sh` (root crontab, `deploy/backup-cloudspace.sh`) |
| 02:15 nightly | restic snapshot of the blob root and of `<backup.path>`; on success it touches the marker file | host cron script |
| 04:10 nightly | trash purge (after both backups, so tonight's purge is still in last night's snapshot) | Laravel scheduler |
| Sunday 05:00 | `php artisan tidebox:fsck --quick` writes `<backup.path>/last-check.json` | Laravel scheduler |
| before every migration | `php artisan tidebox:backup --label=predeploy` | `deploy/deploy.sh` |

That table is the bare-metal server. With the Docker install the scheduler container takes the
01:30 dump itself (`TIDEBOX_BACKUP_SCHEDULE=true` in the image, `routes/schedule/backup.php`), and
there is no off-machine job until you add one: see [Docker install](#docker-install).

`tidebox:backup` is the only thing that deletes old dumps; the host script never prunes them.
A run can also be started from Settings > Backups ("Back up now").

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `TIDEBOX_BACKUP_PATH` | `storage/app/backups` | Directory for dumps (`db/`), `manifest.json`, `last-run.json` and fsck's `last-check.json` |
| `TIDEBOX_BACKUP_KEEP` | `30` | Dumps kept; `0` keeps all |
| `TIDEBOX_BACKUP_EXTERNAL_MARKER` | unset | File the restic script touches after every successful run. Unset: the off-machine copy is not monitored |
| `TIDEBOX_BACKUP_STALE_AFTER_HOURS` | `36` | A dump or marker older than this makes the backup "overdue" |

The host script, after a successful restic run, does no more than:

```sh
touch "$TIDEBOX_BACKUP_EXTERNAL_MARKER"
```

The marker must be writable by the restic job and readable by the PHP process.

## Files in the backup directory

```
<backup.path>/
  db/cloudspace-db-20261206-013000.dump                 the dump (mode 0600)
  db/cloudspace-db-20261206-013000.manifest.json        what the database held at that moment
  manifest.json                                         the manifest of the newest dump
  last-run.json                                         the last run, good or failed
  last-check.json                                       the last tidebox:fsck
```

The manifest lists row counts (users, files, file_versions, shares, ...), the distinct blobs the
database refers to and their total size, the blob disk and its absolute root, the last migration and
the SHA-256 of the dump. On PostgreSQL the dump is `pg_dump --format=custom --no-owner
--no-privileges`, without the rows of `sessions`, `cache`, `cache_locks`, `jobs` and `job_batches`
(their tables are restored empty). On SQLite the dump is a consistent copy of the database file
(`VACUUM INTO`).

## The APP_KEY

`APP_KEY` from `.env` encrypts some columns (for example the two-factor secrets). A restored database
without the same key cannot read them: two-factor sign-in breaks until it is removed with
`php artisan tidebox:user <email> --disable-2fa`, once for every account that used it.

Keep the key in two places only:

- the owner's password manager;
- the encrypted restic job's own configuration (the restic repository is encrypted).

**Never** put it into a directory that is synced in clear to S3 or anywhere else, and never into the
backup directory itself.

## Full restore (new disk or new machine)

Assumptions: the application code is checked out and built (`composer install --no-dev`,
`npm ci && npm run build`), PostgreSQL 16 is installed, and the restic repository and its password
are at hand. Use a `pg_restore` that is not older than the `pg_dump` that wrote the dump.

1. **Stop the application** so nothing writes while you restore: the web server's PHP pool, the
   queue worker and the scheduler.

2. **Restore the blobs** to the blob root (`TIDEBOX_ROOT`), from the latest snapshot:

   ```sh
   restic -r <repo> restore latest --include /mnt/hdd/cloudspace/blobs --target /
   ```

   Keep owner and permissions: the PHP user must be able to read and write them.

3. **Restore the backup directory** from the same snapshot (it contains the dumps):

   ```sh
   restic -r <repo> restore latest --include <backup.path> --target /
   ```

4. **Write `.env`** with the database settings and the `APP_KEY` from the password manager.

5. **Create an empty database** owned by the application role, then load the newest dump:

   ```sh
   createdb -O cloudspace cloudspace
   pg_restore --clean --if-exists --no-owner --no-privileges \
       -h 127.0.0.1 -U cloudspace -d cloudspace \
       <backup.path>/db/cloudspace-db-<newest>.dump
   ```

   `--clean --if-exists` also lets you restore over an existing database. A few "does not exist"
   notices on an empty database are normal.

   On SQLite: copy the dump over the database file (`cp <dump> database/database.sqlite`).

6. **Bring the schema up to date** (no-op when the code is the same version as the dump):

   ```sh
   php artisan migrate --force
   php artisan optimize
   ```

   Then void the cursors of the phone apps: the restored change log is older than what they have
   already seen, and every app must list its offline folders again.

   ```sh
   php artisan tidebox:file-changes --reset
   ```

7. **Check the store against the database**:

   ```sh
   php artisan tidebox:fsck --checksums --orphans
   ```

   - *Missing* blobs mean the blob snapshot is older than the dump (it should not be: the dump runs
     at 01:30, the snapshot at 02:15). Restore those files from an older snapshot, or accept them as
     lost.
   - *Orphans* are files uploaded between the dump and the snapshot: their rows are not in the
     dump. They are harmless; `tidebox:fsck --delete-orphans` moves them into quarantine after a
     day.

8. **Compare the counts** with the manifest of the dump you loaded:

   ```sh
   cat <backup.path>/db/cloudspace-db-<newest>.manifest.json
   psql -d cloudspace -c "select (select count(*) from users) users,
       (select count(*) from files) files,
       (select count(*) from file_versions) file_versions,
       (select count(*) from shares) shares"
   ```

9. **Start the application** again and sign in. Open Settings > Backups and run a backup, so the
   status starts from a good dump.

## Docker install

Backups made by Tidebox itself (a destination in Settings > Backups) come
back with one command on a new computer:
`curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore`
(`docs/install.md`, "Restoring a whole server"). This section is for the
database dumps alone, and for copies made by your own tools.

For an installation made by `install/install.sh`. Everything below runs in the install folder
(`~/tidebox`, or `/opt/tidebox` as root), with `sudo` in front of `docker` when your user is not in
the `docker` group. Not yet tried end to end, like the restore drill below.

### What to keep, and where

| What | Where | In the copy? |
| --- | --- | --- |
| `docker-compose.yml`, `.env`, `tidebox` | the install folder | yes: `.env` holds `APP_KEY` and the database password; keep `APP_KEY` in your password manager too |
| File contents, thumbnails, database dumps | `<data>/storage` (`blobs/`, `backups/db/`) | yes |
| The live database | `<data>/postgres` | no: copied while it runs it is not consistent; the dumps restore it |
| The smart search model | `<data>/ml-models` | not needed: it can be downloaded again |

The scheduler writes a dump every night at 01:30 (the server's time zone) and keeps 7. Copy the install folder and
`<data>/storage` to another disk or machine after that, every day (rsync, restic, a NAS job: any
tool). Blobs never change once written, so each copy only adds what is new. To have
Settings > Backups watch that copy, let the job touch a file inside the storage folder when it
succeeds, for example `<data>/storage/backups/offsite-ok`, and set in `.env`:

```sh
TIDEBOX_BACKUP_EXTERNAL_MARKER=/var/www/html/storage/backups/offsite-ok
```

then `./tidebox start`. The page warns when the marker is older than 36 hours.

### Restore

On the same machine or a new one with Docker:

1. **Stop Tidebox** if it runs: `./tidebox stop`.

2. **Put the copy back**: the install folder with its `.env`, and `<data>/storage`. If the data
   folder is now somewhere else, change `TIDEBOX_DATA_DIR` in `.env`.

3. **Set the old database aside and start an empty one**:

   ```sh
   mv <data>/postgres <data>/postgres.old    # when it exists
   docker compose up -d --wait postgres
   ```

4. **Give the files back to the app user** (uid 1000 in the image):

   ```sh
   docker compose run --rm --no-deps --user 0 --entrypoint chown app -R 1000:1000 /var/www/html/storage
   ```

5. **Load the newest dump** (`ls <data>/storage/backups/db/`). The single quotes matter: the
   variables are read inside the container, from `.env`.

   ```sh
   docker compose run --rm --no-deps app sh -c 'PGPASSWORD="$DB_PASSWORD" pg_restore \
       --clean --if-exists --no-owner --no-privileges \
       -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d "$DB_DATABASE" \
       /var/www/html/storage/backups/db/cloudspace-db-<newest>.dump'
   ```

   A few "does not exist" notices on an empty database are normal, and so
   is one error about `transaction_timeout` (the `pg_restore` 17 of the
   image talks to the PostgreSQL 16 of the stack, which does not know that
   setting): pg_restore goes on, and ends with "errors ignored on restore: 1".

6. **Bring the schema up to date, void the phone apps' cursors, check the store**:

   ```sh
   docker compose run --rm --no-deps app php artisan migrate --force
   docker compose run --rm --no-deps app php artisan tidebox:file-changes --reset
   docker compose run --rm --no-deps app php artisan tidebox:fsck --checksums --orphans
   ```

   The fsck results mean the same as in step 7 of the full restore above.

7. **Start Tidebox**: `./tidebox start`. Sign in, open Settings > Backups and run a backup. When
   everything is there, delete `<data>/postgres.old`.

Lost `APP_KEY`? Two-step sign-in cannot be read any more; remove it with
`docker compose run --rm --no-deps app php artisan tidebox:user <email> --disable-2fa`, once for
every account that used it.

## Restoring one file

With backups made by Tidebox (0.6.0 and later), use Settings > Backups > Recover files from a
backup: `docs/backups.md`, "Recovering files". The rest of this section is for the other cases.

A single file does not need a database restore. Find it in Tidebox (it may be in the trash, or
an older version may be under Versions). If the row exists but the content is gone (fsck reports it
missing), its blob path is in `files.disk_path`; restore that one path with
`restic restore latest --include <blob root>/<disk_path>`.

## Restoring one file or folder as of date X

For a file or folder that was deleted for good (trash emptied) or changed
since, as it was on a given night. Nothing below touches the live database
or the store: the old state is read from a scratch database and restored
into a new folder you then check and move.

The pieces: the dump of that night (in `<backup.path>/db` for 30 days, in
every restic snapshot of the backup directory, and in S3 for 60 days) says
which blob held each file; the restic snapshot of the same night (02:15,
after the 01:30 dump) holds those blobs.

1. **Find the dump of date X** (`20270115` below):

   ```sh
   sudo ls -l /mnt/backup-usb/cloudspace/db/ | grep 20270115
   ```

   Older than the 30 kept dumps: restore it from the snapshot of that night
   into a scratch directory, and use that path below.

   ```sh
   sudo restic -o rclone.program="ssh -i /root/.ssh/restic_t1700 -o BatchMode=yes restic@<t1700>" \
       -r rclone:t1700 --password-file /root/.config/restic-t1700.pass snapshots
   sudo restic ... restore <snapshot of the night after X> --target /var/tmp/asof-dump \
       --include '/mnt/backup-usb/cloudspace/db/cloudspace-db-20270115-*'
   sudo chown -R cloudspace: /var/tmp/asof-dump
   ```

2. **Restore it into a scratch database** owned by the application's role
   (`cloudspace_prod` below; it is `DB_USERNAME` in `.env`), as the
   `cloudspace` user, never as the postgres superuser:

   ```sh
   sudo -u postgres createdb --owner=cloudspace_prod cloudspace_asof_20270115
   sudo -u cloudspace sh -c 'cd /opt/cloudspace && PGPASSWORD="$(php -r "require \"vendor/autoload.php\"; \$a = require \"bootstrap/app.php\"; \$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config(\"database.connections.pgsql.password\");")" \
       pg_restore --no-owner --no-privileges -h 127.0.0.1 -U cloudspace_prod -d cloudspace_asof_20270115 \
       /mnt/backup-usb/cloudspace/db/cloudspace-db-20270115-013000.dump'
   ```

   A few errors about extension comments are harmless.

3. **Map path to blob with `tidebox:manifest` against that database.**
   The production configuration is cached, and a cached configuration
   ignores environment variables. `APP_CONFIG_CACHE` pointing at a file that
   does not exist makes Laravel read `.env` plus the environment again, so
   `DB_DATABASE` takes effect. Check first that the command really sees the
   scratch database:

   ```sh
   ASOF='env APP_CONFIG_CACHE=/nonexistent/config.php DB_DATABASE=cloudspace_asof_20270115'
   sudo -u cloudspace $ASOF php /opt/cloudspace/artisan db:show | head -n 8
   #   ... Database  cloudspace_asof_20270115      <- must be the scratch database
   sudo -u cloudspace mkdir -p /var/lib/cloudspace/asof
   sudo -u cloudspace $ASOF php /opt/cloudspace/artisan tidebox:manifest --user=<e-mail> \
       --path='/Documenti/Contratti' --blob-paths --out=/var/lib/cloudspace/asof/manifest.tsv
   ```

   `--path` is a folder of the account named by `--user` (the e-mail or id it had in that dump);
   `--user` may be left out only when the dump holds a single account.

   Each line is `<path below --path>\t<size>\t<mtime>\t<blob path>` (`-`
   for an empty file). For a
   single file use its folder as `--path` and keep only its line
   (`grep -P '^name\.pdf\t'`).

4. **Restore those blobs** from the snapshot of the night after X (the
   blob root is `/mnt/hdd/cloudspace/blobs`):

   ```sh
   sudo mkdir -m 700 /var/tmp/asof-blobs
   sudo cut -f4 /var/lib/cloudspace/asof/manifest.tsv | grep -vx -- '-' \
       | sed 's#^#--include=/mnt/hdd/cloudspace/blobs/#' \
       | sudo xargs -d '\n' restic -o rclone.program="..." -r rclone:t1700 \
           --password-file /root/.config/restic-t1700.pass --no-lock \
           restore <snapshot> --target /var/tmp/asof-blobs
   sudo chown -R cloudspace: /var/tmp/asof-blobs
   ```

   (For thousands of files, run `xargs` with `-n 500` so each restic call
   gets a bounded list.)

5. **Rebuild the folder with the original names and dates**, as
   `cloudspace`, in the import drop folder:

   ```sh
   sudo -u cloudspace bash -c '
       out=/mnt/hdd/cloudspace/import/asof-20270115
       mkdir -p "$out"
       while IFS=$'"'"'\t'"'"' read -r path size mtime blob; do
           mkdir -p "$out/$(dirname -- "$path")"
           if [ "$blob" = "-" ]; then
               : > "$out/$path"                       # an empty file has no blob
           else
               src="/var/tmp/asof-blobs/mnt/hdd/cloudspace/blobs/$blob"
               [ -f "$src" ] || { echo "missing: $path"; continue; }
               cp -- "$src" "$out/$path"
           fi
           touch -d "@$mtime" -- "$out/$path"
       done < /var/lib/cloudspace/asof/manifest.tsv'
   ```

6. **Import it into a new folder** (copy mode; nothing existing is touched)
   and check it in the browser, then move what you need where it belongs:

   ```sh
   sudo -u cloudspace php /opt/cloudspace/artisan tidebox:import --user=<e-mail> \
       /mnt/hdd/cloudspace/import/asof-20270115 --into='/Restored 2027-01-15' --dry-run
   sudo -u cloudspace php /opt/cloudspace/artisan tidebox:import --user=<e-mail> \
       /mnt/hdd/cloudspace/import/asof-20270115 --into='/Restored 2027-01-15'
   ```

   (`--user` names the account that gets the folder; it may be left out on a server with a single
   account.)

   (A single file can just as well be uploaded from the browser.)

7. **Clean up**:

   ```sh
   sudo -u postgres dropdb cloudspace_asof_20270115
   sudo rm -rf /var/tmp/asof-blobs /var/tmp/asof-dump /var/lib/cloudspace/asof
   sudo rm -rf /mnt/hdd/cloudspace/import/asof-20270115
   ```

## Restore drill

Repeat this after the first nightly cycle, after every change to the backup
chain, and before Seafile is decommissioned. It never touches the live
database or the store:

```sh
sudo cloudspace-restore-drill            # newest dump, 20 random blobs from the latest snapshot
```

What it does (`deploy/restore-drill.sh`): restores the newest dump into a
new scratch database `cloudspace_drill_<time>` owned by the application's
role (pg_restore runs as `cloudspace`, never as the postgres superuser),
prints the row counts next to the counts in the dump's manifest, picks 20
random blobs of at most 256 MiB that the restored database refers to,
restores exactly those from the latest restic snapshot into a root-only
directory under `/var/tmp`, compares size and SHA-256 with the database,
then drops the scratch database and deletes the directory.

Options: `--dump FILE`, `--samples N`, `--max-size-mb N`, `--snapshot ID`,
`--no-blobs` (database part only), `--keep` (leave the scratch database
and directory for inspection), `--work DIR` (another root-owned scratch
parent). The restic settings come from `/etc/cloudspace-restic.env` when it
exists (root-owned, `RESTIC_REPOSITORY`, `RESTIC_PASSWORD_FILE`,
`RESTIC_RCLONE_PROGRAM`), otherwise the values of the t1700 job are
assumed with the host name `t1700` (`RESTIC_T1700_HOST=<address>` when it
does not resolve).

Expected end of the output:

```
==> restore drill PASSED
Line for docs/RESTORE.md:
| 2027-01-16 | cloudspace-db-20270116-013000.dump | yes | 20/20 blobs from snapshot latest identical |
```

Exit code 0 when everything matched, 1 otherwise. The counts must match
`counts` in the dump's manifest (users, files, file_versions, shares, ...).
Paste the line into the table:

| Date | Dump | Counts match | Notes |
| --- | --- | --- | --- |
| 2026-12-18 | cloudspace-db-20261218-184732.dump | yes | 20/20 blobs from snapshot latest identical; first drill, run right after go-live |
