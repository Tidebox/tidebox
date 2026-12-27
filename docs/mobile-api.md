# Tidebox mobile API (version 1)

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names and the backup dump names
> (`cloudspace-db-*.dump`). Settings are read from `TIDEBOX_*` first and from the
> old `CLOUDSPACE_*` names as a fallback; the old `cloudspace:*` artisan commands
> still work as hidden aliases.

This is the contract between a Tidebox server and the native Tidebox
Android app (an iOS app would use the same contract).

The app uses four things:

1. **Pairing**: the owner shows a QR code in the web app, the phone trades
   the code in it for a device token and a WebDAV app password.
2. **The device API** under `/api/v1`, authenticated with the device token:
   who am I, device settings, approve or deny quick sign-ins, unpair.
3. **The file API** under `/api/v1`, with the same token: browse, search,
   manage, download, thumbnails, versions, resumable uploads, the changes
   feed for offline folders and camera backup, public links, albums.
4. **Capabilities** (`GET /api/v1/capabilities`): what this server offers,
   read at pairing and at start-up.

The app never depends on WebDAV. WebDAV (`/dav`) stays for desktop clients
and file managers; the app password issued at pairing is there for users
who want to mount the server from the phone with a third-party app.

### Status of this document

| Part                                                                                    | State                                    |
| --------------------------------------------------------------------------------------- | ---------------------------------------- |
| Pairing, `GET /api/v1/me`, `DELETE /api/v1/devices/current`, quick sign-in              | implemented (`api_revision` 1 and later) |
| Everything marked **(rev 2)**: capabilities, file API, uploads, changes, shares, albums | implemented from `api_revision` 2        |
| Everything marked **(photo_metadata)**: photo metadata fields, places, map, automatic albums | implemented when `features.photo_metadata` is true (`api_revision` 2) |
| Everything marked **(app_updates)**: over-the-air updates of the Android app                 | implemented when `features.app_updates` is true (`api_revision` 2)    |
| Everything marked **(file_media_metadata)**: photo metadata fields on every FileItem of a photo or video | implemented when `features.file_media_metadata` is true (`api_revision` 2) |
| Everything marked **(folder_appearance)**: a folder's colour and icon                    | implemented when `features.folder_appearance` is true (`api_revision` 2) |
| Everything marked **(files_without_media)**: `media=hide` / `media=only` on folder listings | implemented when `features.files_without_media` is true (`api_revision` 3) |
| Everything marked **(appearance_sync)**: `GET` / `PUT /api/v1/appearance` | implemented when `features.appearance_sync` is true (`api_revision` 3) |
| Everything marked **(people)**: faces grouped by person, names, merges, hidden people      | implemented when `features.people` is true (`api_revision` 3) |
| Everything marked **(photo_cleanup)**: bursts and similar shots with the shot to keep       | implemented when `features.photo_cleanup` is true (`api_revision` 3) |
| Everything marked **(people_sharing)**: items other accounts of the server shared with this one | implemented when `features.people_sharing` is true (`api_revision` 3) |

The app checks `api_revision` (in `GET /api/v1/capabilities` and in
`server` of `GET /api/v1/me`) and the `features` map before it uses a rev 2
endpoint. A server with `api_revision` 1 has no `/api/v1/capabilities`
(it answers `404 not_found`): the app then knows it may only pair and sign
in.

## Conventions

- Base URL: the server address from the pairing QR code, for example
  `https://cloud.example.ts.net:8444`. All paths below are relative to it.
- Requests and responses are JSON (`Content-Type: application/json`).
  Every `/api/v1` answer is JSON, also errors, whatever `Accept` says. The
  exceptions are the byte endpoints (file content, thumbnails, previews,
  version content), which answer the bytes on success and JSON on error.
- Authentication: `Authorization: Bearer <device token>`. Only
  `POST /api/v1/devices/pair`, `GET /api/v1/capabilities` and signed links
  work without it.
- Stateless: no cookies, no session, no CSRF token.
- Times are ISO 8601 in UTC with an explicit offset
  (`2026-12-06T11:25:06+00:00`), whole seconds. Inputs accept any offset
  (`+01:00`, `Z`) and are converted. Durations are whole seconds.
- Sizes are integers in bytes. A folder has `"size": null`.
- Ids are UUIDs (lower case). The id of a file or folder never changes on
  rename, move, star, trash or restore, nor when its content is replaced.
- JSON responses carry `Cache-Control: no-store, private`. Byte endpoints
  carry their own caching headers (see each one).
- Unknown fields in answers must be ignored; unknown query parameters and
  body fields are ignored by the server.
- URLs inside answers (`content_url`, `thumbnail_url`, ...) are **paths
  relative to the base URL** (`/api/v1/files/.../content`), so they work
  whatever host name the phone reaches the server on (LAN, tailnet). Only
  signed links and public share URLs are absolute.

### Pagination

Every list that can grow is paged with an opaque cursor:

```
GET /api/v1/folders/root/children?limit=200
GET /api/v1/folders/root/children?limit=200&cursor=eyJvIjoyMDB9
```

```json
{
    "items": [{ "...": "FileItem" }],
    "next_cursor": "eyJvIjo0MDB9"
}
```

- `limit`: 1 to the endpoint's maximum (listed per endpoint, default 200,
  most 1000); out of range is `422 validation_failed`.
- `next_cursor` is `null` on the last page. Treat the cursor as an opaque
  string: pass it back unchanged, together with the same filter and sort
  parameters; a cursor used with other parameters, or a malformed one, is
  `400 invalid_cursor` (start again without a cursor).
- Pages are not a snapshot: an item renamed or moved between two pages
  may be listed twice or not at all. De-duplicate by `id`; for an exact
  mirror use the changes feed (it is the only list with a guaranteed
  order).
- The changes feed uses its own cursor (`since` / `cursor`), see
  [Changes feed](#changes-feed-rev-2).

### Preconditions (rev 2)

Every file and folder has two validators:

- `rev`: an integer that grows every time the item's name, folder, trash
  state, star or content changes (not when its thumbnail or capture date
  is computed). `GET /api/v1/files/{id}` sends it as `ETag: "r<rev>"`.
- `etag`: the validator of the **content** of a file (the same value the
  web editor and WebDAV use). It changes only when the bytes change.
  `GET /api/v1/files/{id}/content` sends it as `ETag`. Folders have
  `"etag": null`.

Write endpoints that act on known items accept the item's `rev` as a
precondition: `If-Match: "r<rev>"` on single-item requests, an
`expected_revs` map (`{"<id>": <rev>}`) on batch requests. When it does not
match, nothing is changed and the answer is `412 precondition_failed` with
the current state of the item(s). Without a precondition the write is
unconditional (last writer wins). Use preconditions for anything decided
offline (offline folders): a rename made while the phone was offline must
not silently undo a rename made on the computer meanwhile.

Upload replacements use the content `etag`, see `replace_if_etag` in
[Uploads](#uploads-rev-2).

### Errors

Every error has the same shape: a stable machine `code` for the app and an
English `message` for logs and people using curl. Show your own translated
text keyed by `code`; never parse `message`.

```json
{
    "code": "invalid_pairing_code",
    "message": "The pairing code is wrong, already used or expired. Show a new one in Settings > Connections."
}
```

Validation errors add the failing fields:

```json
{
    "code": "validation_failed",
    "message": "The platform field is required.",
    "errors": { "platform": ["The platform field is required."] }
}
```

| HTTP | code                                                                         | Meaning                                                                                                                                                                                       |
| ---- | ---------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 401  | `unauthenticated`                                                            | No token, a malformed token, or an unknown token.                                                                                                                                             |
| 401  | `device_revoked`                                                             | The device was removed (Settings or `DELETE devices/current`). Forget the token and the app password; offer to pair again. Kept for 30 days after removal, then it becomes `unauthenticated`. |
| 404  | `not_found`                                                                  | No such endpoint.                                                                                                                                                                             |
| 403  | `account_disabled`                                                           | An admin disabled the account (`features.account_disabled_error`). Temporary: keep the token and the app password, do not treat the device as removed and delete nothing; show the message and try again later. The same token works again when an admin enables the account. Every endpoint that takes the device token answers it. |
| 403  | `login_request_other_account`                                                | The request (addressed by secret) was opened for another account's e-mail, or approved by another account. Nothing about it is shown; deny by secret still works.                             |
| 404  | `login_request_not_found`                                                    | No such sign-in request (wrong secret or id, or deleted). By id, also a request of another account.                                                                                           |
| 404  | `quick_login_disabled`                                                       | The server has quick sign-in turned off (`tidebox.quick_login`).                                                                                                                           |
| 409  | `device_limit`                                                               | The account has 20 active devices.                                                                                                                                                            |
| 409  | `app_password_limit`                                                         | The account has 20 app passwords; pairing needs one more.                                                                                                                                     |
| 409  | `pairing_conflict`                                                           | Pairing collided with a concurrent change; the code is used up. Ask for a new code.                                                                                                           |
| 409  | `login_request_approved` / `login_request_denied` / `login_request_consumed` | The request was already decided.                                                                                                                                                              |
| 410  | `login_request_expired`                                                      | The request is older than 2 minutes.                                                                                                                                                          |
| 422  | `validation_failed`                                                          | See `errors`.                                                                                                                                                                                 |
| 422  | `invalid_pairing_code`                                                       | The code is wrong, used, or older than 5 minutes.                                                                                                                                             |
| 422  | `match_number_required`                                                      | Approving by id needs `match_number`.                                                                                                                                                         |
| 422  | `match_number_mismatch`                                                      | Wrong number. By id the request is denied at once (one attempt); with the secret after 3 wrong numbers. The body says which: `status` and `attempts_left`.                                    |
| 429  | `too_many_requests`                                                          | Slow down; honour `Retry-After` (seconds).                                                                                                                                                    |

The file API (rev 2) adds the codes listed in
[Error codes of the file API](#error-codes-of-the-file-api-rev-2). Rules
that hold for every code:

- `code` is stable; new codes may appear. Treat an unknown code by its
  HTTP status (4xx: show `message`, do not retry; 5xx and 429: retry with
  backoff).
- Extra fields next to `code` and `message` are documented per code
  (`errors`, `offset`, `existing`, `conflicts`, `item`, ...).
- An id that does not exist, belongs to another account, or has the wrong
  kind (a file where a folder is needed) is `404 not_found`. The one
  exception is **(people_sharing)**: an item another account shared with
  this one is reachable, and an action the share does not allow answers
  `403 permission_denied` (see [People sharing](#people-sharing-people_sharing)).
  An item nobody shared with the account stays `404`, as if it did not
  exist.
- A method the path does not take is `405 method_not_allowed` (with an
  `Allow` header).

### Rate limits

| What                                                                                       | Limit                                                                                              |
| ------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------- |
| `POST /api/v1/devices/pair`                                                                | 10 per minute and 60 per hour per IP                                                               |
| `GET /api/v1/capabilities` (rev 2, no token)                                               | 30 per minute per IP                                                                               |
| Authenticated JSON calls                                                                   | 120 per minute per device                                                                          |
| Transfers (rev 2): content, thumbnails, previews, version content, upload chunks and HEADs, face pictures (rev 3); opening, checking and finalizing uploads | 1200 per minute per device, counted apart from the JSON calls                                      |
| Signed links (rev 2)                                                                       | 600 per minute per device the link was made for                                                    |
| Approve / deny                                                                             | 10 per minute per device (approve and deny together, by secret and by id)                          |
| Failed authentication                                                                      | after 20 failures in 5 minutes from one IP, every call from it answers 429 until the window passes |

Every 429 carries `Retry-After` (seconds). 503 answers (`store_busy`,
`storage_unavailable`) are temporary: retry after 30 seconds, doubling up to
10 minutes.

## Pairing

### The QR code

Settings > Connections > Devices > **Pair a phone** shows a QR code of:

```
tidebox://pair?url=<base url>&code=<code>
```

Servers before the rename to Tidebox showed `cloudspace://pair?...` with the
same parameters; the app accepts both schemes.

- `url`: the server base URL, percent-encoded (RFC 3986), without a
  trailing slash. Use it as given: it is the address the owner's browser
  reached the server on.
- `code`: 32 characters from `a-z` and `2-7` (160 bits). Valid for 5
  minutes, usable once. Showing a new code or closing the dialog
  invalidates the previous one.

The dialog also shows the server and the code as text (the code in groups
of four, `abcd efgh ...`). When the user types it, strip spaces and dashes
and lower-case it; the server does the same.

### POST /api/v1/devices/pair

No authentication.

Request:

```json
{
    "code": "abcdefghijklmnopqrstuvwxyz234567",
    "name": "Pixel 8",
    "platform": "android"
}
```

- `name`: what the user calls the phone; up to 60 characters are kept
  (control characters removed, Unicode NFC).
- `platform`: `android`, `ios`, `windows`, `macos`, `linux`, `desktop` or
  `other` (the web app shows the device with a phone or a computer icon).

Response `201`, returned **once**; store the token and the password in the
platform's secure storage (Android Keystore, iOS Keychain):

```json
{
    "token": "csd_3qQh6p0J0p9mJcV8m1Hc0xK2l3n5Gm8gSx8fYV8j1zE",
    "token_type": "Bearer",
    "device": {
        "id": "01a24b18-560d-73f1-af0b-73a3fbfd6d7b",
        "name": "Pixel 8",
        "platform": "android",
        "created_at": "2026-12-06T11:23:35+00:00",
        "last_used_at": null,
        "last_ip": null,
        "revoked_at": null,
        "webdav_password": true
    },
    "webdav": {
        "url": "https://cloud.example.ts.net:8444/dav",
        "username": "owner@example.org",
        "password": "abcde-fghij-klmno-pqrst-uvwxy",
        "app_password_id": 7
    },
    "user": { "id": 1, "name": "Owner", "email": "owner@example.org" },
    "server": { "...": "see GET /api/v1/me" }
}
```

- The token is `csd_` followed by 43 base64url characters (256 random
  bits). The server keeps only its SHA-256.
- The WebDAV password is an ordinary app password (listed in Settings >
  Connections under the device's name). It is revoked together with the
  device; the owner can also revoke it alone, then `device.webdav_password`
  becomes `false` and WebDAV answers 401 while the token keeps working.

Errors: `validation_failed`, `invalid_pairing_code`, `device_limit`,
`app_password_limit` (both checked before the code is used up, so the
owner can make room and scan the same code again), `pairing_conflict`,
`too_many_requests`.

```sh
curl -s -X POST "$BASE/api/v1/devices/pair" \
  -H 'Content-Type: application/json' \
  -d '{"code":"<code>","name":"Test phone","platform":"android"}'
```

## Device API

### GET /api/v1/me

Checks the token and tells the app what the server offers. Call it at
start-up.

```json
{
    "user": { "id": 1, "name": "Owner", "email": "owner@example.org" },
    "device": {
        "id": "01a24b18-560d-73f1-af0b-73a3fbfd6d7b",
        "name": "Pixel 8",
        "platform": "android",
        "created_at": "2026-12-06T11:23:35+00:00",
        "last_used_at": "2026-12-06T11:23:35+00:00",
        "last_ip": "100.64.0.9",
        "revoked_at": null,
        "webdav_password": true
    },
    "server": {
        "name": "Tidebox",
        "base_url": "https://cloud.example.ts.net:8444",
        "api_version": 1,
        "webdav": {
            "url": "https://cloud.example.ts.net:8444/dav",
            "enabled": true
        },
        "uploads": {
            "protocol_version": 1,
            "url": "https://cloud.example.ts.net:8444/uploads",
            "available": true,
            "chunk_size": 16777216,
            "max_chunk_size": 33554432
        },
        "quick_login": { "enabled": true, "ttl_seconds": 120 },
        "pairing": { "code_ttl_seconds": 300 }
    }
}
```

- `api_version` changes only for incompatible changes; new fields may
  appear at any time, so ignore unknown ones.
- `webdav.enabled` is false when the server has WebDAV off or the endpoint
  is not installed; `uploads.available` likewise for the upload protocol.
- `last_used_at` / `last_ip` are refreshed at most once a minute.

From rev 2 the answer also has:

- `server.api_revision` (integer, `2`) and `server.capabilities_url`
  (`"/api/v1/capabilities"`);
- `server.uploads.url` becomes `<base url>/api/v1/uploads` (still
  absolute, like every URL of the rev 1 `server` block) and
  `server.uploads.device_token` is `true`: the upload protocol accepts the
  device token. A rev 1 server points at `<base url>/uploads`, which only
  accepts the web session, and has no `device_token`;
- `device.settings`: the `settings` object of
  [`GET /api/v1/devices/current/settings`](#get-apiv1devicescurrentsettings-rev-2)
  (`{}` when the app never stored any). The pairing answer carries it too.

```sh
curl -s "$BASE/api/v1/me" -H "Authorization: Bearer $TOKEN"
```

### GET /api/v1/capabilities (rev 2)

No token needed (the app calls it right after scanning the QR code, before
pairing, to refuse a server that is too old or too new). Also sent with a
token; the answer is the same. Nothing in it is specific to an account.

```json
{
    "api_version": 1,
    "api_revision": 3,
    "server": {
        "name": "Tidebox",
        "version": "0.1.0",
        "base_url": "https://cloud.example.ts.net:8444",
        "time": "2026-12-08T10:00:00+00:00"
    },
    "features": {
        "files": true,
        "uploads": true,
        "changes": true,
        "lookup": true,
        "versions": true,
        "shares": true,
        "upload_links": true,
        "albums": true,
        "photos": true,
        "photo_metadata": true,
        "file_media_metadata": true,
        "folder_appearance": true,
        "files_without_media": true,
        "appearance_sync": true,
        "app_updates": true,
        "signed_links": true,
        "device_settings": true,
        "photo_content_search": true,
        "picture_text": true,
        "people": true,
        "photo_cleanup": true,
        "people_sharing": true,
        "quick_login": true,
        "account_disabled_error": true,
        "webdav": true
    },
    "limits": {
        "page_size_default": 200,
        "page_size_max": 1000,
        "search_page_size_max": 500,
        "bulk_ids_max": 1000,
        "lookup_max": 1000,
        "changes_page_max": 1000,
        "changes_retention_days": 30,
        "name_max_length": 255,
        "path_segments_max": 50,
        "upload": {
            "chunk_size": 16777216,
            "max_chunk": 33554432,
            "max_file_size": 0,
            "max_open_sessions": 20,
            "session_ttl_hours": 72
        },
        "storage_quota": 10737418240,
        "versions_keep": 10,
        "trash_retention_days": 30,
        "signed_link_ttl_max": 86400
    },
    "conflict_policies": {
        "upload": ["fail", "keep_both", "skip", "replace"],
        "move": ["fail", "keep_both", "skip", "replace", "merge"],
        "copy": ["fail", "keep_both", "skip", "replace", "merge"],
        "file_in_merge": ["keep_both", "skip", "replace"]
    },
    "search": {
        "types": [
            "folder",
            "image",
            "video",
            "audio",
            "pdf",
            "document",
            "archive",
            "text"
        ],
        "dates": ["today", "week", "month", "year"],
        "sizes": ["small", "medium", "large", "huge"],
        "sorts": ["name", "newest", "oldest", "largest"]
    },
    "share_permissions": ["view", "download", "upload"]
}
```

- `api_version` is the major version (the `/api/v1` prefix). An app built
  for version 1 refuses a server whose `api_version` differs. A version 2
  would live under `/api/v2`, next to `/api/v1`, for at least six months.
- `api_revision` grows with additive changes (new endpoints, new fields,
  new codes). The app requires a minimum revision for a feature and reads
  `features` for what the owner turned off (`webdav` false when
  `TIDEBOX_DAV` is off, `quick_login` false when quick sign-in is off,
  `changes` false while the change log is being rebuilt).
- `file_media_metadata` true: every FileItem of a photo or video carries
  the photo metadata fields (see [The file item](#the-file-item)). A server
  without the flag sends them only on the photo and album endpoints.
- `app_updates` true: the server hands out builds of the Android app, see
  [App updates](#app-updates-app_updates). A server without the flag (or
  with it false) has no such endpoints: the app does not look for updates.
- `people` true (rev 3): the server can group faces by person (the
  optional ML service is configured and the task "faces" is allowed), see
  [People](#people-people). Whether the owner switched the task on is in
  the `state` of `GET /api/v1/people`: hide People while it is `off`.
- `photo_cleanup` true (rev 3): bursts and similar shots with the shot to
  keep, see [Photo cleanup](#photo-cleanup-photo_cleanup). Needs no ML
  service.
- `people_sharing` true: the file API also reaches the files and folders
  other accounts of the server shared with this one ("Shared with me" of
  the web app), see [People sharing](#people-sharing-people_sharing):
  `GET /api/v1/shared`, `owner`, `can` and `permission` on those items,
  `403 permission_denied`, `shared=1` on search. A server without the flag
  answers `404` for every such item, as before.
- `account_disabled_error` true: a device token whose account an admin
  disabled gets `403 account_disabled` instead of a `401`. It is
  temporary: keep the token and the app password and delete nothing; the
  same token works again when an admin enables the account. WebDAV still
  answers `401` for an app password of a disabled account (Basic auth has
  no error code), so the app should not forget an app password on a
  WebDAV `401` alone while its token gets `account_disabled`.
- `max_file_size` 0 and `storage_quota` 0 mean "no limit of that kind".
  `storage_quota` is the account's **effective limit** in bytes: the
  smaller of its personal quota (set by an admin, none by default) and
  what the server allocation (the space given to Tidebox, shared by every
  account) leaves it, that is its own usage plus the allocation nobody
  uses yet. For a member this moves with the other accounts' usage: it is
  what is still free in the shared allocation, not a fixed size. With one
  account and no personal quota it is the allocation, as before. The
  figure is given only when the request carries a valid device token;
  without one (before pairing) `storage_quota` is `0`: the server tells a
  stranger nothing about its space, and the app must read the limit again
  with its token (or from
  [`GET /api/v1/storage`](#get-apiv1storage-rev-2)) instead of taking `0`
  as "no limit".
- `time` lets the app notice a phone clock that is far off (camera backup
  compares modification times).

Errors: `too_many_requests`.

### GET /api/v1/storage (rev 2)

The account's usage, for the storage bar and before a large backup.

```json
{
    "used": 5368709120,
    "quota": 10737418240,
    "available": 5368709120,
    "breakdown": {
        "files": 4831838208,
        "trash": 268435456,
        "versions": 268435456
    },
    "disk_free": 412316860416,
    "disk_reserve": 2147483648,
    "files_without_checksum": 0
}
```

- `used` counts files, trash and earlier versions (what the quota counts).
  `quota` is the account's effective limit, the same figure as
  `limits.storage_quota` of the capabilities with a token (the personal
  quota or what the shared server allocation leaves the account,
  whichever is smaller); 0 means no limit and `available` is then `null`.
  `available` is `quota` minus `used`, never below 0: an upload larger
  than that is refused with `quota_exceeded`.
- `disk_free` is the free space of the volume that holds the files, or
  `null` when the server cannot tell; uploads are refused when it would
  drop below `disk_reserve`. Both are the server's figures and are given
  to admins only: for a member (an account that is not an admin) both are
  always `null`. Plan with `available`; a write the disk cannot take is
  still refused with `disk_full`.
- `files_without_checksum`: live files that have no `sha256` yet (written
  before checksums existed; the owner's `tidebox:checksum` run fills
  them in). The duplicate check of camera backup cannot see them.

### PATCH /api/v1/devices/current (rev 2)

Rename the device (as shown in Settings > Connections > Devices).

```json
{ "name": "Pixel 8 (work)" }
```

Answers `200 {"device": {...}}` with the shape of `device` in
`GET /api/v1/me`. Errors: `validation_failed`.

### GET /api/v1/appearance (appearance_sync)

The theme of the account, the same one Settings > Appearance of the web
app sets: `{"appearance": "system"}`, one of `light`, `dark`, `system`
(`system`: every device follows its own dark mode setting; also the answer
when it was never chosen). The web app follows a change at its next
activity poll; an app follows it by reading this at start, on resume and
every few seconds while in the foreground.

### PUT /api/v1/appearance (appearance_sync)

Body `{"appearance": "dark"}`; answers like GET. `422` for any other value.

### GET /api/v1/devices/current/settings (rev 2)

Settings the app keeps on the server, so the owner sees them in the web app
(Settings > Connections > Devices shows each device's backup folder and
its last backup) and a reinstalled app can pick them up again.

```json
{
    "settings": {
        "camera_backup": {
            "enabled": true,
            "folder_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
            "folder_path": "Photos / Pixel 8",
            "folder_status": "ok",
            "subfolders": "year_month",
            "include_videos": true,
            "wifi_only": true,
            "charging_only": false,
            "on_conflict": "keep_both",
            "status": {
                "last_run_at": "2026-12-08T09:20:00+00:00",
                "last_success_at": "2026-12-08T09:20:00+00:00",
                "last_error": null,
                "uploaded_total": 1234,
                "pending": 0
            }
        },
        "offline_folders": ["01a24c3e-1111-7000-8000-000000000001"]
    },
    "updated_at": "2026-12-08T09:20:01+00:00"
}
```

- `folder_id` is a folder of the account or `null` (backup not set up).
  `folder_path` is computed by the server (names joined by `" / "`, the
  root is `""`). `folder_status` is `ok`, `trashed` (the folder is in the
  trash: the app pauses the backup and tells the user), `missing` (it
  was deleted for good; `folder_id` and `folder_path` are then `null`) or
  `null` when no folder was ever chosen. `folder_path` and
  `folder_status` are ignored when sent in a PATCH.
- `camera_backup` is absent until the app stores one; `settings` is then
  `{}` and `updated_at` `null` (`updated_at` is the time of the last
  PATCH).
- `subfolders`: `none` (everything in the folder) or `year_month`
  (`2026/12/`, created by the upload with `relative_path`).
- `on_conflict`: the upload policy the backup uses, `keep_both` or `skip`.
- `status` is written by the app only; the server stores it as sent.
- `offline_folders`: folder ids the app keeps offline. Informational for
  the web app; it changes nothing on the server.

### PATCH /api/v1/devices/current/settings (rev 2)

JSON merge patch (RFC 7396) of `settings`: an absent key is left as it is,
`null` clears it, objects are merged.

```json
{
    "camera_backup": {
        "enabled": true,
        "folder_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
        "status": { "last_run_at": "2026-12-08T09:20:00+00:00", "pending": 12 }
    }
}
```

Answers `200` with the full settings like the GET. The stored document is
at most 16 KiB; `offline_folders` at most 500 ids. The server checks the
types of the documented keys (`enabled`, `include_videos`, `wifi_only`,
`charging_only` booleans; `subfolders` `none`/`year_month`;
`on_conflict` `keep_both`/`skip`; `status` an object; `offline_folders`
a list of ids) and stores any other key as sent. A list replaces the
stored one (merge patch only merges objects). The body must be a JSON
object.

Errors: `validation_failed`; `parent_invalid` (422: `folder_id` is not a
live folder of the account).

```sh
curl -s -X PATCH "$BASE/api/v1/devices/current/settings" -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"camera_backup":{"enabled":false}}'
```

### DELETE /api/v1/devices/current

Unpair: the token and the device's WebDAV app password stop working at
once. Answers `204` with no body. Afterwards the token gets
`401 device_revoked`.

```sh
curl -s -X DELETE "$BASE/api/v1/devices/current" -H "Authorization: Bearer $TOKEN" -w '%{http_code}\n'
```

## Quick sign-in

A browser that is not signed in can be signed in by a phone that is,
instead of typing the password.

### The sequence

1. On the computer the user picks **Sign in with your phone** on the login
   page. The browser calls `POST /login/quick` (web route, session cookie)
   and shows:
    - a QR code of `https://<server>/q/<secret>`, where `<secret>` is 43
      base64url characters (256 bits); the server stores only its SHA-256;
    - a two-digit **match number** (10-99);
    - a 2-minute countdown.
2. The browser polls `GET /login/quick/<id>` every 2 seconds. Only the
   browser session that created the request may poll it.
3. The phone approves or denies, in one of three ways:
    - **Phone browser**: the camera opens `https://<server>/q/<secret>`. A
      signed-out phone signs in first and comes back. The page shows the
      asking browser, system, IP, time and match number, with Approve and
      Deny.
    - **App, scanning**: the app recognises a QR code whose URL is
      `<base url>/q/<secret>` for a server it is paired with, loads the
      details with `GET /api/v1/login-requests/<secret>`, shows them with the
      match number and the warning, and on Approve calls
      `POST /api/v1/login-requests/<secret>/approve`.
    - **App, without scanning**: the app shows
      `GET /api/v1/login-requests/pending` (only the age and the browser
      family of each request); the user picks the request and types the
      match number shown in the browser; the app calls
      `POST /api/v1/login-requests/<id>/approve` with `match_number`. There
      is **one attempt**: a wrong number denies the request, and the
      browser has to show a new code.
4. On its next poll the browser is signed in (new session, "remember me"
   cookie set) and the request becomes `consumed`. An approved request is a
   complete sign-in, like a passkey: the two-factor challenge is not asked,
   because the approving phone is already an authenticated device.

States: `pending` -> `approved` -> `consumed`; `pending` -> `denied`;
`pending` -> `expired` after 2 minutes. An approved request the browser
does not pick up within 60 seconds after expiry becomes `expired`.

### Protections

- The secret exists only in the QR code and is stored hashed; it works
  once.
- 2-minute expiry; rows are deleted 30 days after expiry by
  `tidebox:purge-login-requests` (daily, 04:40).
- Session binding: a request can only be polled and consumed by the
  browser session that created it, so a leaked secret alone signs nobody
  in except that browser.
- Account binding: if an e-mail is already typed into the login form when
  the user picks **Sign in with your phone**, the browser sends it and the
  request is bound to that account. A bound request appears only in the
  pending list of that account's devices, and only that account can
  approve it (by id other accounts get `404`, by secret `403
login_request_other_account`). The browser is never told whether the
  address has an account. Without an e-mail (or with one that has no
  account) the request is unbound. While the server has exactly one
  account, every paired device sees an unbound request in the pending
  list and may approve or deny it by id. With more than one account an
  unbound request could be anyone's: it is in nobody's pending list, by id
  it does not exist (`404`), and only its secret reaches it (scanning the
  QR code or opening the `/q/` link), which binds it to the account that
  approves.
- The match number is on both screens. The pending list never contains it,
  never contains the secret, and never contains the IP address, the
  operating system or the User-Agent: only the age of the request and an
  approximate browser family. The full details come with the secret (scan)
  or in the answer to a successful approval.
- Approving by id requires the user to read the number off the computer,
  and allows exactly **one attempt**: a wrong number denies the request at
  once and the attempt is recorded (counted on the request and written to
  the server log with the device). Two digits stay enough because a guess
  has a 1 in 90 chance and ends the request either way. With the secret a
  `match_number` is optional; if sent, it is checked, and 3 wrong numbers
  deny the request.
- Deny by id needs a device of the account the request is bound to (any
  paired device while it is unbound, on a one-account server only). Deny
  by secret works for any paired device: the secret proves the phone saw
  the browser.
- Deny is always available; approve/deny are rate limited.
- The approval screen warns to approve only a request the user started
  himself. **Risk**: approving a request somebody else started signs that
  person in. The match number, the browser/IP details, the 2-minute
  expiry and the tailnet-only reachability of the server limit this; the
  app must show the details and the warning before approving, and should
  default to the match-number flow when it did not scan the code itself.
- The feature can be turned off with `tidebox.quick_login` (default
  on); the endpoints then answer `404 quick_login_disabled`.

### GET /api/v1/login-requests/pending

Requests still waiting for a decision, newest first, at most 10: those
bound to the device's account and those bound to nobody.

```json
{
    "login_requests": [
        {
            "id": "01a24b18-563b-71bd-9d3d-16003338c7ae",
            "browser_family": "Firefox",
            "for_this_account": true,
            "age_seconds": 2,
            "created_at": "2026-12-06T11:23:35+00:00",
            "expires_at": "2026-12-06T11:25:35+00:00",
            "expires_in": 118
        }
    ]
}
```

- `browser_family` is a best-effort guess without version (`Firefox`,
  `Chrome`, `Safari`, `Edge`, ...) and may be `null`.
- `for_this_account` is `true` when the browser typed this account's
  e-mail before asking, `false` for an unbound request.
- There is deliberately no IP address, operating system or User-Agent
  here (changed from the first version of this API, which listed them):
  they are returned by `GET /api/v1/login-requests/{secret}` and by a
  successful approval.

```sh
curl -s "$BASE/api/v1/login-requests/pending" -H "Authorization: Bearer $TOKEN"
```

### GET /api/v1/login-requests/{secret}

The confirmation screen after scanning. Only the secret is accepted here
(the answer contains the match number, which the id must not reveal).

```json
{
    "status": "pending",
    "login_request": {
        "id": "01a24b18-563b-71bd-9d3d-16003338c7ae",
        "ip": "100.64.0.5",
        "browser": "Firefox 133",
        "system": "Linux",
        "user_agent": "Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0",
        "created_at": "2026-12-06T11:23:35+00:00",
        "expires_at": "2026-12-06T11:25:35+00:00",
        "expires_in": 104,
        "match_number": 42
    }
}
```

`status` is one of `pending`, `approved`, `denied`, `consumed`,
`expired`; `match_number` is present only while `pending`. Unknown secret:
`404 login_request_not_found`. A request bound to another account (or
approved by one): `403 login_request_other_account`, without details.

### POST /api/v1/login-requests/{secret or id}/approve

`{secret or id}` is either the secret from the QR code (43 characters) or
the request id (UUID, from the pending list).

Body (optional with the secret, required with the id):

```json
{ "match_number": 42 }
```

- **By id: one attempt.** A wrong number denies the request immediately;
  the browser shows the refusal and the user has to ask for a new code.
  Make the user type the number on a screen that says so before sending.
- With the secret, a `match_number` that is sent is still checked; the
  request is denied after 3 wrong numbers.

A wrong number answers `422`:

```json
{
    "code": "match_number_mismatch",
    "message": "Wrong number: the sign-in request was denied. Show a new code in the browser.",
    "status": "denied",
    "attempts_left": 0
}
```

(`"status": "pending"` with the attempts left when the request is still
open, which only happens with the secret.) A second call after a denial
gets `409 login_request_denied`.

Response `200`:

```json
{
    "status": "approved",
    "login_request": {
        "id": "01a24b18-...",
        "ip": "100.64.0.5",
        "browser": "Firefox 133",
        "system": "Linux",
        "user_agent": "...",
        "created_at": "...",
        "expires_at": "...",
        "expires_in": 97
    }
}
```

The browser is signed in to the device's account on its next poll (within
about 2 seconds).

Errors: `login_request_not_found` (also by id for another account's
request), `login_request_other_account` (by secret), `login_request_expired`,
`login_request_approved` / `login_request_denied` /
`login_request_consumed`, `match_number_required`,
`match_number_mismatch`, `quick_login_disabled`, `too_many_requests`.

```sh
# with the secret from the QR code
curl -s -X POST "$BASE/api/v1/login-requests/$SECRET/approve" -H "Authorization: Bearer $TOKEN"
# with the id from the pending list and the number shown in the browser
curl -s -X POST "$BASE/api/v1/login-requests/$ID/approve" -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"match_number": 42}'
```

### POST /api/v1/login-requests/{secret or id}/deny

No body. Denying an already denied request succeeds again. Response `200`
with `"status": "denied"`; the browser shows the refusal on its next poll.

- By secret: any paired device of this server.
- By id: a device of the account the request is bound to, or any paired
  device while it is bound to nobody; otherwise `404
login_request_not_found`.

Errors as for approve, without the match-number codes.

### Browser endpoints (for reference)

These are used by the web app itself, with its session cookie and CSRF
token; the phone app never calls them.

| Method | Path                                      | Answer                                                                                                                                                                                                                                                                  |
| ------ | ----------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| POST   | `/login/quick`                            | body `{email?}` (what the login form has typed, binds the request to that account if it has one); `201 {id, url, qr, match_number, expires_at, expires_in, poll_interval}` either way; `404 quick_login_disabled`; `429 busy` when 200 requests are waiting server-wide |
| GET    | `/login/quick/{id}`                       | `{status: "pending", expires_at, expires_in}`, `{status: "denied"}`, `{status: "expired"}`, or `{status: "signed_in", redirect}`; `404 login_request_not_found` for any other session                                                                                   |
| DELETE | `/login/quick/{id}`                       | gives the request up                                                                                                                                                                                                                                                    |
| GET    | `/q/{secret}`                             | the approval page (sign-in required)                                                                                                                                                                                                                                    |
| POST   | `/q/{secret}/approve`, `/q/{secret}/deny` | decide, then back to the page                                                                                                                                                                                                                                           |

## Files (rev 2)

Every file endpoint of the API works on the files of the signed-in
account. **(people_sharing)** Items that other accounts of the server
shared with it ("Shared with me") are reachable too, through
`GET /api/v1/shared` and the per-item endpoints listed in
[People sharing](#people-sharing-people_sharing); they are never in the
changes feed. On a server without `features.people_sharing` they answer
`404` like any unknown id.

### The file item

Every endpoint that returns a file or folder uses this shape (`FileItem`):

```json
{
    "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
    "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
    "name": "IMG_20261208_101500.jpg",
    "type": "file",
    "mime_type": "image/jpeg",
    "size": 3456789,
    "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
    "etag": "\"0b4b7f1e5c2c4a0fa1e3d3b2a1f0e9d8\"",
    "rev": 4,
    "is_starred": false,
    "is_trashed": false,
    "color": null,
    "icon": null,
    "shares_count": 0,
    "created_at": "2026-12-08T09:15:02+00:00",
    "updated_at": "2026-12-08T09:15:07+00:00",
    "modified_at": "2026-12-08T09:15:00+00:00",
    "taken_at": "2026-12-08T09:15:00+00:00",
    "trashed_at": null,
    "content_url": "/api/v1/files/01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10/content",
    "thumbnail_url": "/api/v1/files/01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10/thumbnail?v=1a2b3c4d",
    "preview_url": "/api/v1/files/01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10/preview?v=0b4b7f1e"
}
```

- `type`: `file` or `folder`. `parent_id` `null`: the item is in the root.
- `size`, `sha256`, `etag`, `content_url`: `null` for folders. `sha256` is
  the lower-case hex SHA-256 of the content; it is `null` for files written
  before checksums existed until the owner's checksum run reaches them
  (`files_without_checksum` in `GET /api/v1/storage`). Every file written
  through the API, WebDAV or the web app gets it at once.
- `modified_at`: when the content last changed (for an upload: the
  `modified_at` the client sent). Folders use their creation time.
- `taken_at`: capture time of a photo or video (EXIF / container
  metadata, else the modification time); `null` for other files and until
  the media scan has looked at the file.
- `thumbnail_url`: `null` when there is no thumbnail yet (it is made in
  the background a few seconds after an upload; the changes feed reports
  the item as `updated` when it is ready) and for folders. A small image
  without a thumbnail has its own content as thumbnail.
- `preview_url`: images only (`mime_type` `image/*`), `null` otherwise.
- `shares_count`: public links of the item that still work.
- `color`, `icon` **(folder_appearance)**: the colour and icon the owner
  gave a folder, `null` for the default look (and always `null` for files).
  Both are names, never raw values. Colours: `red`, `orange`, `amber`,
  `green`, `teal`, `blue`, `indigo`, `purple`, `pink`, `grey` (each has a
  light and a dark tone in the design system, `--cs-folder-<name>`). Icons
  are Material Symbols names: `work`, `school`, `home`, `favorite`, `star`,
  `photo_camera`, `music_note`, `movie`, `description`, `receipt_long`,
  `account_balance`, `savings`, `code`, `sports_esports`, `flight`, `pets`,
  `lock`, `inventory_2`. A client that does not know a value shows the
  default; the lists may grow (`app/Support/FolderAppearance.php`).
  Changing either one is a user-visible change: it bumps `rev` and appears
  in the changes feed.
- `owner`, `can`, `permission` **(people_sharing)**: only on an item of
  another account shared with this one; the account's own items never
  carry these keys. `owner` is `{id, name}` of the account the item
  belongs to; `can` is `{edit, delete, rename, move, share}` (booleans:
  what this account may do with it, see
  [People sharing](#people-sharing-people_sharing)); `permission` is
  `view` or `edit`, the effective permission. On such an item
  `is_starred` is always `false` and `shares_count` always `0` (the
  owner's star and public links are the owner's business), and on the
  item that was shared itself (the root of the share) `parent_id` is
  `null`: its parent is the owner's folder, which the account does not
  reach.
- Lists that mix folders (search, recent, starred, trash, lookup) add
  `"parent_path": "Documents / Invoices"` (names joined by `" / "`, `""`
  for the root). For the trash it is where a restore puts the item back.
- Photos and videos (`mime_type` `image/*` or `video/*`) also carry the
  [photo metadata fields](#photo-items-photo_metadata) `width`, `height`,
  `media_kind`, `duration`, `camera`, `exposure`, `gps` and `place`,
  `null` when unknown, wherever a FileItem is sent: folder listings,
  search, recent, starred, trash, `GET /api/v1/files/{id}`, the changes
  feed, conflicts (capability `file_media_metadata`). `duration` is the
  length of a video in seconds (the web listings show the same value).
  Place names follow `Accept-Language` (`it` or `en`, default English).
  Folders and other files do not have these keys.

  ```json
  {
      "...": "FileItem of video/mp4",
      "width": 1920,
      "height": 1080,
      "media_kind": "video",
      "duration": 12.5,
      "camera": null,
      "exposure": null,
      "gps": { "lat": 45.4642, "lng": 9.19, "alt": null },
      "place": { "city": "Milano", "region": "Lombardia", "country": "Italia", "country_code": "IT" }
  }
  ```

### GET /api/v1/folders/{id}/children

`{id}` is a folder id or `root`. Lists the live items directly inside it.

Query: `sort` = `name` (default: folders first, then name), `newest`,
`oldest` (by `modified_at`), `largest` (folders last); `type` = `folder`
or `file` to list only one kind; `limit` (default 200, most 1000);
`cursor`.

```json
{
    "folder": { "...": "FileItem of the folder, null for root" },
    "items": [{ "...": "FileItem" }],
    "next_cursor": null
}
```

With `type=folder` each item also has `has_children` (it holds folders),
for folder pickers.

**(files_without_media)** `media=hide` leaves photos and videos out (the
files of the image and video families, the ones `GET photos` lists), the
way the Files view of the web app does: they are seen in the Photos view.
The answer then also has `hidden_media`, how many photos and videos are
directly in the folder (0 when none), so an app can say so and link to
the gallery of the folder. `media=only` lists just the photos and videos
of the folder, newest capture first (`sort` is ignored), for that gallery.
`media=show` (default) lists everything; keep it for folder pickers, sync
and the system file browser.

Errors: `not_found` (no such folder, or a file id), `trashed` (409: the
folder is in the trash).

```sh
curl -s "$BASE/api/v1/folders/root/children?sort=name&limit=200" -H "Authorization: Bearer $TOKEN"
```

### GET /api/v1/files/{id}

One item, in the trash or not. Answers `{"item": FileItem}` with
`ETag: "r<rev>"`; a photo or video comes with its metadata fields
(`file_media_metadata`), so the app can fill the info sheet of a file
opened from Files, search or the map with this one call. With
`If-None-Match: "r<rev>"` the answer is `304` when nothing changed (never
for a photo or video the server has not inspected yet: `rev` does not
move when its metadata is filled in). Errors: `not_found`.

### GET /api/v1/files/{id}/path

The trail from the root to the item (breadcrumbs), the item itself last:

```json
{
    "path": [
        { "id": null, "name": null },
        {
            "id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
            "name": "Photos",
            "is_trashed": false
        },
        {
            "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
            "name": "IMG_20261208_101500.jpg",
            "is_trashed": false
        }
    ]
}
```

The first entry is always the root (`id` and `name` `null`; the app shows
its own label). Errors: `not_found`.

### GET /api/v1/search

The search of the web app, with the same parameters and rules:

| Parameter   | Values                                                                                                                                                |
| ----------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `q`         | words that must all appear in the name, any order; case-insensitive, accent-insensitive on PostgreSQL; cut to 200 characters, the first 6 words count |
| `type`      | `folder`, `image`, `video`, `audio`, `pdf`, `document`, `archive`, `text`                                                                             |
| `date`      | `today`, `week` (7 days), `month` (30 days), `year` (365 days), on `modified_at`                                                                      |
| `from`/`to` | `YYYY-MM-DD`, both inclusive; a reversed range is swapped                                                                                             |
| `size`      | `small` (< 1 MiB), `medium` (1-100 MiB), `large` (100 MiB-1 GiB), `huge` (>= 1 GiB); folders never match                                              |
| `starred`   | `true` for starred items only                                                                                                                         |
| `sort`      | `name` (default, folders first), `newest`, `oldest`, `largest`                                                                                        |
| `limit`     | default 100, most 500                                                                                                                                 |
| `cursor`    | from `next_cursor`                                                                                                                                    |
| `shared`    | **(people_sharing)** `1`: with words in `q`, also items inside folders other accounts shared with this one, by name (see [People sharing](#people-sharing-people_sharing)) |

Only live items (not in the trash). At least `q`, one filter or `sort`
must be given, else `422 validation_failed`. Unlike the web page, an
unusable value is not dropped silently: it is `422 validation_failed` with
the parameter in `errors`.

With `picture_text` (server with the ML service, task "ocr" switched on),
each word of `q` may also be found in the text read in a picture instead
of the name: "brioche" finds the photo of a receipt. Such an item comes in
the same list, with nothing to tell it apart; its text is at
`GET /api/v1/files/{id}/text`.

Answers `{"items": [FileItem + parent_path], "next_cursor": ...}`.

```sh
curl -s -G "$BASE/api/v1/search" --data-urlencode 'q=fattura 2026' -d type=pdf -H "Authorization: Bearer $TOKEN"
```

### GET /api/v1/recent

Live **files** (no folders), most recently changed first (`modified_at`,
then id). `limit` default 100, most 500; `cursor`. Answers
`{"items": [FileItem + parent_path], "next_cursor": ...}`.

### GET /api/v1/starred

Live starred items from every folder, folders first then by name. `limit`,
`cursor` as for children. Answers `{"items": [FileItem + parent_path],
"next_cursor": ...}`.

### POST /api/v1/folders

Create one folder.

```json
{ "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21", "name": "Scans", "color": "blue", "icon": "receipt_long" }
```

`parent_id` `null` or absent: the root. `color` and `icon` are optional
**(folder_appearance)**, names from the lists of the
[file item](#the-file-item); an unknown name is `422 validation_failed`. The name is stored in Unicode NFC;
white space at its start and end is removed (as by the web app; only
`folders/ensure` keeps path names untrimmed).

Response `201 {"item": FileItem}`.

Errors: `parent_invalid` (422), `invalid_name` (422, with `reason`: `empty`,
`encoding`, `reserved`, `separator`, `control`, `too_long`),
`name_conflict` (409, with `existing`: the FileItem that has the name).
Retrying after a lost answer gives `409 name_conflict` whose `existing` is
the folder made by the first try: treat `existing.type == "folder"` as
success.

### POST /api/v1/folders/ensure

Create a folder path where missing (camera backup: `Camera/2026/12`).

```json
{ "parent_id": null, "paths": ["Camera/2026/12", "Camera/2026/11"] }
```

`paths`: 1 to 1000 paths, `/` between names, at most 50 names each.
Answers `200 {"folders": {"Camera": "<id>", "Camera/2026": "<id>",
"Camera/2026/12": "<id>", "Camera/2026/11": "<id>"}}`: every prefix of
every path. Calling it again creates nothing. When one path cannot be
created none is.

Errors: `parent_invalid` (422), `invalid_name` (422, with `reason` and
`path`), `path_blocked` (409, with `path`: a file has the name of a path
segment), `name_conflict` (409: a concurrent write; retry).

### PATCH /api/v1/files/{id}

Rename, star and, for a folder, change its colour and icon. Moving is
`POST /api/v1/files/move`.

```http
PATCH /api/v1/files/01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10
If-Match: "r4"
Content-Type: application/json

{ "name": "Holiday.jpg", "is_starred": true }
```

Every field optional (at least one). `color` and `icon`
**(folder_appearance)** are folder-only (`422 validation_failed` for a
file); `null` resets one to the default look, an absent field stays as it
is. `If-Match` optional, see
[Preconditions](#preconditions-rev-2). Response `200 {"item": FileItem}`
with the new `ETag`.

Errors: `not_found`, `trashed` (409: restore it first), `invalid_name`
(422, `reason`), `name_conflict` (409, `existing`),
`precondition_failed` (412, `item`: the current FileItem).

### POST /api/v1/files/move

Move items into a folder with the conflict policies of the web app.

```json
{
    "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"],
    "target_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
    "on_conflict": "keep_both",
    "on_file_conflict": "keep_both",
    "resolutions": { "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10": "replace" },
    "expected_revs": { "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10": 4 }
}
```

- `ids`: 1 to 1000 live items. `target_id`: a live folder, `null` for the
  root (the key must be present).
- `on_conflict` (default `keep_both`), for a selected item whose name is
  taken in the target:
    - `fail`: move nothing, answer `409 name_conflict` with `conflicts`;
    - `keep_both`: the moved item becomes `name (2).ext`;
    - `skip`: leave it where it is;
    - `replace` (file on file): the file in the target keeps its id, name,
      star and links, its content becomes a previous version and the moved
      file's content becomes current; the moved file's row is deleted (the
      changes feed reports it `deleted`);
    - `merge` (folder on folder): the children move into the existing
      folder level by level; clashing files follow `on_file_conflict`; the
      moved folder is deleted when it ends up empty;
    - a folder on a file, a file on a folder, `replace` for folders and
      `merge` for files all mean `keep_both`.
- `on_file_conflict` (`keep_both` default, `skip`, `replace`): files that
  clash inside merged folders.
- `resolutions`: a policy per selected id, wins over `on_conflict`.
  (`rename` is accepted as an older name of `keep_both` everywhere.)
- `expected_revs`: optional preconditions; any mismatch moves nothing.

Response `200`:

```json
{
    "moved": 1,
    "renamed": 0,
    "replaced": 0,
    "merged": 0,
    "skipped": 0,
    "unchanged": 0,
    "skipped_names": []
}
```

Counts cover every level (children moved while merging count too);
`skipped_names` holds at most 100 paths relative to the target. An item
already in the target counts as `unchanged`, so a retried move is safe.
The whole move is one transaction.

Errors: `source_invalid` (422: an id is gone, foreign or in the trash),
`parent_invalid` (422), `cycle` (422: a folder into itself),
`name_conflict` (409, `conflicts`: list of `{id, name, type, size,
modified_at, existing: {id, type, size, modified_at}}`; empty when a
concurrent write took a name), `precondition_failed` (412, `items`: the
current FileItems of the ids whose `rev` did not match).

### POST /api/v1/files/copy

Same body as move (without `expected_revs`). The sources stay; copying
into the folder an item is in makes `name (2)`. Every copy gets its own
bytes; versions, links and stars are not copied, nor is anything in the
trash.

Small copies run at once and answer `200`:

```json
{
    "copied": 1,
    "renamed": 0,
    "replaced": 0,
    "merged": 0,
    "skipped": 0,
    "files": 12,
    "folders": 3,
    "bytes": 52428800,
    "skipped_names": [],
    "ids": ["01a24c3e-2222-7000-8000-000000000002"]
}
```

`ids`: for each selected item not skipped, in the order given, the id of
its copy (or of the file it replaced, or of the folder it merged into).

Copies above `copy_sync_max_bytes` (512 MiB) or `copy_sync_max_nodes`
(2000 items) are queued and answer `202`:

```json
{
    "queued": true,
    "job": "01a24c3e-3333-7000-8000-000000000003",
    "nodes": 4000,
    "bytes": 2147483648
}
```

Errors: those of move, plus `quota_exceeded` (422), `disk_full` (507),
`copy_failed` (500), `store_busy` (503), `storage_unavailable` (503).

### GET /api/v1/copy-jobs

Background copies of the account: running ones and finished ones not
dismissed yet, oldest first.

```json
{
    "jobs": [
        {
            "id": "01a24c3e-3333-7000-8000-000000000003",
            "state": "done",
            "items": 1,
            "target_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
            "target_name": "Photos",
            "queued_at": "2026-12-08T09:30:00+00:00",
            "finished_at": "2026-12-08T09:31:10+00:00",
            "summary": {
                "copied": 1,
                "renamed": 0,
                "replaced": 0,
                "merged": 0,
                "skipped": 0,
                "files": 4000,
                "folders": 120,
                "bytes": 2147483648,
                "skipped_names": []
            },
            "code": null
        }
    ]
}
```

`state`: `queued`, `running`, `done`, `failed` (then `code` is one of the
copy error codes). Kept 3 days after finishing.

`DELETE /api/v1/copy-jobs/{id}` forgets a finished job: `200
{"dismissed": true}`, also for an unknown id.

### POST /api/v1/files/trash

Move items to the trash (a folder takes its whole content with it).

```json
{ "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"], "expected_revs": {} }
```

Response `200 {"trashed": ["<id>", ...], "missing": ["<id>", ...]}`:
`missing` lists ids that do not exist (any more), are foreign, or were
already in the trash; they are not an error, so a retry is safe.

Errors: `validation_failed`, `precondition_failed` (412, `items`; nothing
is trashed).

### GET /api/v1/trash

Items deleted on their own (the content of a deleted folder is not listed
separately), most recently deleted first. `limit`, `cursor`. Answers
`{"items": [FileItem + parent_path], "next_cursor": ..., "retention_days":
30}`. Items older than `retention_days` are deleted for good by the server
every night.

### POST /api/v1/trash/restore

```json
{ "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"] }
```

Each item goes back to its folder with what was trashed together with it,
to the root when that folder is gone or in the trash, as `name (2)` when a
live item took its name meanwhile. Response `200 {"restored":
[FileItem, ...], "missing": ["<id>"]}` (the restored items as they are
now: check `parent_id` and `name`).

### POST /api/v1/trash/delete

Delete items for good, with their content, versions and links.

```json
{ "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"] }
```

Only items in the trash: if any id is a live item, nothing is deleted and
the answer is `409 not_in_trash` with `ids`. Response `200 {"deleted":
["<id>"], "missing": ["<id>"]}`.

### DELETE /api/v1/trash

Empty the trash. Response `200 {"deleted": 12}` (items deleted on their
own; their content goes with them).

### GET /api/v1/files/{id}/content

The bytes of a file. Also `HEAD`.

- Query `disposition=attachment` sends `Content-Disposition: attachment`
  (default `inline`). The file name is in `filename` and, when it is not
  plain ASCII, also in `filename*` (RFC 6266). A type that is unsafe to
  show inline (HTML, SVG, scripts, unknown binary) is always sent as an
  attachment.
- `Range: bytes=...` (one range) answers `206` with `Content-Range`;
  `If-Range` with the `ETag` or `Last-Modified` resumes a download only
  while the content is unchanged. An unsatisfiable range is `416`.
- `ETag` is the item's `etag`; `If-None-Match` answers `304`.
  `Last-Modified` is `modified_at`. `Accept-Ranges: bytes`.
- `Cache-Control: private, no-cache` (cache but revalidate).

Errors (JSON): `not_found` (also a folder or a file whose bytes are
missing on the server), `too_many_requests`.

```sh
curl -s -o photo.jpg -H "Authorization: Bearer $TOKEN" -H 'Range: bytes=0-1048575' \
  "$BASE/api/v1/files/$ID/content"
```

### GET /api/v1/files/{id}/thumbnail

The thumbnail (WebP, JPEG or PNG, about 480 px on the long edge). Use
`thumbnail_url` as given: its `v` changes with every new thumbnail, and an
answer for the current `v` is sent with `Cache-Control: private,
max-age=31536000, immutable`, so it can be cached for good. Another `v`
gets the current thumbnail with `no-cache`. `404 not_found` when there is
none (yet).

### GET /api/v1/files/{id}/preview

The image for full-screen viewing: a 2048 px WebP rendition of a large
image when it has been made, otherwise the original. `v` follows the
content; caching as for thumbnails. For other file types use `content`.

### POST /api/v1/files/{id}/links

A short-lived signed URL for another app that cannot send the token
(Android `DownloadManager`, an external video player, "open with").

```json
{ "purpose": "download", "ttl": 3600 }
```

`purpose`: `download` (attachment) or `stream` (inline). `ttl`: 60 to
86400 seconds, default 3600. Response `201`:

```json
{
    "url": "https://cloud.example.ts.net:8444/api/v1/signed/files/01a24c3e-.../content?device=01a24b18-...&disposition=attachment&expires=1765190400&signature=8c1f...",
    "expires_at": "2026-12-08T11:00:00+00:00"
}
```

The URL behaves like `GET .../content` (ranges included, also `HEAD`)
without a token. Its host is the one the request to create it was sent
to; the signature covers only the path and query, so the same link also
works on the server's other host names.
It stops working at `expires_at`, when the device is removed, while the
account is disabled or being deleted, and when the file is deleted; it is not tied to the content, so it serves the content
current at the time of the request. Treat it as a secret: it is a
download ticket for whoever has it. Errors: `not_found`,
`validation_failed`. A signed URL that is expired, tampered with, whose
device was removed or whose account is disabled answers
`403 invalid_signature`.

### GET /api/v1/files/{id}/versions

Earlier contents of a file, newest first.

```json
{
    "file": {
        "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
        "name": "report.pdf",
        "size": 120034,
        "mime_type": "application/pdf",
        "modified_at": "2026-12-08T09:00:00+00:00",
        "is_trashed": false,
        "etag": "\"0b4b7f1e5c2c4a0fa1e3d3b2a1f0e9d8\""
    },
    "keep": 10,
    "min_interval": 600,
    "count": 2,
    "total_size": 230000,
    "truncated": false,
    "versions": [
        {
            "id": "01a24c3e-4444-7000-8000-000000000004",
            "version": 2,
            "size": 118000,
            "mime_type": "application/pdf",
            "sha256": "…",
            "modified_at": "2026-12-07T18:00:00+00:00",
            "created_at": "2026-12-08T09:00:00+00:00"
        }
    ]
}
```

`keep`: how many versions the server keeps per file; `min_interval`:
saves of the web editor and WebDAV closer than this many seconds are
merged into one version. At most 200 versions are listed (`truncated`).
Errors: `not_found` (also for a folder).

### GET /api/v1/files/{id}/versions/{version}/content

The bytes of a version, as an attachment named `report (v2).pdf`. Range,
`ETag` and `HEAD` as for content. Errors: `not_found`.

### POST /api/v1/files/{id}/versions/{version}/restore

The version becomes the current content; what the file held becomes the
newest version. No quota check (the bytes are counted already). Response
`200 {"restored": 2, "item": FileItem, ...}` plus the fields of the
versions list.

Errors: `not_found` (the version is gone: deleted, pruned or restored
meanwhile), `trashed` (409), `blob_missing` (409: the version's bytes are
missing on the server).

### POST /api/v1/files/lookup

Which contents the server already has: the duplicate check of camera
backup, before uploading anything.

```json
{
    "items": [
        {
            "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
            "size": 3456789
        },
        {
            "sha256": "60303ae22b998861bce3b28f33eec1be758a213c86c93c076dbe9f558c11c752"
        }
    ],
    "include_trashed": false
}
```

`items`: 1 to 1000; `sha256` 64 hex characters (any case); `size`
optional (narrows the match and uses the index fully). Response:

```json
{
    "results": [
        {
            "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
            "size": 3456789,
            "found": true,
            "files": [
                {
                    "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
                    "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
                    "parent_path": "Photos / Pixel 8 / 2026 / 12",
                    "name": "IMG_20261208_101500.jpg",
                    "size": 3456789,
                    "modified_at": "2026-12-08T09:15:00+00:00",
                    "is_trashed": false
                }
            ]
        },
        {
            "sha256": "60303ae22b998861bce3b28f33eec1be758a213c86c93c076dbe9f558c11c752",
            "size": null,
            "found": false,
            "files": []
        }
    ]
}
```

Results come in request order, at most 10 `files` each (live files first).
Files without a checksum are never found (see `files_without_checksum`).
Errors: `validation_failed`.

## Uploads (rev 2)

The resumable upload protocol of the web app (version 1, see
`App\Services\UploadSessionService`), under `/api/v1/uploads` with the
device token. Chunks go as raw bytes with `PATCH` at an offset the server
owns; any request may fail and be retried; the server finishes the file
when the last byte arrives. The app does not use WebDAV to upload.

Sequence:

1. Optional: `POST /api/v1/files/lookup` with the SHA-256 of the file;
   skip it when the server has it (camera backup).
2. `POST /api/v1/uploads` opens a session (or returns the one already open
   for the same name, folder, size and `modified_at`: a restarted app
   resumes instead of starting over).
3. `PATCH /api/v1/uploads/{id}` with `Upload-Offset` = `offset` of the
   last answer, up to `chunk_size` bytes, until `complete` is `true`.
4. After a network error: `HEAD` or `GET /api/v1/uploads/{id}` tells the
   offset to continue from (and finishes an upload whose last chunk did
   arrive).
5. `DELETE /api/v1/uploads/{id}` gives up.

An open session lives `session_ttl_hours` (72) after its last chunk; then
it and its bytes are deleted. At most `max_open_sessions` (20) incomplete
sessions per account: upload at most 4 files in parallel. Sessions are per
account, not per device.

### POST /api/v1/uploads/check

Which of up to 2000 names would clash, before a batch:

```json
{
    "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
    "items": [
        { "name": "a.jpg", "relative_path": "2026/12" },
        { "name": "b.jpg" }
    ]
}
```

```json
{
    "conflicts": [
        {
            "index": 0,
            "name": "a.jpg",
            "reason": "conflict",
            "existing": { "...": "FileItem" }
        }
    ],
    "invalid": [{ "index": 1, "reason": "too_long" }]
}
```

`reason` in `conflicts`: `conflict` (a file has the name), `type_conflict`
(a folder has it), `path_conflict` (a file is in the way of
`relative_path`, with `path` and without `existing`). An entry of
`invalid` whose `relative_path` is the problem also has `path` (the
prefix that cannot be used); `reason` as for `invalid_path`. Errors:
`parent_invalid`.

### POST /api/v1/uploads

```json
{
    "name": "IMG_20261208_101500.jpg",
    "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
    "relative_path": "2026/12",
    "size": 3456789,
    "modified_at": "2026-12-08T10:15:00+01:00",
    "mime": "image/jpeg",
    "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
    "on_conflict": "keep_both",
    "replace_if_etag": null
}
```

- `name` (required): the file name; NFC-normalised, validated like
  `POST /api/v1/folders`.
- `parent_id`: destination folder, `null` for the root.
- `relative_path`: optional folders below `parent_id`, created when the
  upload is accepted (`2026/12`).
- `size` (required): total bytes; 0 makes the (empty) file at once.
- `modified_at`: when the content was last modified on the phone; stored
  as the file's `modified_at` (whole seconds; a time more than a day in
  the future becomes now). Absent: the time of the upload.
- `mime`: optional hint; the server detects the type itself.
- `sha256`: optional. When given, the server compares it with what it
  received before the file is created; a mismatch discards the upload
  (`422 checksum_mismatch`) and the app starts over.
- `on_conflict` when the name is taken in the folder: `fail` (default,
  `409 conflict`), `keep_both` (stored as `name (2).ext`), `skip` (nothing
  is uploaded: the answer is complete at once with `outcome: "skipped"`
  and the existing item), `replace` (the existing **file** gets the new
  content, its old content becomes a version; a folder with the name is
  `409 type_conflict`; identical bytes give `outcome: "unchanged"`).
- `replace_if_etag`: with `replace` only, optional. The content `etag` the
  app last saw of the file it replaces (an offline-edited file). When the
  file has changed on the server since (or is gone), nothing is written
  and the answer is `412 precondition_failed` with `existing`; the app
  keeps its version as a conflict copy (`keep_both`). Checked when the
  session opens and again when the file is stored.

Response `201` (new session) or `200` (an open session of the same file
was found and is resumed; continue at its `offset`):

```json
{
    "id": "01a24c3e-5555-7000-8000-000000000005",
    "complete": false,
    "offset": 0,
    "size": 3456789,
    "name": "IMG_20261208_101500.jpg",
    "parent_id": "01a24c3e-6666-7000-8000-000000000006",
    "on_conflict": "keep_both",
    "chunk_size": 16777216,
    "max_chunk": 33554432,
    "expires_at": "2026-12-11T09:15:00+00:00"
}
```

`parent_id` is the folder the file will be in (after `relative_path`).
Headers `Upload-Offset` and `Upload-Length` repeat `offset` and `size`.

When the upload is already complete (`size` 0, `skip` on a taken name, or
a resumed session whose bytes are all in), the answer is `200` with the
completion shape:

```json
{
    "id": "01a24c3e-5555-7000-8000-000000000005",
    "complete": true,
    "outcome": "created",
    "offset": 3456789,
    "size": 3456789,
    "item": { "...": "FileItem of the stored file" }
}
```

`outcome`: `created`, `renamed` (stored under another name, `keep_both`),
`replaced`, `unchanged`, `skipped` (`id` is then `null`; `offset` and
`size` repeat the `size` that was sent, `item` is the existing file).

`on_conflict` also accepts `rename` (older name of `keep_both`). A
`replace_if_etag` with another policy is ignored. A `412` at finish
(the file changed while the bytes were arriving) keeps the received
bytes: opening the same upload again with `keep_both` (same name, folder,
size, `modified_at` and `sha256`, no `replace_if_etag`) resumes the
session and stores it without sending the bytes again; the 412 body then
also has `upload_id`. The same holds for a `409 conflict` at finish.
A session is only resumed by a request with the same `sha256` (or both
without one).

Errors: `validation_failed`, `parent_invalid` (422), `invalid_name` (422,
`reason`), `invalid_path` (422, `reason`, `path`), `conflict` (409,
`existing`), `type_conflict` (409, `existing`), `path_conflict` (409,
`path`), `precondition_failed` (412, `existing`), `too_large` (413,
`max`), `quota_exceeded` (422), `too_many_uploads` (429, `max`: too many
open sessions; finish or cancel some), `disk_full` (507, `free`),
`storage_unavailable` (503).

### PATCH /api/v1/uploads/{id}

```http
PATCH /api/v1/uploads/01a24c3e-5555-7000-8000-000000000005
Authorization: Bearer csd_...
Upload-Offset: 16777216
Content-Type: application/octet-stream
Content-Length: 16777216

<bytes>
```

- `Upload-Offset` must equal the server's offset; `Content-Length` is
  required and at most `max_chunk`; `Content-Type` must be
  `application/octet-stream` (or absent).
- Answers `200` with the session (`complete: false`, new `offset`) or,
  after the last chunk, the completion shape. Sending the last chunk again
  after a lost answer gets the completion again; no second file is made.

Errors: `not_found` (404: unknown or expired session), `offset_mismatch`
(409, `offset`: continue from there), `offset_required` (400, `offset`),
`length_required` (413, `max_chunk`), `chunk_too_large` (413,
`max_chunk`), `unsupported_media_type` (415), `beyond_size` (422, `offset`,
`size`), `locked` (423: another request is writing this session; wait and
`HEAD`), `upload_lost` (410: the bytes on the server are gone; start a new
upload), `checksum_mismatch` (422), `conflict` / `type_conflict` (409:
the name was taken while uploading and the policy is `fail`),
`parent_missing` (409: the folder was deleted or trashed meanwhile),
`precondition_failed` (412), `quota_exceeded` (422), `disk_full` (507),
`write_failed` (500), `storage_unavailable` (503).

### GET|HEAD /api/v1/uploads/{id}

The offset to continue from (`Upload-Offset` header; `GET` also the JSON
body). Finishes an upload whose last chunk arrived but whose answer was
lost, and then answers the completion shape. A completed session stays
readable until it expires. Errors as for `PATCH`.

### POST /api/v1/uploads/{id}/finalize

Explicit finish, for clients that want a separate step: does what `GET`
does and answers the completion shape. When bytes are still missing it
answers `409 not_fully_received` with `offset`. Not needed when the last
`PATCH` answered `complete: true`.

### DELETE /api/v1/uploads/{id}

Gives the upload up: the received bytes are deleted. `204`. A completed
session only loses its record; the stored file stays. Errors: `not_found`,
`locked` (423).

## Changes feed (rev 2)

Everything that happens to the account's files and folders, in commit
order, from any client (web, WebDAV, the app, the importer, background
jobs). Offline folders and camera backup keep their local state in step
with it instead of listing folders again.

### GET /api/v1/changes

Query: `since` (a cursor; absent: start now; `cursor` is accepted as
another name), `limit` (default 500, most 1000), `with_ancestors`
(`true`: add `ancestor_ids`, root first, to each item that still exists,
in the trash or not).

Without `since` the answer is the current cursor and nothing else:

```json
{ "cursor": "djEuN2YzYS4xMDQy", "has_more": false, "changes": [] }
```

With `since`:

```json
{
    "cursor": "djEuN2YzYS4xMDQ1",
    "has_more": false,
    "changes": [
        {
            "seq": 1043,
            "op": "created",
            "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
            "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
            "item": {
                "...": "FileItem",
                "ancestor_ids": ["01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21"]
            }
        },
        {
            "seq": 1045,
            "op": "deleted",
            "id": "01a24c3e-7777-7000-8000-000000000007",
            "parent_id": "01a24c3e-0d77-7b0e-8f01-5b7e2a9c4e21",
            "item": null
        }
    ]
}
```

- `op`: what the last change of the item in this window was:
    - `created`: a new item (upload, new folder, copy, import);
    - `updated`: content or metadata changed in place (new content, star,
      thumbnail ready, capture date found);
    - `moved`: its folder and/or its name changed (rename included);
    - `trashed` / `restored`: it went to / came back from the trash
      (`restored` may come with a new folder or name);
    - `deleted`: it is gone for good (delete forever, trash emptied or
      expired, the source of a `replace` move, a folder emptied by a
      `merge` move). `item` is `null`.
- `item` is the **current** state of the item when the answer is made,
  not the state right after the change (it may already include later
  changes, which then appear again further on). `null` when the item no
  longer exists; the app then treats the entry as `deleted` whatever `op`
  says.
- `parent_id`: for live items the current folder; for `deleted` the last
  folder the item was in.
- One entry per item per answer (the latest change wins); `seq` is the
  position of that latest change. Entries are ordered by `seq`.
- `cursor`: pass it as `since` next time. It covers everything up to the
  answer, also when `changes` is empty. `has_more: true`: call again at
  once. `limit` counts raw changes before they are made one per item, so
  a page can hold fewer entries than `limit` while `has_more` is `true`.
- A folder's descendants are listed one by one when they change
  themselves (trashing a folder lists every item in it as `trashed`), but
  not when only the folder above them moved or was renamed: their
  `parent_id` stays the same. Use `with_ancestors=true`, or the app's own
  tree, to know which offline folder an item now belongs to.
- Changes are not listed for albums, links or device settings (none of
  them changes a file).

Errors: `validation_failed` (`limit`), `invalid_cursor` (400: not a
cursor of this API),
`cursor_expired` (410, `reason`: `pruned` — older than
`changes_retention_days` — or `reset` — the server's change log was reset,
for example after the database was restored from a backup). On
`cursor_expired` resynchronise:

1. `GET /api/v1/changes` without `since`: keep the cursor;
2. list the folders kept offline again (children, recursively) and
   reconcile with the local copy by `id`, `rev` and `etag`;
3. continue with the cursor from step 1 (changes made during step 2 come
   again; applying them twice is harmless because `item` is a state).

Polling: every 15 minutes in the background (WorkManager) and when the
app comes to the foreground; at most once a minute. There is no push in
this version.

### Camera backup, step by step

1. Settings: `PATCH /api/v1/devices/current/settings` with `folder_id`
   and options (the folder made with `POST /api/v1/folders` or
   `/folders/ensure`).
2. For each new photo or video in MediaStore: compute its SHA-256 on the
   phone (streaming, once; keep it in the local database with the
   MediaStore id, size and date modified).
3. `POST /api/v1/files/lookup` with up to 1000 `{sha256, size}`; skip what
   is `found` (anywhere in the account: a photo the user already put on
   the server by hand is not uploaded again).
4. Upload the rest with `sha256`, `modified_at` = the photo's
   modification time, `relative_path` = `2026/12` when `subfolders` is
   `year_month`, and `on_conflict` = the configured policy (`keep_both`
   keeps a different photo with the same name; `skip` never overwrites).
5. Report progress in `camera_backup.status`.

## Shares (rev 2)

Public links to a file or folder. The owner's view; visitors use the
public pages (`/s/<token>`), never this API.

The link shape (`Share`):

```json
{
    "id": "01a24c3e-8888-7000-8000-000000000008",
    "token": "Q2x2d2Vk...48 characters",
    "url": "https://share.example.org/s/Q2x2d2Vk...",
    "permission": "download",
    "expires_at": null,
    "is_expired": false,
    "has_password": true,
    "access_count": 3,
    "uploads_count": 0,
    "created_at": "2026-12-08T09:40:00+00:00",
    "updated_at": "2026-12-08T09:40:00+00:00",
    "file": {
        "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
        "name": "Holiday",
        "type": "folder",
        "mime_type": null,
        "parent_id": null,
        "is_trashed": false
    }
}
```

- `permission`: `view` (visitors see it, no download button), `download`,
  `upload` (folders only: visitors can add files to the folder but never
  see its content).
- `url` is absolute, on the public share host when the server has one.
- The password itself is never returned. `access_count` counts visits of
  the link page, `uploads_count` files stored through an upload link.
- A link of an item in the trash does not open until the item is
  restored.

### GET /api/v1/shares

Every link of the account, newest first. `limit`, `cursor`. Answers
`{"items": [Share], "next_cursor": ..., "counts": {"total": 14, "active":
11}}` (`active`: not expired and the item not in the trash).

### GET /api/v1/files/{id}/shares

The links of one item, newest first:
`{"file": {id, name, type, is_trashed}, "shares": [Share],
"upload_available": true}` (`upload_available`: the item is a folder).
Errors: `not_found`.

### POST /api/v1/shares

```json
{
    "file_id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
    "permission": "upload",
    "password": "secret phrase",
    "expires_at": "2026-12-31T23:00:00+01:00"
}
```

`password` optional, 4 to 255 characters. `expires_at` optional, must be
in the future; `null` or absent: never. Response `201 {"share": Share}`.

Errors: `validation_failed` (bad `permission`, password too short or long,
`expires_at` in the past), `not_found` (`file_id`), `trashed` (409),
`upload_folder_only` (422: `upload` on a file).

### PATCH /api/v1/shares/{id}

Every field optional; an absent key keeps the value:

```json
{
    "permission": "view",
    "password": "new one",
    "remove_password": false,
    "expires_at": null
}
```

`expires_at: null` means never; `remove_password: true` drops the
password. Changing an upload link to another permission cancels the
uploads visitors still have running (files already stored stay). Response
`200 {"share": Share}`. Errors: as for create, `not_found`.

### DELETE /api/v1/shares/{id}

Revokes the link at once (unfinished visitor uploads are cancelled).
Response `200 {"deleted": "<id>"}`. Errors: `not_found`.

## Photos and albums (rev 2)

### Photo items (photo_metadata)

The items of `GET /api/v1/photos`, `GET /api/v1/albums/{id}/items` and
`GET /api/v1/photos/auto-albums/{key}/items` are FileItems with the photo
metadata fields of [photo-metadata.md](photo-metadata.md), `null` when
unknown (capability `photo_metadata`):

```json
{
    "...": "FileItem",
    "width": 3024,
    "height": 4032,
    "media_kind": "photo",
    "duration": null,
    "camera": { "make": "Apple", "model": "iPhone 12", "lens": "iPhone 12 back dual wide camera 4.2mm f/1.6" },
    "exposure": { "focal_length_mm": 4.2, "aperture": 1.6, "exposure_time": 0.008, "iso": 32, "flash": false },
    "gps": { "lat": 38.7139, "lng": -9.1394, "alt": 42.0 },
    "place": { "city": "Lisbona", "region": "Distretto di Lisbona", "country": "Portogallo", "country_code": "PT" }
}
```

`width`/`height` are as displayed (orientation applied); `media_kind` is
one of `photo`, `video`, `screenshot`, `selfie`, `panorama`, `raw`,
`live`, `animated`, `scan` (`null` until the server has inspected the
file, a few seconds after the upload); `exposure_time` is in seconds.
Place names follow `Accept-Language` (`it` or `en`, default English).

### GET /api/v1/photos

The gallery: live photos and videos with a capture date, newest capture
first. Query: `folder_id` (only that folder), `subfolders` (`true`: and
every folder below it), `kind` (photo_metadata: `all`, `photo` = every picture but
screenshots, `video`, `screenshot`, `selfie`, `panorama`, `raw`), `limit`
(default 120, most 500), `cursor`.

```json
{
    "items": [{ "...": "FileItem" }],
    "next_cursor": "eyJkIjoiMjAyNi0xMi0wOFQwOToxNTowMCIsImkiOiIwMWEyNGMzZS0uLi4ifQ",
    "undated": 3
}
```

`undated`: media without a capture date yet (not listed; on the first page
only, `null` on later pages). `folder_id` that is not a folder of the
account is `404 not_found`, a folder in the trash `409 trashed`.

### GET /api/v1/photos/places (photo_metadata)

Where the photos were taken (offline reverse geocoding with GeoNames,
CC BY 4.0: show "GeoNames" as the source of the names). Countries with
most photos first, each with its cities:

```json
{
    "countries": [
        {
            "code": "PT",
            "name": "Portogallo",
            "count": 34,
            "album_key": "country_PT",
            "cover": { "id": "...", "kind": "image", "thumbnail_url": "/api/v1/files/.../thumbnail?v=5c946c4b" },
            "cities": [
                {
                    "id": 2267057,
                    "name": "Lisbona",
                    "region": "Distretto di Lisbona",
                    "count": 34,
                    "album_key": "city_2267057",
                    "cover": { "id": "...", "kind": "image", "thumbnail_url": "..." }
                }
            ]
        }
    ]
}
```

`album_key` opens the place as an automatic album (below).

### GET /api/v1/photos/map (photo_metadata)

Every geotagged photo and video (at most 100,000, newest first) as
compact rows `[id, lat, lng, thumbnail version or null, video 0/1]`:

```json
{ "points": [["01a25a37-...", 38.7223, -9.1393, "56f13323", 0]] }
```

The thumbnail is `/api/v1/files/{id}/thumbnail?v={version}`.

### GET /api/v1/photos/auto-albums (photo_metadata)

Albums the server puts together by itself: memories ("one year ago
today", "on this day"), trips, events, places, years, kinds and cameras.
They are not albums (no id, nothing to edit); each has a `key` that
describes its content by itself and stays valid.

```json
{
    "albums": [
        {
            "key": "trip_2025-06-12_2025-06-15",
            "type": "trip",
            "section": "trips",
            "title": "Viaggio a Lisbona, giugno 2025",
            "count": 36,
            "from": "2025-06-11T22:00:00+00:00",
            "to": "2025-06-15T21:59:59+00:00",
            "cover": { "id": "...", "kind": "image", "thumbnail_url": "..." }
        }
    ],
    "home": { "place_id": 3173435, "city": "Milano", "country_code": "IT", "automatic": true }
}
```

`type`: `trip`, `event`, `year_ago`, `on_this_day`, `city`, `country`,
`year`, `kind`, `camera`; `section`: `memories`, `trips`, `events`,
`places`, `years`, `kinds`, `cameras` (in this order on the web).
`title` follows `Accept-Language`. `from`/`to` only for trips and events.
`home` is where trips are measured from (`null` without geotagged
photos); it is chosen on the web.

### GET /api/v1/photos/auto-albums/{key}/items (photo_metadata)

The photos of an automatic album (any key of the list above, or of the
places), newest capture first. `limit` (default 120, most 500), `cursor`.
Answers `{"album": AutoAlbum, "items": [photo items], "next_cursor": ...}`.
A key that is malformed or names nothing is `404 not_found`. To keep the
photos as a real album, `POST /api/v1/albums {name, ids}` with their ids.

### GET /api/v1/photos/search (photo_content_search)

Photos that show what the words describe ("dog on the beach", "tramonto"),
in any language, best match first. It uses the optional ML service of the
server (docs/ml.md): the server needs it configured and the owner's photos
analysed. Query: `q` (required, at most 200 characters), `limit` (default
120, most 500), `cursor` (offset cursor of the same `q`).

```json
{
    "state": "ok",
    "total": 38,
    "items": ["photo items"],
    "next_cursor": null
}
```

`state` is `ok`, `off` (no ML service, search by content switched off in
Settings > Intelligence, or no photo analysed yet: hide the feature) or
`unavailable` (the service does not answer right now: try later);
`items` is empty unless `ok`. A missing or too long `q` is
`422 validation_failed`.

### GET /api/v1/files/{id}/text (picture_text)

The text the optional ML service read in a picture (task "ocr",
docs/ml.md): signs, receipts, screenshots, scans.

```json
{
    "id": "01a27a21-afa6-73ec-8d1e-431917477db1",
    "text": "Scontrino: caffè, brioche\nTotale: € 4,20",
    "lines": ["Scontrino: caffè, brioche", "Totale: € 4,20"]
}
```

`text` is null (and `lines` empty) when nothing was read, the picture was
not analysed yet, the item is not a picture or the owner switched the task
off in Settings > Intelligence. The text is read automatically and may
contain mistakes. An id that is not one of the user's items is
`404 not_found`.

### GET /api/v1/albums

Every album, most recently changed first:

```json
{
    "albums": [
        {
            "id": "01a24c3e-9999-7000-8000-000000000009",
            "name": "Sicily 2026",
            "count": 214,
            "cover_file_id": null,
            "cover": {
                "id": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
                "kind": "image",
                "thumbnail_url": "/api/v1/files/01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10/thumbnail?v=1a2b3c4d"
            },
            "created_at": "2026-12-01T18:00:00+00:00",
            "updated_at": "2026-12-08T09:50:00+00:00"
        }
    ]
}
```

`cover_file_id` `null`: the cover is the newest item. `count` leaves out
items in the trash.

### POST /api/v1/albums

```json
{ "name": "Sicily 2026", "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"] }
```

`name` 1 to 120 characters; `ids` optional (photos and videos to put in).
Response `201 {"album": Album, "added": 1, "already": 0, "ignored": 0}`.
`ignored`: ids that are not live photos or videos of the account.
Errors: `invalid_name` (422), `invalid_ids` (422).

### GET /api/v1/albums/{id}/items

The album's photos and videos, newest capture first. `limit` (default
120, most 500), `cursor`. Answers `{"album": Album, "items": [FileItem],
"next_cursor": ...}`. Errors: `not_found`.

### POST /api/v1/albums/{id}/items

```json
{ "ids": ["01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10"] }
```

1 to 1000 ids. An item already in the album is left alone. Response `200
{"album": Album, "added": 1, "already": 0, "ignored": 0}`. Errors:
`not_found`, `invalid_ids` (422).

### POST /api/v1/albums/{id}/items/remove

Same body; takes items out of the album (the files stay). Response `200
{"album": Album, "removed": 1}`.

### PATCH /api/v1/albums/{id} and DELETE /api/v1/albums/{id}

Rename or choose the cover (`{"name": "...", "cover_file_id": "<id or
null>"}`; at least one; `invalid_cover` 422 when the file is not in the
album; `nothing` 422 when neither is sent), answering `200 {"album":
Album}`. Delete the album (its files stay): `200 {"deleted": 1}`.

## People (people)

Faces found in the photos by the optional ML service (task "faces",
docs/ml.md), grouped by person, and the owner's corrections. Grouping runs
on the server as photos are analysed; nothing here changes a file. Person
ids are integers; face ids are integers.

The owner switches the task on and off in Settings > Intelligence (web).
While it is off, `GET /api/v1/people` answers `state: "off"` and every
other People endpoint `409 people_off`; the faces and names stay, so
switching it on again needs no new analysis.

### The person

```json
{
    "id": 12,
    "name": "Giulia",
    "hidden": false,
    "photos": 214,
    "faces": 230,
    "cover_face_id": 5512,
    "cover_url": "/api/v1/faces/5512/picture",
    "from": "2019-04-02",
    "to": "2026-12-12"
}
```

`name` is null for a person nobody named yet. `photos` and `faces` count
live photos only (not in the trash). `cover_face_id` is the face chosen
with `PATCH`, else the sharpest, largest face. `from` / `to` (dates of the
first and last capture, `null` when unknown) are only in the answers about
one person.

### GET /api/v1/people (people)

```json
{ "state": "ok", "people": ["Person"] }
```

Every person, hidden ones included (`hidden` true: show them only on
request), named people first, then by photos. People without a name and
with fewer than 3 photos (strangers in the background) are left out.
`state` is `ok` or `off` (the owner switched the task off: `people` is
empty, hide the feature).

### GET /api/v1/people/{id} (people)

`{"person": Person}`. Errors: `not_found`, `people_off`.

### GET /api/v1/people/{id}/photos (people)

The person's photos as photo items (see
[Photo items](#photo-items-photo_metadata)), newest capture first,
photos without a capture date last. `limit` (default 120, most 500),
`cursor`. Answers `{"person": Person, "items": [...], "next_cursor": ...}`.

### GET /api/v1/people/{id}/faces (people)

The person's faces, best first, at most 600:

```json
{ "faces": [{ "id": 5512, "file_id": "01a24c3e-...", "picture_url": "/api/v1/faces/5512/picture" }] }
```

`file_id` is the photo the face is in.

### GET /api/v1/faces/{face}/picture (people)

The small square picture of a face (`image/webp`). It
never changes: `Cache-Control: private, max-age=604800, immutable` and an
`ETag` (`If-None-Match` answers 304). Counted as a transfer. A face that is
not the account's is `404 not_found`.

### PATCH /api/v1/people/{id} (people)

```json
{ "name": "Giulia", "hidden": false, "cover_face_id": 5512 }
```

Any of the three; at least one (`422 nothing`). `name` null or empty
removes the name; at most 120 characters (`422 validation_failed`).
`cover_face_id` must be one of the person's faces (`422 invalid_cover`).
Answers `{"person": Person}`.

### POST /api/v1/people/hide (people)

`{"people": [12, 15], "hidden": true}` (1 to 500 ids): hides or shows
several people. Ids that are not the account's are ignored. Answers
`{"updated": 2}`.

### POST /api/v1/people/merge (people)

`{"into": 12, "people": [15, 31]}` (1 to 500 ids): the faces of the people
join `into`, which keeps its name, or takes the first name among the
others when it has none. The others are gone. Answers `{"person": Person}`
(the merged person). Errors: `not_found` (`into`), `people_off`.

### POST /api/v1/people/{id}/faces/move (people)

`{"faces": [5512, 5530], "to": 15}` moves faces of this person to another
person; `"to": null` moves them to a new person ("not this person"). At
most 600 faces; `to` may not be the person itself (`422
validation_failed`). Faces placed by the owner are never moved again by
the grouping. Answers:

```json
{ "person": "Person (where the faces went)", "source": "Person or null" }
```

`source` is `null` when this person has no face left (it is gone, unless
it had a name: then it stays, with no photos).

## Photo cleanup (photo_cleanup)

Groups of different shots of one moment, with the measured quality of each
shot and the one to keep: the "Bursts" and "Similar shots" tabs of the
web's Duplicates page. The app trashes the shots the owner lets go with
[`POST /api/v1/files/trash`](#post-apiv1filestrash) (undo with
`trash/restore`); nothing here deletes a file.

- `bursts`: shots taken in quick succession (each at most 4 seconds after
  the one before, by the same camera) that look alike. Needs no ML
  service.
- `similar`: different shots of one scene taken within 10 minutes (picture
  vectors of the ML task "clip"). Empty without the ML service.

### GET /api/v1/photos/bursts (photo_cleanup)

Query: `tier` (`bursts`, the default, or `similar`), `limit` (groups per
page, default 20, most 50), `cursor`. The groups that free the most space
come first.

```json
{
    "tier": "bursts",
    "total": 12,
    "groups": [
        {
            "key": "bursts:5c1f...",
            "count": 5,
            "bytes": 21733120,
            "suggested": "01a24c3e-1f0b-7c11-9a55-2c0f3a6b8d10",
            "reasons": ["sharpest"],
            "items": [
                {
                    "...": "photo item",
                    "quality": { "score": 81, "sharpness": 412.5, "flags": [] },
                    "notes": [],
                    "shared": false
                }
            ]
        }
    ],
    "next_cursor": null
}
```

- `items` are photo items, bursts in the order they were shot, similar
  shots oldest first (at most 200 per
  group; `count` is the group's size). `key` names the group in this
  answer only.
- `suggested` is the shot to keep. `reasons` say why, as codes for the app
  to translate: `shared` (visitors reach it through a public link),
  `starred`, `resolution`, `original` (the others look like copies from a
  messaging app or "Copy of ..."), `sharpest`, `exposure` (the others are
  too dark or too bright), `best_quality`, `camera` (it has camera
  details), `location`, `quality` (larger, less compressed file), `oldest`
  (nothing else sets it apart).
- `quality` is null until the server measured the shot (a few minutes
  after the upload): `score` 0 to 100, `sharpness` (variance of the
  Laplacian; below 25 is blurry), `flags` among `blurry`, `dark`,
  `bright`.
- `notes` are, for the other shots, what each lacks compared with the one
  suggested (`blurry`, `less_sharp`, `dark`, `bright`,
  `lower_resolution`, `recompressed`, `messaging`, `copy_name`,
  `no_location`); show them as hints, ignore codes you do not know.
- `shared` true: visitors can reach the shot through a public link
  (itself or a folder above it). Ask before trashing it.

The cursor is an offset: groups change as the owner trashes shots, so
after a cleanup start again without a cursor. A group the owner keeps
with two or more shots left is offered again unless it is dismissed (below).
`tier` other than `bursts` or `similar` is `422 validation_failed`.

### POST /api/v1/photos/bursts/dismiss (photo_cleanup)

`{"tier": "bursts", "ids": ["..."]}` (`tier` optional, default `bursts`;
1 to 200 ids): keeps the group these shots are in as it is; it is not
offered again until a shot joins or leaves it. Every id must be a shot of
one current group of the tier, else `409 group_changed` (reload the
list). Use it for "keep them all", and after trashing part of a group
when two or more shots stay. Answers `{"tier": "bursts", "signature":
"<32 hex>", "ids": [...]}` (the whole group).

### POST /api/v1/photos/bursts/undismiss (photo_cleanup)

`{"tier": "bursts", "signature": "<32 hex>"}`: the undo of dismiss (the
group is offered again). Answers `{"tier": ..., "signature": ...}`.

## App updates (app_updates)

The app is installed by hand (sideloaded APK, no store), then keeps itself
up to date from the server it is paired with. Its package is
`dev.tidebox.app`; up to 1.6.0 (`versionCode` 13) it was `app.cloudspace`. For
Android these are two apps: neither updates the other, and the new one is
installed next to the old one and paired again. A server can hold releases
of both and offers each app only its own.

The owner publishes every release build on the server with

```sh
php artisan tidebox:app-release tidebox-1.1.0.apk --notes-it="..." --notes-en="..."
```

(the app repository's `scripts/release.sh` builds, signs and runs it). The
command reads the APK with the Android build tools (`aapt2`, `apksigner`)
and refuses it unless its package is `dev.tidebox.app`
(`TIDEBOX_ANDROID_PACKAGE`), its signature verifies, its `versionCode` is
greater than that of the latest release of the same package and its signing
certificate is that release's. A `versionCode` belongs to one release,
whatever its package: one that a release of the other package has is refused
too. The releases live outside the user files, in
`storage/app/app-releases/android/<versionCode>/` (APK and `manifest.json`);
the newest five of each package are kept. Settings > Connections of the web
app shows the latest version of `dev.tidebox.app` with a download link for
the first, manual install; until one is published, the latest version of
`app.cloudspace`.

A server where nobody runs that command (every Docker install) takes the
releases from the public **release feed** instead: see
[Release feed](#release-feed). The phone notices no difference: it still
asks only its own server.

### Release feed

`tidebox:app-fetch` reads `TIDEBOX_APP_RELEASES_FEED` once a day (03:47 UTC,
scheduler) when it is set. The Docker image sets it to
`https://tidebox.dev/android/dev.tidebox.app/latest.json`; bare metal leaves
it empty. (`https://tidebox.dev/android/latest.json` is the feed of
`app.cloudspace`, for servers up to 0.5.0: it stays at 1.6.0.) The feed is a
JSON object whose `android` member describes the newest release:

```json
{
  "android": {
    "package_name": "dev.tidebox.app",
    "version_code": 14,
    "version_name": "1.7.0",
    "url": "https://tidebox.dev/downloads/tidebox-1.7.0.apk",
    "size": 18234567,
    "sha256": "<64 hex: SHA-256 of the APK>",
    "min_sdk": 29,
    "target_sdk": 37,
    "signing_cert_sha256": "<64 hex: apksigner's certificate SHA-256 digest>",
    "notes": { "it": "Novità…", "en": "What's new…" }
  }
}
```

All fields but `notes` are required; `version_code`, `size`, `min_sdk` and
`target_sdk` are JSON integers. The values are the ones `tidebox:app-release`
prints when it publishes the same APK, so the release script can write the
feed from them. A 404, or no `android` member, means "nothing published":
the command ends well, also with `--strict`.

The server takes the release only when `package_name` is its package
(`TIDEBOX_ANDROID_PACKAGE`), `version_code` is greater than that of its
latest release of that package, `url` is `https://`,
`size` is at most 200 MB, and `signing_cert_sha256` equals
`TIDEBOX_APP_RELEASES_SIGNING_CERT` (default: the official certificate,
`da9e61bed50c1670b7293fe5227fe686dcd33407ccf21a3c5a0a561692e0d837`). It then downloads the APK and keeps it only when
size and SHA-256 match and the file is a zip. Where the Android build tools
are installed, it also reads the APK and requires package, versions and
certificate to match the feed; the Docker image has no build tools, so
there Android's own check at install time (an update must carry the
installed app's signature) is what proves the signature. A feed that
cannot be read or a refused release is logged and tried again the next
day; `php artisan tidebox:app-fetch --strict` shows the reason and exits 1.

### GET /api/v1/app/android/latest (app_updates)

The manifest of the newest release of one package; `204 No Content` (no
body) when the server has none.

Query: `package`, the caller's own package (`dev.tidebox.app`). Left out, it
means `app.cloudspace`: the app up to 1.6.0 does not send it. A package
without releases here, an unknown one or a malformed value is `204`.

Servers up to 0.5.0 ignore `package` and answer with the newest release they
have, which can be `app.cloudspace`: the app must ignore a release whose
`package_name` is not its own.

```json
{
    "platform": "android",
    "package_name": "dev.tidebox.app",
    "version_code": 14,
    "version_name": "1.7.0",
    "file_name": "tidebox-1.7.0.apk",
    "size": 9123456,
    "sha256": "4f0c...e1",
    "min_sdk": 29,
    "target_sdk": 37,
    "signing_cert_sha256": "da9e61bed50c1670b7293fe5227fe686dcd33407ccf21a3c5a0a561692e0d837",
    "notes": { "it": "Novità…", "en": "What's new…" },
    "published_at": "2027-01-09T10:00:00+00:00",
    "apk_url": "/api/v1/app/android/releases/14/apk"
}
```

- Compare `version_code` with the installed `versionCode`; only a greater
  one is an update. A `min_sdk` above the phone's API level cannot be
  installed there.
- `sha256` and `size` describe the APK bytes; `signing_cert_sha256` is the
  SHA-256 of the DER signing certificate (as `apksigner` prints it).
- `notes` are plain text with line breaks; either language may be empty.
- `apk_url` is relative to the base URL, like every URL in answers.

Before installing, the app checks size and SHA-256 against this manifest,
and with `PackageManager.getPackageArchiveInfo(..., GET_SIGNING_CERTIFICATES)`
that the package name is its own and the signing certificate equals the
installed app's. A compromised server can therefore at most offer an old
or no update: it cannot get a build signed by someone else installed.

Errors: `too_many_requests`.

```sh
curl -s "$BASE/api/v1/app/android/latest?package=dev.tidebox.app" -H "Authorization: Bearer $TOKEN"
```

### GET /api/v1/app/android/releases/{versionCode}/apk (app_updates)

The APK of a release (one of the last five of its package),
`application/vnd.android.package-archive`, `Content-Disposition: attachment`.
Also `HEAD`. It takes no `package`: a version code belongs to one release.

- `Range: bytes=<from>-` answers `206` with `Content-Range` (resume an
  interrupted download); `If-Range` with the `ETag` resumes only while the
  bytes are unchanged. An unsatisfiable range is `416`.
- `ETag` is the quoted `sha256` of the manifest; `Last-Modified` is
  `published_at`. `Cache-Control: private, no-cache`.
- Counted against the transfer limiter like file content.

Errors (JSON): `not_found` (no such release, or it was pruned),
`too_many_requests`.

```sh
curl -s -o tidebox.apk -H "Authorization: Bearer $TOKEN" -H 'Range: bytes=0-' \
  "$BASE/api/v1/app/android/releases/14/apk"
```

## People sharing (people_sharing)

An account can share a file or folder with other accounts of the same
server from the web app ("Can view" or "Can edit"). The recipient finds it
under "Shared with me". Everything inside a shared folder stays the
owner's: new files and folders are the owner's and count against the
owner's quota, deleted items go to the owner's trash. The rules are the
web app's (`App\Services\Sharing\FileAccess`):

| Permission | What the recipient may do                                                                                                                                                        |
| ---------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `view`     | list, open, metadata, download (ranges too), thumbnails, previews, copy into their own files                                                                                    |
| `edit`     | also upload, create folders, rename, move inside the shared tree, delete (into the owner's trash), versions (list, download, restore); never rename, move or delete the shared item itself |

A folder and a folder inside it may both be shared with the same account:
the higher permission wins below the inner one. Rename, move and delete
need `edit` from a folder **above** the item, so the item that was shared
(the root of the share) stays as the owner made it; `can.rename`,
`can.delete` and `can.move` say so per item. `can.share` is always
`false`: there is no resharing. Disabled owners share nothing, and an item
under a folder in the owner's trash is not reachable.

### GET /api/v1/shared

The items shared with the account (the roots of the shares), newest share
first, paginated like the folder listings (`limit` default 200, most
1000; `cursor`). A page may hold fewer items than `limit` (an item that
just became unreachable is left out); keep going while `next_cursor` is
set.

```json
{
    "items": [
        {
            "...": "FileItem",
            "owner": { "id": 1, "name": "Anna" },
            "can": { "edit": true, "rename": false, "delete": false, "move": false, "share": false },
            "permission": "edit",
            "shared_at": "2026-12-18T21:00:00+00:00"
        }
    ],
    "next_cursor": null
}
```

`shared_at` (ISO 8601) is when the item was shared with the account; it is
sent only here. The list of the owner's own account is empty when nobody
shared anything with it.

### What reaches shared items

| Endpoint                                                          | Shared item                                                                                                     |
| ----------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| `GET folders/{id}/children`                                       | `view`. Items carry `owner`, `can`, `permission`; `folder` too. `media` works as usual.                        |
| `GET files/{id}`                                                  | `view`                                                                                                          |
| `GET files/{id}/path`                                             | `view`; see below                                                                                               |
| `GET/HEAD files/{id}/content`, `thumbnail`, `preview`             | `view` (ranges and validators as usual)                                                                         |
| `PATCH files/{id}` `name`, `color`, `icon`                        | `edit` from a folder above (`can.rename`); `is_starred` is `403`                                                |
| `POST folders`, `POST folders/ensure` with a shared `parent_id`   | `edit`; the folders are the owner's                                                                             |
| `POST uploads/check`, `POST uploads` with a shared `parent_id`    | `edit`; the file is the owner's, see below                                                                      |
| `POST files/move`                                                 | `edit` on `target_id` and from above each item; both inside the same owner's tree (else `422 source_invalid`) |
| `POST files/copy`                                                 | the items with `view`, all of one owner; `target_id` the account's own folder (or root), or a shared one with `edit` |
| `POST files/trash`                                                | `edit` from above each item (`can.delete`); into the owner's trash, no undo for the recipient                  |
| `GET files/{id}/versions`, version content, version restore       | `edit`                                                                                                          |
| `GET search?q=...&shared=1`                                       | by name only, see below                                                                                         |

Owner-only, `403 permission_denied` for a shared item: `PATCH files/{id}`
with `is_starred`, `POST files/{id}/links` (signed links), public links
(`GET files/{id}/shares`, `POST shares`), `GET files/{id}/text`,
`GET photos?folder_id=`. Never about shared items at all (they list only
the account's own): `GET recent`, `GET starred`, the trash endpoints
(`trash/restore` and `trash/delete` cannot reach the owner's trash),
`POST files/lookup`, `GET changes`, photos, places, map, albums, people,
photo cleanup, the account's storage figures. Managing who an item is
shared with happens in the web app only.

**Errors.** An item the account does not reach at all is `404 not_found`
(the id says nothing). An item it reaches but may not do this with is
`403 permission_denied` (the share is view-only, the item is the root of
the share, or the action is the owner's alone). A share can change at any
moment: on `403` or `404` for an item that was listed, show a short
message and reload the listing.

**Path.** `GET files/{id}/path` of a shared item starts at the topmost
folder shared with the account (nothing of the owner's tree above it) and
has no root entry; the answer adds `"shared": true`. Show "Shared with me"
in front of it. For the shared item itself the path is just the item.

**Uploads.** `POST uploads` with a `parent_id` shared for editing opens a
session that belongs to the owner (their quota, their files) and
remembers who uploaded; only that account can continue, check or cancel
it (`PATCH`, `HEAD`, `GET`, `finalize`, `DELETE` work as usual). The web
app's limits for such uploads apply: the people an owner shared with may
reserve at most half of the owner's remaining room together
(`413 shared_reserve_full`), their open sessions have their own cap, a
client thumbnail is never used, and when the share is removed or narrowed
to `view` the open sessions are cancelled (`409 parent_missing` on the
next call). Camera backup must never target a shared folder.

**Search.** `GET search` with words in `q` and `shared=1` also finds
items inside the folders shared with the account, by name only (never by
the text read in the owner's pictures). Those items carry `owner`, `can`,
`permission`, and their `parent_path` starts at the topmost shared folder
(`""` for the shared item itself). Without `shared=1`, with `starred`, or
without words, nothing changes. A page may be shorter than `limit`.

**Offline and sync.** Shared items are not in the changes feed (it stays
the account's own files): list them live with `GET shared` and the folder
endpoints. Do not pin them for offline use through the feed.

**WebDAV** stays the account's own files only: shared items are not
visible there.

## Error codes of the file API (rev 2)

| HTTP | code                                        | Where                       | Meaning / extra fields                                                                                  |
| ---- | ------------------------------------------- | --------------------------- | ------------------------------------------------------------------------------------------------------- |
| 400  | `invalid_cursor`                            | lists, changes              | Malformed cursor, or used with other parameters. Start without a cursor.                                |
| 400  | `offset_required`                           | upload chunk                | `Upload-Offset` missing or not a number. `offset`.                                                      |
| 403  | `invalid_signature`                         | signed links                | Expired, tampered with, or the device was removed.                                                      |
| 403  | `permission_denied`                         | items shared with the account (people_sharing) | Reachable, but the share does not allow this (view only, the root of the share, owner-only action). Reload the listing. |
| 404  | `not_found`                                 | everywhere                  | No such item, version, upload, link, album, endpoint; or another account's.                             |
| 405  | `method_not_allowed`                        | everywhere                  | `Allow` header lists the methods.                                                                       |
| 409  | `trashed`                                   | folders, files, versions    | The item (or the folder) is in the trash. Restore it first.                                             |
| 409  | `not_in_trash`                              | trash/delete                | Only items in the trash can be deleted for good. `ids`.                                                 |
| 409  | `name_conflict`                             | folders, rename, move, copy | The name is taken. `existing` (single item) or `conflicts` (move/copy with `fail`).                     |
| 409  | `path_blocked` / `path_conflict`            | ensure / uploads            | A file has the name of a folder in the path. `path`.                                                    |
| 409  | `conflict` / `type_conflict`                | uploads                     | The name is taken by a file / by a folder, policy `fail` or `replace`. `existing`.                      |
| 409  | `offset_mismatch`                           | upload chunk                | The server has another offset. `offset`: continue from there.                                           |
| 409  | `parent_missing`                            | uploads                     | The destination folder was deleted or trashed while uploading.                                          |
| 409  | `not_fully_received`                        | upload finalize             | Bytes are missing. `offset`.                                                                            |
| 409  | `blob_missing`                              | version restore             | The bytes of the version are gone on the server.                                                        |
| 410  | `cursor_expired`                            | changes                     | `reason`: `pruned` or `reset`. Resynchronise.                                                           |
| 410  | `upload_lost`                               | uploads                     | The received bytes are gone; start a new upload.                                                        |
| 412  | `precondition_failed`                       | rename, move, trash, upload | `If-Match` / `expected_revs` / `replace_if_etag` did not match. `item`, `items` or `existing`.          |
| 413  | `too_large`                                 | uploads                     | Larger than the largest file the server accepts. `max`.                                                 |
| 413  | `shared_reserve_full`                       | uploads into a shared folder | The uploads of the people the owner shared with already reserve half of the owner's free room. Retry later. |
| 413  | `chunk_too_large` / `length_required`       | upload chunk                | `max_chunk`.                                                                                            |
| 415  | `unsupported_media_type`                    | upload chunk                | Chunks are `application/octet-stream`.                                                                  |
| 422  | `validation_failed`                         | everywhere                  | `errors`: field => messages.                                                                            |
| 422  | `invalid_name` / `invalid_path`             | names, uploads              | `reason`: `empty`, `encoding`, `reserved`, `separator`, `control`, `too_long`, `too_deep`; `path`.      |
| 422  | `parent_invalid`                            | folders, move, uploads      | The destination is not a live folder of the account (or one shared with it for editing).                |
| 422  | `source_invalid`                            | move, copy                  | An item to move or copy is gone, foreign or in the trash.                                               |
| 422  | `cycle`                                     | move, copy                  | A folder into itself or one of its subfolders.                                                          |
| 422  | `quota_exceeded`                            | uploads, copy               | The account's storage quota would be exceeded. Free space (empty the trash, delete versions) and retry. |
| 422  | `checksum_mismatch`                         | uploads                     | The received bytes do not have the announced `sha256`. The upload was discarded.                        |
| 422  | `beyond_size`                               | upload chunk                | The chunk goes past `size`. `offset`, `size`.                                                           |
| 422  | `upload_folder_only`                        | shares                      | `upload` links are for folders.                                                                         |
| 422  | `invalid_ids` / `invalid_cover` / `nothing` | albums, people              | See albums and people.                                                                                  |
| 409  | `people_off`                                | people (rev 3)              | The owner switched People off in Settings > Intelligence. Hide the feature.                             |
| 409  | `group_changed`                             | photos/bursts/dismiss       | The shots are not one group any more. Reload the list.                                                  |
| 423  | `locked`                                    | uploads                     | Another request is writing this upload. Wait a second and `HEAD`.                                       |
| 429  | `too_many_requests`                         | everywhere                  | `Retry-After`.                                                                                          |
| 429  | `too_many_uploads`                          | uploads                     | Too many open sessions. `max`.                                                                          |
| 500  | `write_failed` / `copy_failed`              | uploads / copy              | The server could not write. Retry later; report if it persists.                                         |
| 500  | `server_error`                              | everywhere                  | An unexpected failure on the server. Retry later; report if it persists.                                |
| 503  | `store_busy` / `storage_unavailable`        | writes                      | Maintenance holds the store, or the storage volume is not mounted. Retry with backoff.                  |
| 507  | `disk_full`                                 | uploads, copy               | The server's disk would drop below its reserve. `free` (uploads).                                       |

Two codes of the web app are renamed in this API so that one condition has
one code: the copy endpoint's `quota` is `quota_exceeded` here and its
`no_space` is `disk_full`.

## WebDAV

`webdav.url` with Basic authentication: username = `webdav.username` (the
account e-mail, case-insensitive), password = `webdav.password`. The
account password, two-factor codes and passkeys are never used. Use HTTPS:
Android and Windows refuse Basic authentication over plain HTTP.

The app does not need WebDAV for anything; it is offered for users who
want to mount the server with a file manager on the phone. WebDAV shows
the account's own files only: items other accounts shared with it
(people sharing) are not there.

## Uploads before rev 2

On a server with `api_revision` 1 the resumable upload routes (`/uploads`)
only accept the web session, so the app cannot upload there; it says so
and asks the owner to update the server.

## Revocation summary

| Action                                                          | Device token               | Device's WebDAV app password | Signed links of the device (rev 2) |
| --------------------------------------------------------------- | -------------------------- | ---------------------------- | ---------------------------------- |
| Settings > Connections > Devices > Remove                       | refused (`device_revoked`) | deleted                      | refused (`invalid_signature`)      |
| `DELETE /api/v1/devices/current`                                | refused (`device_revoked`) | deleted                      | refused (`invalid_signature`)      |
| Settings > Connections > App passwords > Revoke (that password) | keeps working              | deleted                      | keep working until they expire     |
| Changing the account password                                   | keeps working              | keeps working                | keep working until they expire     |

Removing a device also stops its camera backup: its settings stay on the
revoked row (shown nowhere) and are deleted with it after 30 days. Upload
sessions belong to the account, not the device, and expire on their own.

## Endpoint index

| Method         | Path                                            | Rev | Auth   |
| -------------- | ----------------------------------------------- | --- | ------ |
| POST           | `/api/v1/devices/pair`                          | 1   | none   |
| GET            | `/api/v1/capabilities`                          | 2   | none   |
| GET            | `/api/v1/me`                                    | 1   | token  |
| GET            | `/api/v1/storage`                               | 2   | token  |
| PATCH / DELETE | `/api/v1/devices/current`                       | 2/1 | token  |
| GET / PATCH    | `/api/v1/devices/current/settings`              | 2   | token  |
| GET            | `/api/v1/login-requests/pending`                | 1   | token  |
| GET            | `/api/v1/login-requests/{secret}`               | 1   | token  |
| POST           | `/api/v1/login-requests/{secret or id}/approve` | 1   | token  |
| POST           | `/api/v1/login-requests/{secret or id}/deny`    | 1   | token  |
| GET            | `/api/v1/folders/{id or root}/children`         | 2   | token  |
| GET            | `/api/v1/shared` (people_sharing)               | 3   | token  |
| POST           | `/api/v1/folders`                               | 2   | token  |
| POST           | `/api/v1/folders/ensure`                        | 2   | token  |
| GET / PATCH    | `/api/v1/files/{id}`                            | 2   | token  |
| GET            | `/api/v1/files/{id}/path`                       | 2   | token  |
| GET / HEAD     | `/api/v1/files/{id}/content`                    | 2   | token  |
| GET            | `/api/v1/files/{id}/thumbnail`                  | 2   | token  |
| GET            | `/api/v1/files/{id}/preview`                    | 2   | token  |
| POST           | `/api/v1/files/{id}/links`                      | 2   | token  |
| GET / HEAD     | `/api/v1/signed/files/{id}/content`             | 2   | signed |
| GET            | `/api/v1/files/{id}/versions`                   | 2   | token  |
| GET / HEAD     | `/api/v1/files/{id}/versions/{version}/content` | 2   | token  |
| POST           | `/api/v1/files/{id}/versions/{version}/restore` | 2   | token  |
| GET            | `/api/v1/files/{id}/shares`                     | 2   | token  |
| POST           | `/api/v1/files/move`                            | 2   | token  |
| POST           | `/api/v1/files/copy`                            | 2   | token  |
| POST           | `/api/v1/files/trash`                           | 2   | token  |
| POST           | `/api/v1/files/lookup`                          | 2   | token  |
| GET            | `/api/v1/copy-jobs`                             | 2   | token  |
| DELETE         | `/api/v1/copy-jobs/{id}`                        | 2   | token  |
| GET            | `/api/v1/search`                                | 2   | token  |
| GET            | `/api/v1/recent`                                | 2   | token  |
| GET            | `/api/v1/starred`                               | 2   | token  |
| GET / DELETE   | `/api/v1/trash`                                 | 2   | token  |
| POST           | `/api/v1/trash/restore`                         | 2   | token  |
| POST           | `/api/v1/trash/delete`                          | 2   | token  |
| GET            | `/api/v1/changes`                               | 2   | token  |
| POST           | `/api/v1/uploads/check`                         | 2   | token  |
| POST           | `/api/v1/uploads`                               | 2   | token  |
| GET / HEAD     | `/api/v1/uploads/{id}`                          | 2   | token  |
| PATCH          | `/api/v1/uploads/{id}`                          | 2   | token  |
| POST           | `/api/v1/uploads/{id}/finalize`                 | 2   | token  |
| DELETE         | `/api/v1/uploads/{id}`                          | 2   | token  |
| GET / POST     | `/api/v1/shares`                                | 2   | token  |
| PATCH / DELETE | `/api/v1/shares/{id}`                           | 2   | token  |
| GET            | `/api/v1/photos`                                | 2   | token  |
| GET            | `/api/v1/photos/places`                         | 2*  | token  |
| GET            | `/api/v1/photos/map`                            | 2*  | token  |
| GET            | `/api/v1/photos/auto-albums`                    | 2*  | token  |
| GET            | `/api/v1/photos/auto-albums/{key}/items`        | 2*  | token  |
| GET / POST     | `/api/v1/albums`                                | 2   | token  |
| PATCH / DELETE | `/api/v1/albums/{id}`                           | 2   | token  |
| GET / POST     | `/api/v1/albums/{id}/items`                     | 2   | token  |
| POST           | `/api/v1/albums/{id}/items/remove`              | 2   | token  |
| GET            | `/api/v1/app/android/latest`                    | 2†  | token  |
| GET / HEAD     | `/api/v1/app/android/releases/{code}/apk`       | 2†  | token  |
| GET            | `/api/v1/people`                                | 3‡  | token  |
| GET / PATCH    | `/api/v1/people/{id}`                           | 3‡  | token  |
| GET            | `/api/v1/people/{id}/photos`                    | 3‡  | token  |
| GET            | `/api/v1/people/{id}/faces`                     | 3‡  | token  |
| POST           | `/api/v1/people/{id}/faces/move`                | 3‡  | token  |
| POST           | `/api/v1/people/hide`                           | 3‡  | token  |
| POST           | `/api/v1/people/merge`                          | 3‡  | token  |
| GET            | `/api/v1/faces/{face}/picture`                  | 3‡  | token  |
| GET            | `/api/v1/photos/bursts`                         | 3§  | token  |
| POST           | `/api/v1/photos/bursts/dismiss`                 | 3§  | token  |
| POST           | `/api/v1/photos/bursts/undismiss`               | 3§  | token  |

\* with `features.photo_metadata` (see Status of this document).
† with `features.app_updates`.
‡ with `features.people`.
§ with `features.photo_cleanup`.
