# Importing an existing tree (Seafile export, old disks)

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names, the backup dump names
> (`cloudspace-db-*.dump`) and the Android package `app.cloudspace`. Settings are
> read from `TIDEBOX_*` first and from the old `CLOUDSPACE_*` names as a fallback;
> the old `cloudspace:*` artisan commands still work as hidden aliases.

`php artisan tidebox:import` brings a directory of the server into an
account. It keeps every file's modification time, records its SHA-256,
creates the folders, and can be run again as often as needed: files that
are already there are skipped.

Run it as the user the application runs as (never as root), outside the
backup window (01:00-02:30). With the Docker install, use `./tidebox import`
instead (see [With the Docker install](#with-the-docker-install)).

## Typical migration

```sh
# 1. See what would happen: totals, conflicts, renamed names, the largest
#    folder, names Windows cannot show. Nothing is written.
php artisan tidebox:import /mnt/export --into=/Seafile --dry-run

# 2. Record the source as it is (before a move removes it).
deploy/manifest-fs.sh /mnt/export > "$HOME/source.manifest"

# 3. Import. Copy mode leaves the source untouched.
php artisan tidebox:import /mnt/export --into=/Seafile

# 4. Compare: no output from diff means every file arrived intact.
php artisan tidebox:manifest --path=/Seafile --out="$HOME/imported.manifest"
diff "$HOME/source.manifest" "$HOME/imported.manifest"
```

Add `--sha256` to both manifest commands to compare the contents too
(reads every file).

## With the Docker install

The app container sees only `<data>/storage`, not the other folders of the
server. `./tidebox import` (in the install folder) mounts the folder you
name into a one-off container at `/import` and runs `tidebox:import` there;
every option after the folder is passed on:

```sh
cd ~/tidebox                      # or /opt/tidebox
./tidebox import /mnt/old-disk/Photos --into=/Photos --dry-run
./tidebox import /mnt/old-disk/Photos --into=/Photos
```

- The folder is mounted **read-only**, so a copy can never touch it.
  `--mode=move` mounts it read-write, because the sources are removed.
- Inside the container the import runs as uid 1000: the files must be
  readable by it (and, for a move, the folders writable). Files it cannot
  read are reported as errors and skipped; check them with
  `ls -ln` and fix them with `chmod -R a+rX /the/folder` (or `chown` for a
  move).
- A move copies each file into `<data>/storage` and then removes the
  source (hard links cannot cross into the container's storage), so it
  needs free space for the largest batch, not for the whole tree.
- The log is `<data>/storage/logs/import-<time>.log`.
- For the check of the typical migration, the source manifest is made on
  the server as shown there; the imported side comes from the container:
  `docker compose run --rm --no-deps -T app php artisan tidebox:manifest --path=/Photos > imported.manifest`.

Installed before this command existed? Its helper does not have it; the
same thing by hand, from the install folder:

```sh
docker compose run --rm --no-deps -v /mnt/old-disk/Photos:/import:ro \
    app php artisan tidebox:import /import --into=/Photos
```

## Options

| Option | Meaning |
| --- | --- |
| `--user=` | E-mail or id of the account (not needed with a single account). |
| `--into=/` | Target folder; missing folders are created. |
| `--mode=copy` | `copy` leaves the source as it is; `move` removes each source file once its row is committed. |
| `--on-conflict=skip` | A *different* file with the same name exists: `skip` it, `replace` it (the old content becomes a version) or `rename` the new one to `name (2).ext`. |
| `--exclude=PATTERN` | Leave out more entries (repeatable). A pattern with `/` is matched against the path inside the source. `.DS_Store`, `Thumbs.db`, `desktop.ini` and `._*` are always left out. |
| `--checksum` | Decide "already imported" by SHA-256 instead of size and modification time (reads every candidate). |
| `--prune-empty-dirs` | With `--mode=move`: remove source directories that end up empty. |
| `--ignore-quota` | Do not apply the storage quota to this import. |
| `--dry-run` | Only report. |

## What happens to odd entries

- Symbolic links, sockets, pipes and devices are skipped (and logged).
- Names are stored in Unicode NFC. Invalid UTF-8 bytes, control characters
  and backslashes become `_`; the log lists every changed name with its
  original bytes.
- Two source names that become the same name (e.g. `café` written in NFD
  and in NFC) are a conflict: only `--on-conflict=rename` keeps both.
- A file where Tidebox has a folder of that name (or the other way
  round) is a clash and is not imported.

## Move mode

A file is only removed from the source after its row is committed: it is
read once for its checksum, hard-linked into the blob store (on the same
filesystem nothing is copied), up to 200 rows are committed together, and
only then are those sources unlinked. If anything fails before the commit,
the sources stay. If the run is killed after a commit, the next run
recognises the files as already imported and removes them then. Before a
move starts, the command also writes a manifest of what it is about to
move next to its log (`storage/logs/import-<time>-source.manifest`).

Hard links need the importing user to own the source files; otherwise the
file is copied (and still removed only after the commit).

## Interrupting and logs

Ctrl+C (or SIGTERM) finishes the current file and batch and stops; run the
same command again to continue. Every event is written to
`storage/logs/import-<time>.log`; warnings and errors are printed too. The
exit code is 1 when anything failed or the run was interrupted.

Thumbnails are not made during the import; the nightly `tidebox:thumbs`
run makes them (or run `php artisan tidebox:thumbs` by hand).

## Restoring a single file from an old database dump

Restore the dump into a scratch database, point a checkout at it, and run

```sh
php artisan tidebox:manifest --path=/Some/Folder --blob-paths
```

The last column is the blob that held each file at that time; fetch that
blob from the blob backup and upload it again.
