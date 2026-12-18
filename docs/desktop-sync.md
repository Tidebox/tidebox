# Desktop sync with rclone

Tidebox has no desktop sync client of its own. A computer keeps a folder
in sync with [rclone](https://rclone.org) over the WebDAV endpoint
(`/dav`), started every few minutes by the system scheduler. This page is
the tested recipe for Windows, with short notes for Linux and macOS.

Everything here was checked with rclone 1.76.1 against a scratch Tidebox
instance (results at the end). Read "Limits" before you rely on it.

## Pick a mode

| Mode | What it does | Good for | Watch out |
| --- | --- | --- | --- |
| **Two-way sync** (`rclone bisync`, recommended) | A local folder and a Tidebox folder end up the same; changes on either side travel, deletions too | The folder you work in every day, also offline | Not a real-time client: changes travel at the next run; first run needs `--resync`; conflicts become two files |
| **One-way sync** (`rclone sync`) | Tidebox becomes a copy of the local folder | Backup of a folder only edited on this PC | Edits made in the web app are **overwritten** at the next run, files added there are **deleted** |
| **Mount** (`rclone mount` with VFS cache) | A drive letter that shows every file on the server, downloaded when opened | Browsing a large tree without copying it | Needs WinFsp and a running rclone; nothing works offline; an Office-style save replaces the file (old one in the trash, no version) |
| **File Explorer** (Map network drive) | Windows' own WebDAV client | Quick access, small files | Opening or downloading files over 50 MB fails unless the limit is raised; https only; slow; no offline |

Two-way sync is the closest to a classic sync client and the recommended
mode. The rest of this page sets it up.

## Before you start

- **The server address** is `https://<your-host>/dav` (Settings >
  Connections shows it). Use https: rclone works over http, but
  the app password would travel in clear text.
- **An app password**: Settings > Connections > App passwords,
  one per computer (e.g. "Work PC"), so it can be revoked alone. The
  account password is never accepted over WebDAV. The username is the
  account's e-mail address.
- **Server runtime**: large files need the production runtime (nginx +
  php-fpm, or the Docker image), which streams WebDAV uploads to disk.
  `php artisan serve` (PHP's built-in web server) receives the **whole
  body of every upload into memory** before Tidebox sees it, and slowly:
  on such an instance keep files well under the machine's free RAM, for
  example with `--max-size 1G` on the rclone commands below.

## 1. Install rclone (Windows)

```powershell
winget install --id Rclone.Rclone -e
```

winget puts `rclone.exe` on the PATH through
`%LOCALAPPDATA%\Microsoft\WinGet\Links\rclone.exe` (open a new terminal
after installing). The scheduled task below uses that full path.

## 2. Create the remote

Run `rclone config` and answer:

| Question | Answer |
| --- | --- |
| `n` (new remote), name | `tidebox` |
| Storage | `webdav` |
| url | `https://<your-host>/dav` |
| vendor | `owncloud` |
| user | the account's e-mail address |
| password | `y`, then paste the app password (typed twice, not shown) |
| bearer_token | leave empty |
| Edit advanced config | `n` |

`rclone config` stores the password obscured in
`%APPDATA%\rclone\rclone.conf`. Obscured is **not** encrypted: anyone who
can read that file can recover the app password, so it stays in your
user profile and the app password is revoked from Tidebox if the PC is
lost. Do not put the password on a command line (it ends up in the shell
history); if you script the setup, obscure it first with
`rclone obscure -`, which reads it from standard input.

**Vendor `owncloud`, not `other` and not `nextcloud`:**

- `owncloud` sends the file's modification time with every upload
  (`X-OC-Mtime`), and Tidebox confirms it (`X-OC-MTime: accepted`). rclone
  then compares files by size **and** modification time.
- `other` cannot set modification times: rclone compares by size only,
  so an edit that keeps the size of a file (a changed digit, a fixed
  typo) is silently **not** synced. Tested: it happens.
- `nextcloud` switches large uploads to a chunked-upload API that Tidebox
  does not implement.

Check the remote:

```powershell
rclone about tidebox:          # used and free space (the quota, if any)
rclone lsd tidebox:            # top-level folders
```

## 3. Two-way sync with bisync

The example keeps `C:\Users\<you>\Tidebox\Work` in sync with the Tidebox
folder `Work`.

### Filters (required)

Office, LibreOffice, macOS and Windows write lock and metadata files next
to your documents. Tidebox keeps those names out of the file tree on
purpose (`~$*`, `.~lock.*#`, `._*`, `.DS_Store`; see
`App\Dav\TempFilePlugin`), so without a filter bisync sees them
"vanish" from the server after one run and **deletes the local copy**,
including the owner file of a document that is open in Word. Create
`%APPDATA%\rclone\tidebox-filters.txt`:

```text
# Office, LibreOffice, macOS and Windows litter: never synced
- ~$*
- .~lock.*#
- ~*.tmp
- ._*
- .DS_Store
- Thumbs.db
- desktop.ini
```

Changing this file later requires another `--resync` run (bisync refuses
to run and says so).

### First run: `--resync`

```powershell
rclone mkdir tidebox:Work
rclone bisync "C:\Users\<you>\Tidebox\Work" tidebox:Work `
  --filters-file "$env:APPDATA\rclone\tidebox-filters.txt" `
  --create-empty-src-dirs --resync --resync-mode newer -v
```

**Read this before you run it.** `--resync` does not know the history of
either side: it copies whatever is missing on one side to the other and,
for a file that exists on both sides with different content, keeps the
newer one (`--resync-mode newer`; the default would keep the local one).
**Nothing is deleted**, so files you had deleted on one side come back.
Start from an empty Tidebox folder or an empty local folder when you can,
and run it again only when bisync asks for it (after a filters change, or
when it reports that it must resync).

### Every run

```powershell
rclone bisync "C:\Users\<you>\Tidebox\Work" tidebox:Work `
  --filters-file "$env:APPDATA\rclone\tidebox-filters.txt" `
  --create-empty-src-dirs --compare size,modtime `
  --conflict-resolve newer --conflict-loser num `
  --resilient --recover --max-lock 2m `
  --max-delete 25 --low-level-retries 3 `
  --log-file "$env:LOCALAPPDATA\rclone\tidebox-bisync.log" `
  --log-file-max-size 5M --log-file-max-backups 3 -v
```

What the flags do:

- `--compare size,modtime`: Tidebox reports no checksum rclone can use,
  so files are compared by size and modification time (to the second).
- `--conflict-resolve newer --conflict-loser num`: a file changed on both
  sides between two runs keeps the newer version under its name; the
  other becomes `name.conflict1` on both sides. Nothing is lost; look for
  `.conflict` files from time to time.
- `--resilient --recover --max-lock 2m`: a run interrupted by a shutdown,
  sleep or lost network is picked up by the next one without a
  `--resync` (the lock of a killed run expires after 2 minutes).
- `--max-delete 25`: a run that would delete more than 25 % of the files
  on either side stops instead ("Safety abort: too many deletes"). If you
  really deleted that much, run the command once by hand with `--force`.
- `--low-level-retries 3`: a file locked on the server (an Office
  document open on another device answers `423 Locked`) is skipped for
  this run after a few retries instead of holding the run for minutes; it
  travels once the lock is gone.

What happens to your files:

- A file deleted on the PC goes to the Tidebox **trash** (restore it
  from the web app). A file deleted in Tidebox is deleted on the PC
  (no recycle bin: rclone deletes it for good).
- A rename travels as a delete plus a new file: on Tidebox the old name is
  in the trash and the new one has no versions or share links of the old.
- An edit uploaded over an existing file keeps its id, star and links in
  Tidebox; the previous content becomes a version (Settings > Storage).

### Run it every 10 minutes (Task Scheduler)

Save the "every run" command, with the paths filled in, as
`%APPDATA%\rclone\tidebox-sync.cmd`, using the full path of rclone and
`--no-console` so no window flashes:

```bat
@echo off
"%LOCALAPPDATA%\Microsoft\WinGet\Links\rclone.exe" bisync "%USERPROFILE%\Tidebox\Work" tidebox:Work ^
  --filters-file "%APPDATA%\rclone\tidebox-filters.txt" ^
  --create-empty-src-dirs --compare size,modtime ^
  --conflict-resolve newer --conflict-loser num ^
  --resilient --recover --max-lock 2m ^
  --max-delete 25 --low-level-retries 3 ^
  --log-file "%LOCALAPPDATA%\rclone\tidebox-bisync.log" ^
  --log-file-max-size 5M --log-file-max-backups 3 -v --no-console
```

Then register the task from PowerShell (as yourself, not as
administrator):

```powershell
$action  = New-ScheduledTaskAction -Execute "$env:APPDATA\rclone\tidebox-sync.cmd"
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) `
  -RepetitionInterval (New-TimeSpan -Minutes 10)
$logon   = New-ScheduledTaskTrigger -AtLogOn -User $env:USERNAME
$set     = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew `
  -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
  -ExecutionTimeLimit (New-TimeSpan -Hours 2)
Register-ScheduledTask -TaskName "Tidebox sync" -Action $action `
  -Trigger $trigger, $logon -Settings $set
```

`-MultipleInstances IgnoreNew` keeps a slow run (a large upload) from
overlapping the next one. Remove the task with
`Unregister-ScheduledTask -TaskName "Tidebox sync"`.

### Check that it works

1. `Get-Content "$env:LOCALAPPDATA\rclone\tidebox-bisync.log" -Tail 20`:
   every run ends with `Bisync successful`. `ERROR` lines name the file
   and the reason; `Safety abort` means `--max-delete` stopped a run.
2. Edit a file on the PC: within 10 minutes the web app shows the new
   content and its modification time.
3. Edit a text file in the web editor: within 10 minutes the PC has it.
4. Delete a test file on the PC: it appears in the Tidebox trash.
5. Now and then compare the two sides without changing anything:

   ```powershell
   rclone check "C:\Users\<you>\Tidebox\Work" tidebox:Work `
     --filters-file "$env:APPDATA\rclone\tidebox-filters.txt"
   ```

   `0 differences found` is the goal; "hashes could not be checked" is
   expected (see Limits). For a byte-by-byte comparison add `--download`
   (downloads everything: slow).

## Alternatives

### One-way sync (PC to Tidebox)

For a folder that is only ever edited on this PC: the same scheduled
task with

```text
rclone sync "%USERPROFILE%\Tidebox\Work" tidebox:Work --filters-file ... --max-delete 50 --log-file ... --no-console
```

No `--resync`, no conflicts, no state to recover. Files removed from the
local folder go to the Tidebox trash. Anything changed in the web app is
replaced at the next run.

### Mount with the VFS cache

```powershell
winget install --id WinFsp.WinFsp -e      # needs administrator rights once
rclone mount tidebox: T: --vfs-cache-mode full --vfs-cache-max-size 20G `
  --dir-cache-time 1m --no-console --log-file "$env:LOCALAPPDATA\rclone\tidebox-mount.log"
```

`T:` shows the whole account; opened files are downloaded into the cache,
writes are uploaded in the background a few seconds after the file is
closed. It only works while rclone runs and the server is reachable.

Tested: listing, odd names, reading, writing, editing, renaming, moving
and deleting all reach the server, with modification times kept. One
difference from the other clients: when a program saves by writing a
temporary file and renaming it over the document (Office does), rclone
deletes the old file and uploads a new one, so in Tidebox the document
gets a new identity: the old one is in the trash, there is no version,
and share links of the old one stop working. Two names that differ only
in letter case show up twice on the drive; Windows opens only one of
them.

### File Explorer

Settings > Connections explains it: Map network drive with the
server address and an app password. It is a remote drive, not a sync.

- Windows sends the password only over https (`BasicAuthLevel` 1, the
  default); over http the drive keeps asking for the password.
- Opening or copying **from** the drive a file over 50 MB fails ("the
  file size exceeds the limit allowed") until `FileSizeLimitInBytes` is
  raised (the command is on the Connections page). Uploads of larger
  files work.
- When it maps the drive, Windows asks the root of the host (`OPTIONS /`,
  `PROPFIND /`); Tidebox answers that probe, which is why `/` must not be
  behind a sign-in page.
- Tested: listing, odd names, reading, upload, overwrite, rename, move,
  copy, delete of files and folders, modification times kept on upload.
  A name with a character Windows forbids (`? : *`, created elsewhere) is
  listed as is but cannot be opened, and it makes PowerShell's
  `Get-ChildItem` stop with "illegal characters in path": rename it in
  the web app.

## Linux and macOS

The same remote and filters work (`rclone config` writes
`~/.config/rclone/rclone.conf`; use `~/.config/rclone/tidebox-filters.txt`;
drop `--no-console`).

- **Linux**: a systemd user service plus timer
  (`~/.config/systemd/user/tidebox-sync.service` with
  `ExecStart=/usr/bin/rclone bisync ...` and `Type=oneshot`;
  `tidebox-sync.timer` with `OnBootSec=2min` and `OnUnitActiveSec=10min`;
  `systemctl --user enable --now tidebox-sync.timer`). `rclone mount`
  needs FUSE (`fuse3`).
- **macOS**: a LaunchAgent with `StartInterval` 600 running the same
  command. macOS stores names decomposed (NFD) and Tidebox composed (NFC);
  rclone normalises names when it compares, so `café.txt` does not travel
  twice. Keep the `._*` and `.DS_Store` filters.

## Limits

- **No checksums.** Tidebox keeps a SHA-256 of every file but reports no
  checksum in a form rclone reads, so sync decisions use size and
  modification time. A file whose content changed while both stayed the
  same (rare: some tools restore the old time on purpose) is not seen.
- **Modification times** are kept to the second. Folder times are not
  kept (they show when the folder was created on the server).
- **Not real time**: changes travel at the next run, and a conflict is
  only detected there.
- **Names Windows cannot hold**: a name created in the web app with
  `\ : * ? " < > |` or a trailing dot or space is stored on the PC with
  look-alike characters (`what？.txt`) and maps back to the original when
  it is uploaded. Two names that differ only in letter case (`A.txt` and
  `a.txt`, allowed on the server) cannot both exist in a Windows folder:
  avoid them in a synced folder.
- **Locked documents**: a document locked by Office or LibreOffice on
  another device (WebDAV lock, ends by itself within 30 minutes of a crash)
  is answered `423 Locked`; that file waits for a later run.
- **Quota**: when the account is full an upload answers
  `507 Insufficient Storage` ("Storage quota exceeded. Nothing was
  stored."); nothing partial is left on the server.
- **Temporary names**: the lock and metadata files in the filter list are
  kept out of the tree by the server and deleted a day after their last
  write.

## Test record

Scratch instance (sqlite, `php artisan serve` on Windows 11), rclone
1.76.1 on the same PC, 2026-12-18.

| Check | Result |
| --- | --- |
| `rclone copy` of a tree with accents, emoji, spaces, `#`, `%`, `+`, `&`, `'`, brackets, `;`, `,`, `~`, a 164-character name, a decomposed (NFD) name, empty file, 30 MB file | pass; `rclone check` 0 differences |
| Modification times after upload (`rclone lsl` both sides) | equal to the second |
| Second `rclone sync` of the same tree | 0 transfers |
| 3,000 files in 20 folders: copy / check / no-op sync | 3 min 52 s (single-threaded PHP server) / 0.8 s / 0.9 s, 0 differences |
| Same-size edit, vendor `owncloud` | synced |
| Same-size edit, vendor `other` | **not synced** (why the vendor matters) |
| Rename (`moveto`), folder move, server-side copy, delete (lands in trash), `touch` | pass |
| Upload with `Transfer-Encoding: chunked` (sha256 compared after download) | pass |
| GET with `Range` | 206, correct `Content-Range` |
| PROPPATCH `Win32LastModifiedTime` | 207, time applied |
| Quota exceeded | 507, clear message, nothing left behind |
| Name with `? : *` created on the server, downloaded to Windows | stored as `？ ： ＊` look-alikes |
| bisync: first run without `--resync` | refused, as expected |
| bisync: local edit, edit on the server, local delete (trash), server delete, local rename, server rename (MOVE) | all travelled |
| bisync: edit on both sides | newer kept, older as `.conflict1` on both sides |
| bisync: 10 of 15 files deleted locally | "Safety abort: too many deletes", nothing deleted |
| bisync: file locked on the server | 423; skipped while locked (minutes of retries without `--low-level-retries`), synced after UNLOCK |
| bisync: run killed mid-way | next run after the 2-minute lock expiry recovers by itself |
| bisync without filters, Office owner/lock files | **deleted locally** on the second run (why the filters are required) |
| bisync with filters | lock files stay local, never uploaded |
| Upload of a 600 MB file to `php artisan serve` | ~3-5 MB/s, the PHP server process grows with the body (production runtime streams instead) |
| `rclone mount` (WinFsp 2.2, `--vfs-cache-mode full`): list, read (sha256 equal), write, edit, rename, mkdir, move, delete | pass, times kept |
| `rclone mount`: Office-style save (temp file renamed over the document) | new file, old one in the trash, no version (rclone deletes the target first; a plain WebDAV MOVE with `Overwrite: T` keeps the identity and makes a version) |
| File Explorer / `net use` (Windows 11, Basic over http allowed only for the test): list, read, upload 3/30/60 MB, overwrite, rename, mkdir, move, copy, delete file and folder | pass; upload times kept |
| File Explorer: download of a 60 MB file stored on the server | refused by Windows (50 MB `FileSizeLimitInBytes`) |
| File Explorer: root probe | `/` is asked when mapping, answered |
| File over 4 GB, litmus | not run (the PHP built-in server on Windows is too slow for 4 GB; litmus not available) |
