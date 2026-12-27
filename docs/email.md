# E-mail and alerts

Tidebox sends nothing until an admin connects a mailbox under Settings >
E-mail and alerts. With one it can:

- tell the admin about failed or missing backups, damaged files and space
  that is running out;
- send invites and password reset links made on the Users page;
- offer "Forgot your password?" on the sign-in page.

It only sends: it never reads the mailbox. Everything else works without.

## Connecting a mailbox

Any mailbox with SMTP works, also one you already use. The page asks for:

| Field | Usual value |
| --- | --- |
| Server | the "SMTP" or "outgoing mail" server in the help of your mail service |
| Port and security | 587 with STARTTLS, or 465 with SSL/TLS |
| User name, password | those of the mailbox. With two-step verification almost always an *app password*, made in its security settings |
| Sender | the address of the mailbox; most services refuse any other |

*Test and save* sends a message through it first, and keeps the mailbox
only if the server accepted it. Otherwise the page says why:

| Reason | What to look at |
| --- | --- |
| `unreachable` | the name, the port, the server's own internet connection. Many providers of home lines and rented servers block port 25, some also 465 and 587 |
| `tls` | the other security option with its port, or a server whose certificate does not match its name |
| `auth` | user name and password; an app password if the mailbox has two-step verification |
| `rejected` | the sender: it usually has to be the mailbox's own address |
| `busy` | nothing: the mail server asked to try later (too many messages, maintenance) |

STARTTLS is required, not tried: if the server does not offer it, Tidebox
stops before sending the password. *No encryption* is only for a mail
server on your own network.

The password is stored encrypted with the server's `APP_KEY`, is never
shown again and never written to a log. It has to be typed again when the
server or the user name changes, or when encryption is turned off.

When `APP_KEY` changes the password cannot be read any more: the page says
so, and asks for it again. After a restore made with `tidebox:restore` the
key is the same, so the mailbox keeps working.

### In the environment instead

A server configured by file can set `MAIL_MAILER=smtp` with `MAIL_HOST`,
`MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS` in
`.env` (port 465: also `MAIL_SCHEME=smtps`). A mailbox saved on the page wins
over it. `MAIL_MAILER=log`, the default, sends nothing.

The links in the e-mails start with `APP_URL`, or, for a link an admin
makes on the Users page, with the address the admin is using. Set `APP_URL`
to the address people open.

## Alerts

`tidebox:alerts` runs every 15 minutes and compares what is wrong now with
what you were already told. You get **one e-mail when a problem appears and
one when it is over**, never one a day while it lasts. Problems that appear
together arrive together. If the e-mail cannot be sent, the next run tries
again.

| Group | A problem is |
| --- | --- |
| Backups and damaged files | the last backup to a destination failed; the last good one is older than `TIDEBOX_BACKUP_STALE_AFTER_HOURS` (36); the weekly check found damaged backups; without a destination, the nightly copy of the database failed or is late; the external backup job (`TIDEBOX_BACKUP_EXTERNAL_MARKER`) is late; `tidebox:fsck` found missing or damaged files |
| Space running out | less than 20 GB (`TIDEBOX_ALERT_LOW_SPACE_GB`) free on the server's disk or left in the space given to Tidebox, or less than a tenth where the whole is smaller (on the disk at least twice `TIDEBOX_MIN_FREE_DISK_BYTES`, so 4 GB: uploads stop at 2). It is over again a quarter above that, so a server on the edge does not write all the time |

Each group has its own switch. A destination that is removed or turned off
is no longer watched: its problem is dropped without an e-mail.

The alerts go to the first active admin, or to up to five addresses chosen
on the page (*Sent to*), in the language the page was in when it was last
saved. The address of the test message is only used for the test.

Without a mailbox nothing is remembered: after connecting one, the first
e-mail reports whatever is wrong at that moment.

A server that is switched off cannot write to you. To be told about that,
let another machine watch it (for example a check of `/up`).

```sh
php artisan tidebox:alerts          # check and send now
php artisan tidebox:alerts --list   # what every check says, without sending
```

## Forgot password

With a mailbox connected and *Forgotten passwords* on, the sign-in page
shows "Forgot your password?". Whoever enters their address gets a link valid for
**one hour** that works once. Off by default; `TIDEBOX_PASSWORD_RESET` in
`.env` sets the default until the switch is used.

- The page gives the same answer for every address, so it does not tell who
  has an account here.
- Disabled accounts get no link. At most 5 requests an hour per account are
  answered with a link; an e-mail the mail server does not take is tried
  again for a few minutes.
- A new link replaces the one before once it was sent. Any change of the
  password or of the account's address voids every link not used yet, also
  one made by an admin.
- A new password signs the account out of every browser. Phones and app
  passwords keep working.
- Two-factor authentication stays on: a link sets a new password, it does
  not sign in. Somebody who also lost the second factor needs an admin
  (`tidebox:user <email> --disable-2fa`).
- Whoever reads the mailbox of an account can take the account. That is what
  the switch means; leave it off if you prefer to make every link yourself
  on the Users page.

## Invites and reset links

With a mailbox connected, *Invite someone*, *Make a new link* and *Password
reset link* on the Users page show "Send the link by e-mail" with the
address it goes to. The link is shown on the page as well, to copy, whether
or not the e-mail went out. Details: [users.md](users.md).

## When something does not arrive

1. Settings > E-mail and alerts shows the last e-mail that did not go out,
   with the server's answer. *Send a test* tries again.
2. Accepted but not there: look in the spam folder, then in the "sent"
   folder of the mailbox, where most services keep a copy.
3. `php artisan tidebox:doctor` lists the mailbox, whether the last e-mail
   went out, and whether "Forgot your password?" is open.

In Docker the commands above run as
`docker compose run --rm --no-deps app php artisan ...`, in the folder of the
install.
