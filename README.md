# Tidebox

Tidebox keeps your files and photos on a computer of yours, at home or on a
server you rent. You use it from the browser, from the Android app and as a
network drive (WebDAV). It is made for one person: the owner of the server.

- Files: folders, drag and drop uploads that resume after a lost
  connection, previews of photos, videos, PDFs and documents, versions,
  trash, duplicates.
- Photos: timeline, map, places, albums, automatic albums. Optional smart
  search finds photos by what they show and by the text in them; it runs
  on your server.
- Sharing: links with password, expiry and upload permission.

Website and guides: https://tidebox.dev

## Install

On Linux (or an Intel Mac) with Docker, x86-64:

```sh
curl -fsSL https://tidebox.dev/install.sh | sh
```

To check the script before running it, download the installer of a
version and compare it with the `SHA256SUMS` attached to the same release:

```sh
curl -fsSL -o install.sh https://tidebox.dev/install/0.2.0.sh
curl -fsSL https://github.com/tidebox/tidebox/releases/download/v0.2.0/SHA256SUMS | sha256sum -c --ignore-missing
sh install.sh
```

The installer asks where to keep your files and which port to use, starts
Tidebox with Docker Compose and prints the link that creates your account.
The guide: https://tidebox.dev/docs/install/

## Source

This repository holds the code of each release (`CHANGELOG.md` lists the
changes). Laravel and PHP 8.3 on the server, Vue 3 and TypeScript in the
browser, PostgreSQL 16; the optional smart search is a small Python
service in `ml/`. Each tag builds the images `ghcr.io/tidebox/tidebox` and
`ghcr.io/tidebox/tidebox-ml`.

## Licence

AGPL-3.0 (see `LICENSE`).
