# Backups from Settings: plan (0.6.0)

Status: proposed 2026-12-22, mockup approved the same day (Settings >
Backups: state, destinations, schedule and retention, recovery key, what is
inside, history, recover files).

## Goal

Today a Docker install backs up only its database, every night, onto the
same disk as the files (`tidebox:backup`, `routes/schedule/backup.php`).
A copy anywhere else is left to the person (`docs/RESTORE.md`, the restic
job of a bare-metal host, watched through
`tidebox.backup.external_marker`). A broken disk loses everything.

0.6.0 makes the full backup part of Tidebox: files and database, to a
second disk of the same computer, another server over SFTP or S3-compatible
storage, set up and watched in Settings > Backups, encrypted with a
recovery key that only the owner keeps, and restorable with one command on
a new computer.

## Decisions

- **Engine: restic** (BSD-2-Clause), run by Tidebox. Encrypted,
  deduplicated, incremental snapshots; local, SFTP and S3 backends built in;
  `backup --json` gives a summary with `snapshot_id`, `data_added`,
  `files_new`, `total_duration`; `forget --keep-daily/--keep-weekly/
  --keep-monthly --prune` applies the retention; `check
  --read-data-subset` reads part of the data back. The image installs the
  Alpine packages `restic`, `openssh-client` and `openssh-keygen`; bare
  metal finds `restic` on PATH or in `tidebox.backup.restic`.
- **One recovery key for every destination.** Tidebox generates it (32
  random bytes, shown in groups), uses it as the restic repository password
  and stores it encrypted with `APP_KEY`. The owner downloads it when the
  first destination is added (`tidebox-recovery-key.txt`: the key, the
  server's address, the date, the restore command) and can show it again
  after confirming the password. Without it no backup can be opened.
- **What a snapshot holds:** `storage/blobs` (every account's files,
  versions and trash), the database dump just taken (`storage/backups/db`),
  and `server.json`: `APP_KEY`, the version, the access mode and the server
  settings a restore needs. Left out, because they are made again:
  thumbnails and previews (`cloudspace/*/thumbs`, `*/previews`), the smart
  search model, temp and cache folders.
- **Order of a run:** dump the database (the existing `BackupService::run`),
  then snapshot. Blobs are write-once with random names, so the snapshot
  holds every blob the dump points to; a blob created after the dump is an
  orphan after a restore (harmless, `tidebox:fsck` reports it).
- **A container of its own.** Restic needs more memory than the worker's
  512 MB on a large library. A `backup` service (same image, `command:
  ["worker"]`, `TIDEBOX_QUEUES=backup`, memory limit 1 GB, `GOGC=50`) takes
  the backup jobs from the queue. Only this service mounts the backup disk
  and the SSH key; the web app never gets write access to them. The
  scheduler dispatches the run at the chosen time; "Back up now" dispatches
  the same job.
- **The disk of this computer** is chosen on the server, because Docker
  cannot see the host's disks: `./tidebox backup disk` lists the disks
  under `/mnt`, `/media` (and `/Volumes` on a Mac) with their free space;
  `./tidebox backup disk /media/backup` makes a `tidebox-backup` folder
  writable by the container user (uid 1000, with `sudo` when needed),
  writes the marker file `.tidebox-backup-disk` in it, sets
  `TIDEBOX_BACKUP_DISK` in `.env` and recreates the `backup` service. The
  mount uses `bind.propagation: rslave`, so a disk plugged in later is seen.
  A run refuses to write when the marker is missing: an unplugged disk
  leaves an empty folder on the system disk, and nothing may fill it.
- **Another server (SFTP):** Tidebox generates an ed25519 key
  (`storage/backup/ssh/`, 0600) and shows the `authorized_keys` line to
  paste on the other server. On the first connection it shows the server's
  host key fingerprint and pins it in its own `known_hosts` only after the
  owner confirms. Keep-alive options are set (`sftp.server-alive-interval`).
- **S3-compatible storage:** endpoint, bucket, region, access key, secret;
  the secret encrypted with `APP_KEY`.
- **Secrets never on a command line:** the password goes in a 0600 file
  deleted after the run (`--password-file`), credentials in the process
  environment, so `ps` never shows them; nothing of them is logged.
- **Only the owner** manages backups (as the Backups page today). The
  existing tiles (dump, external marker, integrity check) stay: the
  external marker only shows when it is set, for hosts with their own job.

## Data

- `backup_destinations`: id, kind (`disk`, `sftp`, `s3`), name, settings
  (encrypted JSON: host, port, user, path, endpoint, bucket, region, keys),
  restic repository id, host key fingerprint (sftp), enabled, timestamps.
- `backup_runs`: id, destination id, kind (`backup`, `check`, `prune`),
  started and finished at, status (`running`, `ok`, `failed`), snapshot
  id, files new and changed, bytes added, total bytes, error (one line,
  for people), timestamps. Kept 90 days.
- `server_settings` keys: `backup_time` (default 01:30), `backup_keep`
  (`{"daily":7,"weekly":4,"monthly":12}`), `backup_password` (encrypted).

## Phases

**P1, the engine, end to end without the page.** Image packages; the
`backup` service and queue, added to existing installs by `./tidebox
update` like the proxy and network before it (`compose_plan`); `./tidebox
backup disk`; `App\Services\Backup\Restic` (process wrapper, JSON parsing,
errors made readable), `BackupRunner` (dump, snapshot, forget, record the
run), the tables; commands `tidebox:backup-destination` (add a disk or SFTP
destination from the terminal), `tidebox:backup-run`, `tidebox:backup-check`;
the nightly schedule (run, then forget; prune and a 5 % data check on
Sundays). Done when a Docker install on Linux backs up to a second disk and
to an SFTP server every night, and a snapshot restored by hand with restic
holds the files and the dump.

**P2, Settings > Backups** as in the mockup: the state, destinations and
the three "Add" dialogs (disk ready or the command to run; SFTP with the key
and the fingerprint step; S3), schedule and retention, recovery key
(download at the first destination, show after the password), what is
inside, the last runs, "Back up now" with progress from the JSON status.
Italian and English texts, the other languages of the app. The Backup chip
and banner already in the app use the new state.

**P3, restore a whole server.** `./tidebox restore` on a new computer: the
installer's questions (folder, port), then the destination and the recovery
key, the list of snapshots, restic restore into the data folder in a
one-off container, the dump loaded, `APP_KEY` put back, Tidebox started and
checked with `tidebox:fsck`. Tried end to end in WSL, from a disk and from
SFTP. `docs/RESTORE.md` and the website guide rewritten around it.

**P4, recover files from a backup in the page.** Each snapshot also holds
`catalog/<user>.jsonl.gz` (one line per item: parent, name, size, modified,
blob; per account, written by the run). The page lists the snapshots, opens one as a folder tree for
the signed-in person (only their own files), and restores what they pick
into a new folder "Recovered on <date>", through the `backup` queue. Owner
first; other accounts later if it works well.

**P5, alerts.** With the e-mail feature of 0.6.0: a failed run, or no good
run for longer than `tidebox.backup.stale_after_hours`, sends one e-mail to
the owner (not one per night while it stays broken). Done: `tidebox:alerts`,
Settings > E-mail and alerts, `docs/email.md`.

## Not in 0.6.0

Backing up to another Tidebox; more than one schedule; per-account backup
choices; changing the recovery key (`restic key add` makes it possible
later); Windows hosts.

## Risks

- Memory on large libraries: restic keeps the repository index in memory.
  Measure a run on 500 GB before release; raise the limit or set
  `--pack-size` if needed.
- Disk file systems: restic's local backend needs a disk that accepts
  renames and normal file names; exFAT and NTFS (ntfs-3g) disks are tried in
  P1 and the helper warns about FAT32 (4 GB file limit).
- First run time: a first snapshot of hundreds of GB takes hours, longer
  than one night. The run continues past the window; the page shows it as
  running, not failed.
- Bare metal (no `backup` service): the worker takes the `backup` queue too
  (`TIDEBOX_QUEUES=default,thumbs,backup`), and a host that keeps its own
  restic job can leave the feature off.
