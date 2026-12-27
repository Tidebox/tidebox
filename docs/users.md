# Accounts, roles and sharing

A Tidebox server can hold several accounts: a family or a small team on
one machine. Each account has its own files, photos, trash, devices and
settings. One or more admins run the server; the others are members.

This guide is for whoever runs the server. Everything below is done in
the browser under **Settings > Users**, unless it says shell. The shell
commands are written for a bare-metal install
(`sudo -u cloudspace php /opt/cloudspace/artisan ...`, see
[operations.md](operations.md)); with the Docker install run them in the
install folder as
`docker compose run --rm --no-deps app php artisan ...`.

## Roles

| Role | What it is |
| --- | --- |
| admin | runs the server: Settings > Users, backups, the space given to Tidebox, the server-wide settings (list at the end) |
| member | an ordinary account: its own files, photos, shares and settings |

- The first account is always an admin: the one made by `/setup` after the
  installer, or the first one made with `tidebox:user`.
- On a server upgraded from a version without roles, the oldest account
  became the admin when the database was migrated.
- An admin changes the role of any account on the Users page (or with
  `tidebox:user <email> --admin` / `--no-admin`).

**The last-admin rule.** The server always keeps at least one *active*
admin: one that is neither disabled nor being deleted. Tidebox refuses to
make the last active admin a member or to disable it, and deleting needs
a disabled account, so the last active admin cannot be deleted either. An
admin can never disable or delete their own account. To hand the server
over, make the new person an admin first, then change your own role.

The Users page, and every action there that changes an account or makes
a link (revoking an invite excepted), asks for the admin's password again
when it was not confirmed recently.

## Inviting people

There is no sign-up form. An admin makes a link and passes it on by hand (a
message, a chat, a piece of paper), or, with a mailbox connected under
Settings > E-mail and alerts ([email.md](email.md)), ticks *Send the link by
e-mail*. The link is shown on the page either way, and the page says whether
the e-mail went out.

**Invite links** (*Invite someone*):

- optional e-mail address and name, the role (member or admin) and an
  optional personal quota. When the e-mail is filled in, the account gets
  that address; otherwise the person types their own. An address already
  used by another account is refused (addresses are compared ignoring
  case);
- the link is `/invite/<token>`, valid for **7 days**, and works once:
  it creates the account, signs the person in and opens the welcome
  wizard;
- the link is shown once. Only a hash of it is stored, so a lost link
  cannot be shown again: *Make a new link* replaces it (the old one stops
  working, the 7 days start again). An unused invite can be revoked;
- an admin invite carries the rights of the admin who made it: it stops
  working when that admin is made a member or disabled (their open
  invites are revoked then).

**Password reset links** (on an account's row):

- for someone who forgot their password. The link is `/reset/<token>`,
  valid for **24 hours**, used once; a new link voids the previous one;
- a changed password or address, however it was changed, voids the links
  not used yet;
- setting the new password signs the account out of every browser.
  Paired phones and WebDAV app passwords keep working, unless the admin
  ticks *Also sign out phones and apps* when making the link (for a lost
  or stolen device): then they are removed at once;
- disabled accounts get no reset link, and disabling an account revokes
  its open ones.

Links that expired or were used more than 30 days ago are deleted every
night (`tidebox:prune-account-links`, 04:45). Until then an expired invite
stays in the list, where you can make a new link or revoke it.

**"Forgot your password?"** on the sign-in page is closed until an admin
switches it on in Settings > E-mail and alerts, which needs a connected
mailbox. It sends the person a link of the same kind, valid for **one hour**
([email.md](email.md#forgot-password)). It does not replace a link an admin
made.

**Sign-up stays closed.** `TIDEBOX_REGISTRATION=true` would open a public
sign-up page where anyone who reaches the server creates a member account
without a personal quota. It defaults to `false`, and `tidebox:doctor` fails
while it is open. Invites replace it.

## Storage quota

Two limits, both optional. A write (upload, save, copy, new version) is
refused when it would exceed either.

| Limit | Applies to | Set where |
| --- | --- | --- |
| Space for Tidebox (the allocation) | every account together | Settings > Storage (admins), over `TIDEBOX_STORAGE_QUOTA` in `.env` |
| Personal quota | one account | Users page, the invite, or `tidebox:user <email> --quota=<GB>` |

- What counts: current files, older versions and the trash. Files someone
  adds to a folder shared with them count against the folder's owner (see
  below).
- The allocation is chosen in whole GB (1 GB = 1024³ bytes). It cannot be
  set below what all accounts store together, nor so high that the disk
  would keep less than 10 GB free. Once saved in Settings > Storage (at
  least 1 GB) it wins over `TIDEBOX_STORAGE_QUOTA`.
  `TIDEBOX_STORAGE_QUOTA=0` means no allocation, but only while nothing
  has been saved in Settings > Storage. The Docker
  installer writes `TIDEBOX_STORAGE_QUOTA=0`; without the variable the
  default is 10 GB.
- A personal quota can be lower than what the account already stores:
  nothing is deleted, new writes are refused until the account frees
  space. `--quota=0` or `--quota=none` removes it.
- Whatever the quotas, writes stop when the disk would drop below
  `TIDEBOX_MIN_FREE_DISK_BYTES` (2 GB by default).

Each account sees one figure, its **effective limit**: the smaller of its
personal quota and what the allocation leaves it (its own usage plus the
part of the allocation nobody uses yet). It moves as the other accounts
fill the shared space.

**Example.** Allocation 500 GB. Anna (admin, no personal quota) stores
200 GB, Ben (personal quota 100 GB) stores 40 GB, Carla (no personal
quota) stores 10 GB. Together 250 GB, so 250 GB of the allocation is free.

| Account | Personal quota | Allocation leaves | Effective limit | Can still add |
| --- | --- | --- | --- | --- |
| Anna | none | 200 + 250 = 450 GB | 450 GB | 250 GB |
| Ben | 100 GB | 40 + 250 = 290 GB | 100 GB | 60 GB |
| Carla | none | 10 + 250 = 260 GB | 260 GB | 250 GB |

If Anna then uploads 240 GB, 10 GB of the allocation is left: Ben and
Carla can each add at most 10 GB more, whatever their personal quota. A
write refused by the allocation says that Tidebox's space on this server
is full; one refused by the personal quota says the storage quota is
exceeded.

Personal quotas may add up to more than the allocation (five accounts of
200 GB on a 500 GB allocation): the allocation still holds, and whoever
writes first uses the shared space. Without an allocation (`0`) only the
personal quotas and the free-disk floor apply, so an account without a
personal quota can fill the disk.

## Disabling and deleting

Disabling is the reversible step; deleting is final and only possible on
a disabled account.

| | Disabled | Deleted |
| --- | --- | --- |
| Sign-in | refused (password, passkey, quick sign-in); open browser sessions are signed out (at the latest on their next request) | the account is gone |
| Files, versions, trash, photos, albums | kept, untouched; they still count against the allocation | deleted, the space is freed |
| Public links | answer 404 until the account is enabled again | deleted |
| People sharing | its shares, given and received, are inactive but kept | removed, given and received |
| Paired phones | kept; the mobile API answers `403 account_disabled` | removed |
| WebDAV app passwords | kept, refused | removed |
| Open invites it made, its open reset links | revoked | (already revoked) |
| Undo | *Enable* restores everything as it was | none: only a backup has the data |

**Deleting** asks the admin to type the account's e-mail address. The
work is queued (the `default` queue: a queue worker must run) and the
account shows as *Deletion in progress* until it is done. It deletes the
account's files, versions, trash, public links, albums, devices, app
passwords, open uploads and ML data, removes every people share it gave
or received, then the account's own folders in the blob store (only what
no other row still uses). If the job fails the account goes back to
"disabled" and the deletion can be asked again.

What is not deleted: files the account added to folders other people
shared with it (they belong to those owners), and copies other people
made of its shared files (they are their own copies).

## Sharing between accounts

Any account can share a file or folder with other active accounts on the
same server: *Share > People*. The person picker searches the active
accounts by name or e-mail, so every account can find the names and
addresses of the others there. No e-mail is sent: the item simply appears
under *Shared with me* for the other person.

| Access | What the other person can do |
| --- | --- |
| Can view | browse, preview, download (ZIP too), copy into their own files |
| Can edit | also upload, create folders, rename, move inside the shared folder, save in the editor, restore versions, delete |

- **Everything inside stays the owner's.** New files and folders made by
  the other person are the owner's and **count against the owner's
  storage**. A copy into the other person's own files counts against
  theirs.
- **Deleting goes to the owner's trash.** The person who deleted cannot
  undo it; the owner can restore it from their trash until the trash
  retention removes it. Moving a shared item to the trash hides it from
  everyone it is shared with; restoring it brings its shares back.
- **Uploads into a shared folder are limited.** Unfinished uploads count
  against the owner's storage, so the people an owner shared with may
  reserve, together, at most half of the room the owner has left (no such
  cap when the owner has no limit at all), and each person has a cap on
  open uploads. Removing a share, or turning it to *Can view*, cancels
  that person's open uploads into it.
- **What stays with the owner**: sharing again (there is no resharing),
  public links, renaming, moving or deleting the shared item itself,
  stars, deleting versions. Saves by other people never add more than one
  version per `TIDEBOX_VERSIONS_MIN_INTERVAL`, so they cannot push the
  owner's older versions out faster than normal editing.
- When a folder and a folder inside it are both shared with the same
  person, the higher access wins.
- The owner changes or removes each person's access; the other person
  can take an item off their own list (*Remove from my list*).
- Photos, the duplicate finder, recent, starred and the storage figures
  show each account only its own files. WebDAV shows only the account's
  own files. The Android app reaches shared items (`docs/mobile-api.md`,
  *People sharing*).
- Not recorded yet: which person changed a shared file.

## Recovery from the shell

Whoever has shell access to the server can repair accounts with
`tidebox:user`. The command never deletes an account or a file;
`--disable-2fa` removes two-step sign-in and all the account's passkeys.

| Situation | Command |
| --- | --- |
| See an account's role, state, quota, two-step sign-in | `tidebox:user <email>` |
| An admin forgot the password (and no other admin can make a reset link) | `tidebox:user <email> --reset-password` |
| Lost the two-step device or passkeys | `tidebox:user <email> --disable-2fa` |
| No active admin left, or none that can sign in | `tidebox:user <email of an active account> --admin` |
| Create another account from the shell | `tidebox:user <email> --name="..." --force` (a member; add `--admin` for an admin) |
| Set or remove a personal quota | `tidebox:user <email> --quota=<GB>` / `--quota=none` |

- `--reset-password` asks for the new password twice (or reads one line
  with `--password-stdin`) and signs the account out of every browser.
  Paired phones and app passwords keep working.
- The last-admin rule holds in the shell too: `--no-admin` is refused for
  the last active admin.
- A disabled account cannot be enabled from the shell. Tidebox never
  lets the last active admin be disabled; if it happens anyway (a
  database edited by hand, an old backup restored), make another active
  account an admin with `--admin`, or create one with
  `--admin --force`, sign in with it and enable the account on the Users
  page.

## Admin only

Members never see or reach these:

- Settings > Users: accounts, invites, reset links, roles, quotas,
  disabling, deleting;
- Settings > Backups;
- Settings > Storage: the server's disk and *Space for Tidebox*. Members
  are not told the server's free disk space anywhere (the sidebar,
  Settings > Storage, WebDAV and the mobile API leave it out);
- the server-wide steps of the welcome wizard: time zone at `/setup`,
  trash retention and versions kept (a member's wizard skips them);
- in Settings > Intelligence, the address of the ML service and its setup
  commands. Members keep their own switches, pause and progress.

Shell commands (`tidebox:*`) are not tied to a role: they are for
whoever runs the server.
