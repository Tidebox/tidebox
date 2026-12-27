# Backups made by Tidebox

Tidebox backs up the whole server by itself, every night, with
[restic](https://restic.net) (BSD-2-Clause): the database, the files of every
account with their versions and trash, and what a restore needs. Plan and
phases: `docs/plan/backups.md`. Restoring a whole server: one command,
below; a few files: "Recovering files"; by hand: `docs/RESTORE.md` and the
last section.

Backups are set up in Settings > Backups or from the terminal
(`./tidebox backup ...`); both do the same.

## What a backup holds

Each night, at `TIDEBOX_BACKUP_TIME` (default `01:30`, in the time zone
chosen at the first run; Settings > Backups changes it):

1. the database is dumped into `storage/backups/db/` (the last
   `TIDEBOX_BACKUP_KEEP` dumps stay there, as before);
2. a snapshot goes to every enabled destination, one after the other, with:
   - the blob store (`TIDEBOX_ROOT`, `/var/www/html/storage/blobs` in
     Docker): every file, version and trashed item of every account;
   - `storage/app/backup/stage/`: `database.dump` (the dump just taken),
     `database.json` (what the database held), `server.json` (APP_KEY,
     version, address, server settings) and `catalog/<user>.jsonl.gz`, the
     list of each account's files, for "Recovering files" below;
3. the retention: 7 daily, 4 weekly and 12 monthly snapshots
   (`TIDEBOX_BACKUP_KEEP_DAILY`, `_WEEKLY`, `_MONTHLY`); on Sundays the space
   of the removed ones is freed (`restic forget --prune`).

Left out, because they are made again: thumbnails
(`cloudspace/<uid>/thumbs`), previews (`previews/`), the smart search model,
caches.

On Sundays, three hours after the backup, a check reads 5 % of the stored
data back (`TIDEBOX_BACKUP_CHECK_SUBSET`) and verifies it.

Every snapshot is encrypted with the **recovery key**, made with the first
destination. Tidebox keeps it encrypted with APP_KEY; you keep it somewhere
else. Without it the backups cannot be read, by you or by anyone.

## Settings > Backups

The page an admin sees in Settings:

- the state of the backups at the top, with a progress bar while one runs.
  "Back up now" hands the backup to the backup service (the page can be
  closed meanwhile); with no destination it only dumps the database;
- **Where backups go**: each destination with its state, its last backup
  and, for a disk, the free space seen at the last backup. Its menu tests
  the connection, reads the backups back now, leaves it out of the nightly
  backup or removes it (its backups stay where they are). Below, the
  buttons to add a disk, another server or S3 storage;
- **When and how many**: the time of the nightly backup, in the time zone
  chosen at the first run, and how many backups to keep (daily, weekly,
  monthly). Saved in the server settings, so they win over
  `TIDEBOX_BACKUP_TIME` and `TIDEBOX_BACKUP_KEEP_*`;
- **Recovery key**: Download (a text file with the key and the restore
  steps) and Show, both after your password. After the first destination
  the page shows the key once and asks you to confirm you saved it;
- **Last backups**: the last 12 runs and checks, with the reason of a
  failure;
- **Recover files from a backup** (below) and **If the server breaks**, the
  steps of a whole restore with the command to copy;
- **On this server**: the database dumps kept next to the data and the
  integrity check of the files.

Adding another server is done in two steps: the page reads the server's
host key and shows its fingerprint, to compare with the one the server
shows, and the line to add to `~/.ssh/authorized_keys` there; "Connect"
then saves it, trusting only that key. A destination that cannot be
reached is not saved: the dialog says why.

In Docker the disk of this computer is chosen in the terminal
(`./tidebox backup disk`, below): only the backup service sees it. The page
shows the commands and the disk as soon as it is added.

## Docker

The backups run in the `backup` service (same image, the `backup` queue only,
1 GB of memory). It is the only service that sees the backup disk.

```sh
./tidebox backup disk                 # list the disks this computer has
./tidebox backup disk /media/backup   # use this one (prepares tidebox-backup/ on it)
./tidebox backup add sftp backup@nas.local:/volume1/tidebox [--port=22]
./tidebox backup add s3 s3.example.org/my-bucket/tidebox --access-key=KEY [--region=eu-1]
./tidebox backup list                 # destinations and their last backup
./tidebox backup now                  # back up now
./tidebox backup check                # read the backups back
./tidebox backup test <id>            # try a destination
./tidebox backup key                  # show the recovery key
./tidebox backup remove <id>          # forget a destination (its backups stay there)
```

### The disk of this computer

Docker cannot see the computer's disks, so the disk is chosen on the server.
`./tidebox backup disk /media/backup` refuses the disk that holds Tidebox's
own data (a backup there protects nothing) and FAT32 disks (files over 4 GB),
makes the folder `tidebox-backup/` writable by the container user (uid 1000,
with `sudo` when needed), writes the marker file `.tidebox-backup-disk` in
it, sets `TIDEBOX_BACKUP_DISK` in `.env` and adds the disk as a destination.

A backup writes nothing when the marker is missing: when the disk is
unplugged its mount point is an empty folder of the system disk, and the run
fails with `disk_missing` instead of filling it. Mount the disk always at the
same place (an `/etc/fstab` line with `nofail`, or your system's disk tool).
To unplug it, stop the service first (`docker compose stop backup`); once
it is back, `./tidebox start`. Details: `docs/install.md`, "The backup disk".

### Another server (SFTP)

Tidebox signs in with a key of its own (`storage/app/backup/ssh/id_ed25519`).
`add sftp` shows the other server's host key fingerprint: compare it with
the one the server shows (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`
on that server) and answer yes. Tidebox then trusts only that key. It prints
the line to add to `~/.ssh/authorized_keys` of the user on the other server.
Any server with SSH and SFTP works: a NAS, a VPS, a friend's computer.

### S3-compatible storage

Endpoint and bucket, an access key, and the secret key (asked, never on the
command line). Any S3-compatible provider or a self-hosted one works.

## Bare metal

Install restic (`TIDEBOX_BACKUP_RESTIC` when not on PATH) and the OpenSSH
client. The worker must also take the `backup` queue
(`queue:work --queue=default,thumbs,backup`). A disk destination uses
`TIDEBOX_BACKUP_DISK` as its path, with `tidebox-backup/.tidebox-backup-disk`
made by hand. A server that keeps its own restic job (as
`deploy/backup-restic-*.sh`) can leave this feature off: nothing runs while
there is no destination.

## When a backup fails

`./tidebox backup list` shows the last result of each destination;
`storage/logs` has the details. The codes:

| Code | Meaning |
| --- | --- |
| `disk_missing` | the backup disk is not connected |
| `disk_unset` | no backup disk chosen (`./tidebox backup disk`) |
| `no_space` | the destination is full |
| `unreachable` | the other server did not answer |
| `auth_failed` | the other server refused Tidebox's key, or the S3 keys are wrong |
| `host_key_changed` | the other server answers with another host key: check why before adding it again |
| `repo_missing` | the backups that were there are gone (a new or emptied disk: `./tidebox backup disk <folder>`, then `./tidebox backup init <id>`; elsewhere only `init`) |
| `repo_changed` | another set of backups is there; nothing was written |
| `wrong_key` | the recovery key does not open the backups there |
| `locked` | another restic process is using the backups |
| `stalled` | restic printed nothing for `TIDEBOX_BACKUP_IDLE_TIMEOUT` seconds |
| `cancelled` | the run was stopped (restart of the service or of the server) |
| `dump_failed` | the database could not be dumped, so no backup was made |
| `snapshot_gone` | the backup chosen for a recovery was removed meanwhile: read the list again |
| `no_catalog` | that backup holds no list of files (made before 0.6.0) |
| `quota` | not enough space in the account for the files to recover |
| `server_full` | not enough space on the server's disk for the files to recover |
| `not_there` | nothing of what was picked is in that backup |
| `damaged` | what was picked is damaged in that backup: try another day, and `tidebox:backup-check` |
| `unreadable` (warning) | the snapshot was made without some files restic could not read |

The app's backup alert turns on when the last backup to a destination
failed, or the last good one is older than `TIDEBOX_BACKUP_STALE_AFTER_HOURS`
(36). With a mailbox connected, Tidebox also writes to the admin: one e-mail
when a problem appears and one when it is over ([email.md](email.md)).

## Recovering files

Settings > Backups > Recover files from a backup, for an admin:

1. choose where from (with more than one destination) and which backup;
2. look through your own files as they were then: by folder, by name, or
   only what is not there any more. A label says what is gone, in the
   trash, or changed since;
3. tick files or whole folders and press Recover.

Everything comes back into a new folder, "Recovered on <date>"; nothing you
have now is replaced or removed, and two items with the same name are both
kept. Photos and videos show in Photos, at the date they were taken.

- Each account sees only its own files, admins included. The files of
  somebody else come back with a whole restore, or by hand.
- What was in the trash at the time of the backup is not listed (it is in
  the backup, for a whole restore). Old versions, shares, albums, stars
  and what an import knew about a photo (description, a place or date that
  is not in the file) do not come back this way: only the files as they
  were.
- Backups made before 0.6.0, or by another tool, hold no list of files
  (`no_catalog`).
- The space of the account and of the disk is checked before starting and
  as it goes on. Stop keeps what was recovered until then.
- A file whose data is damaged in the backup is left out and named; the
  others come back.
- An account made after a restore of an older backup may take an id that
  later backups know as somebody else's: those lists do not open for it
  (`no_catalog`).

The work is done by the `backup` service, one thing at a time: during a
backup the recovery waits for its end. The list of backups is saved after
each backup in `storage/app/backup/snapshots/<destination>.json`
(the button next to the list reads it again). Opening a backup restores
only the person's list and makes a small SQLite index in
`storage/app/backup/recover/`, removed after a day. Files are restored in
groups (500 files or 1 GB) into the scratch folder, then stored like an
upload, so quotas, checksums and the change log hold.

## Restoring a whole server

On a new computer with Docker:

```sh
curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore
```

or `./tidebox restore` in an installed Tidebox that has no accounts yet.
It asks where the backups are, the recovery key and which backup, then
(`tidebox:restore` in the `backup` service, then the helper):

1. reads the destination without locking it (`restic --no-lock`), so a
   read-only disk or account works; for SFTP this computer makes a new
   key (`storage/app/backup/ssh`), shown for the other server's
   `authorized_keys` after you confirm the host key;
2. brings back the stage folder of the snapshot into
   `storage/app/backup/restore/` and reads `server.json` and
   `database.json`: a backup of a newer Tidebox, or of another database
   engine, stops here;
3. brings back the blob store into this server's `TIDEBOX_ROOT`
   (`restic restore <snapshot>:<blob root> --overwrite if-changed`, so a
   restore cut short starts again where it stopped);
4. checks the dump against its SHA-256 and loads it: on PostgreSQL,
   pg_restore writes the SQL and psql runs it as one transaction that
   stops at the first error (all of it or nothing), after removing the
   tables `migrate` made on the empty database; the `SET
   transaction_timeout` that pg_restore 17 writes is dropped on the way,
   since the PostgreSQL 16 of the Docker install refuses it; every
   thumbnail is unlinked, since none is in the backup;
5. hands the old `APP_KEY` (and `APP_PREVIOUS_KEYS`) to the helper
   (`tidebox:restore --print-env`), which writes them into `.env`; then
   `migrate`, `tidebox:file-changes --reset`, `tidebox:fsck`, start, and
   `tidebox:thumbs` in the background.

A restore never runs into a Tidebox with accounts: it says so and leaves
it running. If it stops after the database was loaded, the next
`./tidebox restore` finishes it: what it needs is removed only when the
restored server runs (`--done`).

To restore next to a Tidebox that runs on the same computer, give the installer
another folder (`TIDEBOX_DIR`). The destinations then come back switched off
(`--pause-backups`): two servers writing into the same backups would thin
out each other's, because the retention keeps one a day of both. On another
computer, keep the old server off.

The destinations, their history and the recovery key come back with the
database: the next nightly backup goes on in the same set of backups.
Two of them need a step on the new computer:

- other servers over SFTP know the key of the old computer: the restore
  ends with the line of the new one, for their `authorized_keys`
  (`./tidebox backup test <id>` shows it again when a server refuses it);
- the backup disk, after a restore from another server or from S3:
  `./tidebox backup disk <folder>` once it is plugged in.

## Restoring by hand

With restic on any computer, the recovery key, and the destination:

```sh
# the repository: <disk>/tidebox-backup/restic, sftp:user@host:/folder,
# or s3:https://endpoint/bucket/prefix (with AWS_ACCESS_KEY_ID and
# AWS_SECRET_ACCESS_KEY set)
restic -r /media/backup/tidebox-backup/restic snapshots
restic -r /media/backup/tidebox-backup/restic restore latest --target /tmp/tidebox-restore
```

restic asks for the recovery key. `/tmp/tidebox-restore` then holds
`var/www/html/storage/blobs/` (the files) and
`var/www/html/storage/app/backup/stage/` (`database.dump`, `server.json`).
Put the blobs back as `<data>/storage/blobs`, take `APP_KEY` from
`server.json` into `.env`, and load `database.dump` as in step 5 of
"Docker install > Restore" in `docs/RESTORE.md`.

One file, as it was on a date, is easier from the page ("Recovering files"
above). By hand: `restic -r … find <name>`, then
`restic -r … restore <snapshot> --target /tmp/r --include <path>`. The
blob store keeps contents under random names; the lists in `stage/catalog/`
and the dump say which blob is which file.
