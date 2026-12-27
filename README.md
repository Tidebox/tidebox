# Tidebox

Tidebox keeps your files and photos on a computer of yours, at home or on a
server you rent. You use it from the browser, from the Android app and as a
network drive (WebDAV). It is made for one person, a family or a small
team: whoever installs it is the admin and invites the others, each with
their own files and an optional storage quota.

- Files: folders, drag and drop uploads that resume after a lost
  connection, previews of photos, videos, PDFs and documents, versions,
  trash, duplicates.
- Photos: timeline, map, places, albums, automatic albums. Optional smart
  search finds photos by what they show and by the text in them; it runs
  on your server.
- Sharing: with the other people on the server (view or edit), and links
  with password, expiry and upload permission.
- Backups: encrypted, every night, to a second disk, another server or
  S3-compatible storage; one command restores the whole server on a new
  computer.
- Import: the ZIP archives another cloud gives you, with the dates, places and
  albums of the photos.

Website and guides: https://tidebox.dev

## Install

On Linux or macOS with Docker, 64-bit, on Intel, AMD or ARM (a Raspberry Pi 4
or 5, a Mac with an Apple chip):

```sh
curl -fsSL https://tidebox.dev/install.sh | sh
```

To check the script before running it, download the installer of a
version and compare it with the `SHA256SUMS` attached to the same release:

```sh
curl -fsSL -o install.sh https://tidebox.dev/install/0.6.0.sh
curl -fsSL https://github.com/tidebox/tidebox/releases/download/v0.6.0/SHA256SUMS | sha256sum -c --ignore-missing
sh install.sh
```

The installer asks where to keep your files and which port to use, starts
Tidebox with Docker Compose and prints the link that creates your account.
The guide: https://tidebox.dev/docs/install/. Accounts, invites, quotas and
sharing between accounts: `docs/users.md`. Backups and restore:
`docs/backups.md`.

## Android app

Its source and its releases are in a repository of their own,
https://github.com/tidebox/tidebox-android.

## Source

This repository holds the code of each release (`CHANGELOG.md` lists the
changes). Laravel and PHP 8.3 on the server, Vue 3 and TypeScript in the
browser, PostgreSQL 16; the optional smart search is a small Python
service in `ml/`. Each tag builds the images `ghcr.io/tidebox/tidebox` and
`ghcr.io/tidebox/tidebox-ml`.

## Licence

AGPL-3.0 (see `LICENSE`).
