# Importing files and photos

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names and the backup dump names
> (`cloudspace-db-*.dump`). Settings are read from `TIDEBOX_*` first and from the
> old `CLOUDSPACE_*` names as a fallback; the old `cloudspace:*` artisan commands
> still work as hidden aliases.

| What you have | How to bring it in |
| --- | --- |
| Archives downloaded from Google, iCloud or another service | Settings > Import, in the browser: [In the browser](#in-the-browser-settings--import) |
| The same archives on a disk of the server, or hundreds of GB of them | One command that reads them where they are: [On the server](#on-the-server) |
| A folder on the server: an old disk, the files of another program | [A folder of the server](#a-folder-of-the-server) |

No file that is in Tidebox already is changed, none is stored twice, and the
originals stay where they are, unless you ask otherwise.

## Archives of another service

A ZIP is imported as it is, without unpacking it first: in the browser, for
everybody, or with a command, for archives that are on a disk of the server.

### Getting the archives

| From | How |
| --- | --- |
| Google | <https://takeout.google.com>: choose only Google Photos and Drive, format `.zip`, the largest size (50 GB). The archives are ready after hours or a few days, and the links work for about a week. |
| iCloud | <https://privacy.apple.com>, "Request a copy of your data": iCloud Photos and iCloud Drive, the largest size. It can take a few days. |
| Any other service | Download your folders as ZIP files. Folders, names and dates are kept; what a service knows about a photo beyond that is only read for the two above. |

- **Download every part** and keep the names they have: they tell which parts
  belong together, and that one is missing.
- **ZIP, not `.tgz`.** A `.tgz` would have to be read whole for each look at
  what is in it, so it is not taken.
- Keep the export, or the account there, until you have looked at the result.

### In the browser: Settings > Import

Every account has the page, and imports into its own space.

1. Say where the archives come from (Google, iCloud, another service), then
   add them: from the computer (button or drag and drop) or from the ZIP
   files that are in Tidebox already. They are uploaded to the folder
   "Import archives" at the top of the account. An upload goes on while you
   use the rest of Tidebox and resumes after a lost connection.
2. "Check the archives" reads what is inside and stores nothing. The page
   then shows photos, albums and other files, what is in Tidebox already,
   parts that seem to be missing, files that cannot be read, and the space
   needed next to the space there is.
3. Choose what to bring (albums, favourites and descriptions, photos of the
   archive) and whether the archives are deleted afterwards, which does not
   go through the trash. "Import" does not start when it does not fit.
4. The server does the rest and the page can be closed. "Stop" keeps what
   has come in; "Continue" goes on from there, also after the space ran out.
   At the end the page says what came in, which files did not and why, and
   which archives were deleted or kept.

One import at a time for each account; those of several accounts take turns.
The queue worker does the work in steps, and makes the thumbnails of what a
step stored before the next one. A check that was never started is forgotten
when another one begins. An import that nobody goes on with is closed after
30 days (`TIDEBOX_IMPORT_KEEP_DAYS`), and the lists of what the archives held
are dropped after the same time; that of the files that failed stays. Of
several stopped iCloud imports with very long lists, the oldest are closed
when a new one begins.

Uploaded archives take space until they are deleted, so an import needs about
twice their size. With little room, plain files can come one archive at a
time; a Google Photos export needs all its parts together, so there the
command on the server is the better way.

### On the server

For archives that are on a disk of the server, or too big to upload: they are
read where they are, and are neither changed nor deleted. Give the archives,
or the folder that has all of them, and with `--from` what made them.

```sh
cd ~/tidebox                      # or /opt/tidebox

# See what is inside; nothing is stored.
./tidebox import /mnt/disk/takeout-*.zip --from=google --dry-run

./tidebox import /mnt/disk/takeout-*.zip --from=google
./tidebox import /mnt/disk/icloud --from=icloud
./tidebox import ~/Downloads/Documents.zip
```

`./tidebox import help` shows the options people need most. The archives are
mounted read-only into a one-off container, which reads them as uid 1000: one
that other users may not read "cannot be read by this user" (`chmod o+r`
solves it). If the helper of an older install only takes a folder, run the
installer again on the same folder (it refreshes the helper and changes
nothing else), then `./tidebox update`.

Without Docker it is `php artisan tidebox:import-archives` with the same
arguments, as the user the application runs as (never root).
`tidebox:import` hands over to it when it is given a ZIP or `--from`, but
only knows the first five options.

First every archive's index is read, which takes seconds, and the command
says what is inside, what seems to be in the account already, the space
needed and which numbered parts seem to be missing. Then the files are
stored, with their folders and dates.

Ctrl+C stops it, and the same command goes on from there. When the terminal
is closed or the connection to the server is lost, an import with Docker
goes on by itself to the end; run the same command to see how it is going:
it says that another process is working on it, or what is there. Without
Docker it ends with the terminal, so use `tmux` or `screen`.

Thumbnails are not made during an import with a command: the nightly run
makes 5,000 a night. To have them all now, and the details of the photos:

```sh
docker compose run --rm --no-deps app php artisan tidebox:thumbs
docker compose run --rm --no-deps app php artisan tidebox:media-scan
```

| Option | Meaning |
| --- | --- |
| `--from=zip` | What made the archives: `google` (Takeout), `icloud` (privacy.apple.com) or `zip`, any other. Without it a ZIP is taken as `zip`, unless its name is one Google or Apple give: then the command stops and asks for it, because dates and albums would be lost. A *folder* always needs it, or it is imported as a folder, with the archives in it as files (only `tidebox:import-archives` always reads the ZIPs of a folder). |
| `--into=` | Target folder. By default `Imported/<archive name>` (`Imported/ZIP` for several), `Imported/Google` or `Imported/iCloud` (`Importati/…` on a server in Italian). |
| `--user=` | E-mail or id of the account (not needed with a single account). |
| `--dry-run` | Only say what is inside. |
| `--ignore-quota` | Do not apply the storage quota to this import. |
| `--with-hidden` | iCloud: also the photos that are hidden there. |
| `--skip-archived` | Google: without the photos of its archive. |
| `--skip-known-photos` | Any other ZIP: do not store photos and videos whose content the account already has (always so for Google and iCloud). |
| `--restart` | Forget an interrupted import of these archives instead of going on with it. |

What to expect:

- **Nothing that exists is changed.** The same content under the same name
  counts as already there; other content under a taken name is stored as
  `name (2).ext`. Running the import again stores only what is missing.
- **Photo libraries hold a photo more than once** (its year and each of its
  albums). With `google` and `icloud` a photo or video whose content the
  account already has is not stored again. Documents are never left out
  that way: a copy in another folder stays a copy.
- **An archive that is not whole is refused**, all of it: a download that
  was cut off, or an index that holds less than it says. The other archives
  go on, the command names the refused one at the end and exits with 1.
  Download it again and run the same command.
- **Every file is checked** against the size and checksum in the archive
  before it is stored. A damaged, encrypted or unsafe entry (`..` in its
  path) is listed and the rest goes on; the exit code is then 1
  ([what the words mean](#when-something-does-not-come-in)).
- `__MACOSX`, `.DS_Store`, `._*`, `Thumbs.db`, `desktop.ini` and links are
  left out.
- **It can be interrupted at any point**, also by a power cut: the same
  command goes on where it was. After a `kill -9` wait a minute, or answer
  yes when it asks whether to take over.
- **One import of an account is worked on at a time**, those started in the
  browser included: a second command says that it waits for its turn, and
  goes on by itself.
- A `.tgz` is not read: ask Google for ZIP files. An archive with more than
  500,000 entries is refused (`TIDEBOX_IMPORT_MAX_ENTRIES`), and one import
  takes 500 archives at most.

### When something does not come in

The page says it in a sentence, the command with a word:

| Word | What it means | What to do |
| --- | --- | --- |
| `incomplete` | The archive is cut off. | Download it again, run the same command. |
| `not_zip`, `tgz`, `split` | Not a ZIP, or one in several pieces (`.z01`). | Ask for the export as ordinary `.zip` files. |
| `too_many_entries` | More than 500,000 entries (`TIDEBOX_IMPORT_MAX_ENTRIES`). | Ask for smaller archives. |
| `missing`, `changed` | The archive is gone from Tidebox, or is not the one that was checked. | Run the import again with the right one: what came in already is not repeated. |
| `storage` | The archive, or the storage of Tidebox, cannot be reached: often a disk that is not mounted. | Connect it again and run the same command. |
| `unreadable` | A part of the archive cannot be read from the disk it is on. | Look at that disk, or download the archive again. |
| `damaged` | The content of a file does not match its checksum, or the index of the archive holds less than it says. | Download that archive again. |
| `encrypted`, `unsupported_method` | A file protected by a password, or compressed in a way that is not read. | Unpack it yourself and import it as a folder. |
| `unsafe_path`, `too_deep` | Its path leads out of the archive, or is too long. | As above, if the file is one you know. |
| `path_blocked`, `target_blocked` | A file has the name of a folder that is needed, or the other way round. | Rename it in Tidebox and run the import again. |
| `crashed` | The server was interrupted several times on this very file. | Look at the log; the rest came in. |
| `quota`, `server_full`, `disk_full` | No room left for the account, for Tidebox, or on the disk. | Make room and continue: nothing is lost. |

### Google Photos

> Written from public descriptions of the format and tried on simulated
> exports, **not yet on a real one**. Look at the counts of `--dry-run`
> first, and keep the archives until you have looked at the result.

Next to each photo Google puts a small `.json` file with what it knows about
it. Tidebox reads them all before it stores anything, and gives each photo
its own, also when the two are in different parts of the export or their
names were shortened.

| What | What becomes of it |
| --- | --- |
| Date | The one written inside the photo stays, unless there is none or Google's is more than a day away (somebody corrected it there, or it is a scan). |
| Place | The one inside the photo, else Google's. |
| Description, favourite | The description is kept with the photo (table `media_facts`) and shown in its details; a favourite gets the star. |
| Albums | An album in Tidebox with the same title. One that exists already gets the photos; two with the same title in the export become `Title` and `Title (2)`. |
| Folders | `Imported/Google/<Google Photos>/<year>/`, as in the export. A photo of an album that is in its year too is stored once, there. |
| Archive, locked folder | Imported like any other photo, or left out with `--skip-archived`. |
| Trash | Never imported. |
| Edited copies, the video of a live photo | Stored next to the photo, with its date and place where they have none of their own. |

- **Photos already in the account**, for example from the phone, are not
  stored again and keep their name and folder. They only gain what they did
  not have: album, star, description, place, and a date when the rule above
  says so. A star is never taken away.
- **Importing the same export again** stores nothing twice. It does bring
  back what you changed meanwhile: a star you removed, a photo you took out
  of an album, an album you renamed or deleted.
- **The photo files are not changed.** What came from Google is in the
  database, and goes along when the photo is copied. A copy for another
  account takes the date only.
- **Download all the parts** before importing. The command counts the
  information files whose photo is not there: a part may be missing. They
  are imported as ordinary files. With another part later, run the import
  again on all of them. Without the part that has their information, photos
  of the trash cannot be told from the others and are imported too.
- **In doubt a photo gets nothing.** When it is not clear which of two photos
  the information is about, it is imported as an ordinary file.
- A very large video may come as a file of its own next to the archives:
  upload it like any other.
- When "delete the archives" is asked for, an archive stays if not everything
  in it is in Tidebox: photos of the trash, archived ones that were left
  out, files that failed or whose information is in it. All of them stay
  when the export seems incomplete: a part is missing or broken, an
  information file is damaged, or there is information about photos that were
  not found. Albums, favourites and descriptions you chose not to bring do
  not keep an archive: they are gone with it.
- Two exports, also of two accounts, can be imported together: they are told
  apart by the date in the names of their archives, so do not rename those.
- Names of people, comments, shared links and the description of an album
  are not taken over.
- Thumbnails, places and camera details are made in the background, or at
  once with `tidebox:thumbs` and `tidebox:media-scan`.

### iCloud Photos

> Written from public descriptions of the format and tried on simulated
> exports, **not yet on a real one**. Look at the counts of `--dry-run`
> first, and keep the archives until you have looked at the result.

The copy of your data that Apple prepares has no information next to the
photos. It has lists (`.csv` files): `Photo Details.csv`, one or more for
each part, with the date, the favourites, the hidden and the deleted photos,
and one for each album with the names of its photos. Tidebox reads them all
before it stores anything.

| What | What becomes of it |
| --- | --- |
| Date | The one written inside the photo stays, unless there is none or the one in the list is more than a day away. The date of the files in the archive is that of the export, so it is not used when the list has one. |
| Favourite | It gets the star. |
| Albums | An album in Tidebox with the same name. The same album in several parts is one album. |
| Folders | `Imported/iCloud/iCloud Photos/<year>/`. The folders of the parts are not kept. Photos without a date in the lists are next to the years, or in the folder they have in the export when no list is next to them. |
| Hidden photos | **Left out**, unless you ask for them on the page or with `--with-hidden`: Tidebox has no hidden photos, they would be among the others. A photo that may be a hidden one, because it has the same name or the list is not clear about it, is treated as hidden, and counted. |
| Deleted photos | Those that are in the folder of the deleted ones, or that a list says were deleted, are never imported. |
| The video of a live photo, `_Original` and other copies | Stored next to the photo, with its date where they have none. Hidden or deleted with it. When the photo is in another part of the export they are only hidden with it. |
| Memories | Not taken over: they are selections iCloud makes by itself. Their photos come in with the others, their lists do not: they go with the archives when those are deleted. |
| Shared albums | They come as a ZIP inside the export, stored as it is. Import that one afterwards as a ZIP. |
| iCloud Drive | The folders as they are. |

- **Photos are found by their names**, which is all the lists give, and names
  repeat: a phone begins again at `IMG_0001`. A list is about the photos next
  to it, in its own part of the export. When a name can still mean two
  different photos, each gets only what is the same for both, and an album
  gets neither. The page and the command say how many photos have no date in
  the lists, and how many of the albums were not recognised.
- **A list that was not made full use of is kept** as an ordinary file: one
  with photos that are not there, with something that cannot be read or that
  Tidebox does not know, or with a name that is not clear.
- **Do not rename the archives, and download all of them.** The lists can be
  in another part than the photos. When a list with details cannot be read
  the page says so: hidden and deleted photos cannot be told from the others
  then, and are imported like them.
- Photos already in the account only gain what they did not have, importing
  the same export again stores nothing twice, and the archives are deleted
  under the same conditions, as with Google Photos above.

## A folder of the server

`php artisan tidebox:import` brings a directory of the server into an
account. It keeps every file's modification time, records its SHA-256,
creates the folders, and can be run again as often as needed: files that
are already there are skipped.

Run it as the user the application runs as (never as root), outside the
backup window (01:00-02:30). With the Docker install, use `./tidebox import`
instead (see [With the Docker install](#with-the-docker-install)).

### Typical migration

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

### With the Docker install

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
- To check a copy, run the same command again with `--dry-run --checksum`:
  every file has to be under "Already imported", with no new files and no
  conflicts. (The manifests above need `deploy/manifest-fs.sh` of the
  repository, bash and PHP with intl on the server.)
- The folder cannot be Tidebox's own, and when Tidebox is somewhere inside
  it, `--exclude` has to leave it out.

Installed before this command existed? Its helper does not have it; the
same thing by hand, from the install folder:

```sh
docker compose run --rm --no-deps -v /mnt/old-disk/Photos:/import:ro \
    app php artisan tidebox:import /import --into=/Photos
```

### Options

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

### What happens to odd entries

- Symbolic links, sockets, pipes and devices are skipped (and logged).
- Names are stored in Unicode NFC. Invalid UTF-8 bytes, control characters
  and backslashes become `_`; the log lists every changed name with its
  original bytes.
- Two source names that become the same name (e.g. `café` written in NFD
  and in NFC) are a conflict: only `--on-conflict=rename` keeps both.
- A file where Tidebox has a folder of that name (or the other way
  round) is a clash and is not imported.

### Move mode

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

### Interrupting and logs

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
