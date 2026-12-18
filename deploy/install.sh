#!/usr/bin/env bash
# Tidebox production install (idempotent; run with sudo from YOUR OWN
# checkout, e.g. the development checkout at the release tag).
#
#   sudo deploy/install.sh
#
# Never run it (or any other root script) from /opt/cloudspace: that tree
# belongs to the "cloudspace" user, and a root script read from it would let
# whoever can write the application run code as root. The script refuses to
# start from a file that user can change.
#
# What it sets up (nothing is removed or overwritten that holds data):
#   - system user "cloudspace" (home /var/lib/cloudspace, no login shell);
#   - bare git mirror /srv/git/cloudspace.git, the deploy source: the owner
#     pushes release tags to it from the development checkout
#       git remote add production /srv/git/cloudspace.git
#       git push production v1.0.0
#     (no network credential involved);
#   - /opt/cloudspace: an empty git checkout owned by cloudspace whose
#     origin is the mirror (deploy/deploy.sh fetches and checks out tags);
#   - /opt/cloudspace/.env from deploy/env.production.example when it does
#     not exist yet (mode 600, owner cloudspace; fill it in by hand);
#   - /mnt/hdd/cloudspace/{blobs,tmp/php,import} with the store
#     sentinel, /mnt/hdd/cloudspace-nginx-tmp (root-created, www-data, outside
#     the app-owned tree), and /mnt/backup-usb/cloudspace when mounted;
#   - the php-fpm pool, the nginx site, the systemd units, and enables them;
#   - root-owned copies (root:root) of every script that runs as root:
#       /usr/local/sbin/cloudspace-health.sh       deploy/health.sh (0755)
#       /usr/local/sbin/cloudspace-deploy          deploy/deploy.sh (0700)
#       /usr/local/sbin/cloudspace-rollback        deploy/rollback.sh (0700)
#       /usr/local/sbin/cloudspace-restore-drill   deploy/restore-drill.sh (0700)
#       /usr/local/sbin/cloudspace-manifest-fs     deploy/manifest-fs.sh (0755)
#       /usr/local/sbin/backup-cloudspace.sh       deploy/backup-cloudspace.sh (0700;
#         the root crontab line is added by hand, docs/operations.md)
#     They change only when this script runs again; deploy.sh says when a
#     release ships different ones.
#
# Paths inside directories the cloudspace user owns are created as that
# user; root only creates entries in root-owned parents, so a link planted
# by cloudspace can never make root change the owner or mode of another file.
#
# Requirements (installed by the owner beforehand): php8.3-fpm, nginx,
# postgresql, composer, node/npm, ffmpeg (poppler-utils for PDF thumbnails).
# It refuses to run when /mnt/hdd is not mounted, so nothing is ever created
# in an empty mount point on the system disk.

set -euo pipefail

SRC_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"

APP_USER=cloudspace
APP_HOME=/var/lib/cloudspace
APP_DIR=/opt/cloudspace
MIRROR=/srv/git/cloudspace.git
DATA_MOUNT=/mnt/hdd
DATA_DIR=/mnt/hdd/cloudspace
BACKUP_MOUNT=/mnt/backup-usb
BACKUP_DIR=/mnt/backup-usb/cloudspace
PHP_VERSION=8.3
FPM_SERVICE="php${PHP_VERSION}-fpm"
FPM_POOL_DIR="/etc/php/${PHP_VERSION}/fpm/pool.d"
NGINX_USER=www-data
SENTINEL=.cloudspace-store

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

# as_app <command...>: run as the cloudspace user (from /, which it can enter).
as_app() { runuser -u "$APP_USER" -- env -C / HOME="$APP_HOME" "$@"; }

# --- Pre-checks -------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || die "run it with sudo"

for f in php-fpm/cloudspace.conf nginx/cloudspace.conf health.sh \
    deploy.sh rollback.sh restore-drill.sh backup-cloudspace.sh manifest-fs.sh \
    systemd/cloudspace-queue.service systemd/cloudspace-scheduler.service \
    "systemd/cloudspace-alert@.service" systemd/cloudspace-health.service \
    systemd/cloudspace-health.timer systemd/php8.3-fpm.service.d/cloudspace.conf \
    env.production.example; do
    [ -f "$SRC_DIR/$f" ] || die "missing $SRC_DIR/$f (run the script from a Tidebox checkout)"
done

mountpoint -q "$DATA_MOUNT" || die "$DATA_MOUNT is not mounted: refusing to create the data directories on the system disk"

# This script runs as root: it must not be read from a file the application
# user can change (that would hand root to whoever controls the application).
self="$(readlink -f -- "${BASH_SOURCE[0]}")"
case "$self" in
    "$APP_DIR"/*) die "do not run $self as root: run deploy/install.sh from your own checkout, not from $APP_DIR" ;;
esac
if id "$APP_USER" >/dev/null 2>&1; then
    for p in "$self" "$SRC_DIR"; do
        if runuser -u "$APP_USER" -- test -w "$p" 2>/dev/null; then
            die "$p can be changed by $APP_USER: run deploy/install.sh from your own checkout"
        fi
    done
fi

missing=()
for cmd in php git composer npm nginx curl python3 runuser; do
    command -v "$cmd" >/dev/null 2>&1 || missing+=("$cmd")
done
[ -x "/usr/sbin/php-fpm${PHP_VERSION}" ] || missing+=("php${PHP_VERSION}-fpm")
[ "${#missing[@]}" -eq 0 ] || die "not installed: ${missing[*]}"

# nginx must be able to bind 127.0.0.1:8000 (the port tailscale serve
# targets): the development server or the staging site must be gone.
listener="$(ss -ltnpH 'sport = :8000' 2>/dev/null | grep -v '"nginx"' | head -n 1)" || listener=""
[ -z "$listener" ] || die "port 8000 is taken by another program (development server or staging?): $listener"
command -v ffmpeg >/dev/null 2>&1 || warn "ffmpeg is not installed: no video thumbnails or media dates"
command -v pdftoppm >/dev/null 2>&1 || warn "pdftoppm is not installed (apt install poppler-utils): no PDF thumbnails"
[ -x /usr/local/sbin/app-notify.sh ] || warn "/usr/local/sbin/app-notify.sh not found: alerts only reach the journal"

# --- User -------------------------------------------------------------------

if id "$APP_USER" >/dev/null 2>&1; then
    say "user $APP_USER exists"
else
    say "creating system user $APP_USER"
    useradd --system --user-group --home-dir "$APP_HOME" --create-home --shell /usr/sbin/nologin "$APP_USER"
fi
install -d -m 750 -o "$APP_USER" -g "$APP_USER" "$APP_HOME"

# --- Bare mirror --------------------------------------------------------------

# Owned by the person who pushes (the sudo caller), readable by everybody.
PUSHER="${SUDO_USER:-root}"
if [ -d "$MIRROR" ]; then
    say "mirror $MIRROR exists"
else
    say "creating the bare mirror $MIRROR (owner $PUSHER)"
    install -d -m 755 "$(dirname "$MIRROR")"
    git init --bare --quiet "$MIRROR"
    chown -R "$PUSHER": "$MIRROR"
    chmod -R go+rX "$MIRROR"
fi
# The mirror belongs to another user: tell git (of the cloudspace user only)
# that this is expected.
if ! as_app git config --global --get-all safe.directory 2>/dev/null | grep -qxF "$MIRROR"; then
    as_app git config --global --add safe.directory "$MIRROR"
fi

# --- Application checkout -----------------------------------------------------

install -d -m 755 -o "$APP_USER" -g "$APP_USER" "$APP_DIR"
if [ -d "$APP_DIR/.git" ]; then
    say "$APP_DIR is a git checkout"
else
    say "initialising $APP_DIR (origin $MIRROR)"
    as_app git -C "$APP_DIR" init --quiet
fi
if as_app git -C "$APP_DIR" remote get-url origin >/dev/null 2>&1; then
    as_app git -C "$APP_DIR" remote set-url origin "$MIRROR"
else
    as_app git -C "$APP_DIR" remote add origin "$MIRROR"
fi
# Directories 755 and files 644 so nginx (www-data) reads public/ and the
# build output; storage and bootstrap/cache stay private to cloudspace.
# Done as cloudspace (it owns the tree): root's chmod would follow a
# symbolic link planted in it.
if [ -f "$APP_DIR/artisan" ]; then
    as_app find "$APP_DIR" -path "$APP_DIR/.git" -prune -o -path "$APP_DIR/storage" -prune \
        -o -path "$APP_DIR/bootstrap/cache" -prune -o -path "$APP_DIR/node_modules" -prune \
        -o -path "$APP_DIR/vendor" -prune -o -type d -exec chmod 755 {} + 2>/dev/null || true
    as_app chmod -R go-w "$APP_DIR" 2>/dev/null || true
    for d in storage bootstrap/cache; do
        [ -d "$APP_DIR/$d" ] && [ ! -L "$APP_DIR/$d" ] && as_app chmod 750 "$APP_DIR/$d"
    done
fi

ENV_FILE="$APP_DIR/.env"
[ ! -L "$ENV_FILE" ] || die "$ENV_FILE is a symbolic link: replace it with the real file first"
if [ -e "$ENV_FILE" ]; then
    say "$ENV_FILE exists (left as it is)"
    # -h: never follow a link (checked above, re-checked by chown itself).
    chown -h "$APP_USER":"$APP_USER" "$ENV_FILE"
else
    say "creating $ENV_FILE from env.production.example: fill in DB_PASSWORD and APP_URL"
    # Written by cloudspace itself (noclobber: never over an existing entry).
    as_app sh -c 'set -C; umask 077; cat > "$1"' sh "$ENV_FILE" < "$SRC_DIR/env.production.example"
fi
as_app chmod 600 "$ENV_FILE"

# --- Data directories -----------------------------------------------------------

say "data directories under $DATA_DIR"
# $DATA_DIR itself sits in $DATA_MOUNT, which cloudspace cannot write;
# everything inside it is created by cloudspace (it owns $DATA_DIR), so
# root never follows a link planted there. 711: nginx must traverse it without
# listing anything.
[ ! -L "$DATA_DIR" ] || die "$DATA_DIR is a symbolic link"
install -d -m 711 -o "$APP_USER" -g "$APP_USER" "$DATA_DIR"
as_app install -d -m 711 "$DATA_DIR/tmp"
as_app install -d -m 750 "$DATA_DIR/blobs" "$DATA_DIR/tmp/php" "$DATA_DIR/import"

# nginx body temp lives OUTSIDE $DATA_DIR, directly in $DATA_MOUNT (root-owned,
# not writable by cloudspace), so root never creates or chowns anything inside
# a directory the app user controls. Same disk as the blobs, so large chunked
# request bodies do not land on the system NVMe.
NGINX_TMP="$DATA_MOUNT/cloudspace-nginx-tmp"
# The app user must not be able to create or swap entries in $DATA_MOUNT: it
# may be owned by root or by the admin account (on this host /mnt/hdd belongs
# to the owner's login, who has sudo anyway), never by $APP_USER, and must not
# be writable by group or others.
[ "$(stat -c %U -- "$DATA_MOUNT")" != "$APP_USER" ] || die "$DATA_MOUNT must not be owned by $APP_USER"
[ $(( 8#$(stat -c %a -- "$DATA_MOUNT") & 8#022 )) -eq 0 ] \
    || die "$DATA_MOUNT is writable by group or others: chmod go-w $DATA_MOUNT first"
if [ -L "$NGINX_TMP" ]; then
    die "$NGINX_TMP is a symbolic link: remove it and run this script again"
elif [ ! -e "$NGINX_TMP" ]; then
    mkdir -m 700 -- "$NGINX_TMP"
    chown -h "$NGINX_USER":"$NGINX_USER" -- "$NGINX_TMP"
elif [ ! -d "$NGINX_TMP" ]; then
    die "$NGINX_TMP exists but is not a directory"
fi
[ "$(stat -c '%U %a' -- "$NGINX_TMP")" = "$NGINX_USER 700" ] || die "$NGINX_TMP has the wrong owner or mode"

if ! as_app test -f "$DATA_DIR/blobs/$SENTINEL"; then
    as_app sh -c 'set -C; umask 027; printf "Tidebox blob store. Created %s by deploy/install.sh.\n" "$2" > "$1"' \
        sh "$DATA_DIR/blobs/$SENTINEL" "$(date -u +%FT%TZ)"
fi

if mountpoint -q "$BACKUP_MOUNT"; then
    install -d -m 750 -o "$APP_USER" -g "$APP_USER" "$BACKUP_DIR"
    say "backup directory $BACKUP_DIR"
else
    warn "$BACKUP_MOUNT is not mounted: create $BACKUP_DIR (owner $APP_USER, 750) once it is"
fi

# --- php-fpm, nginx, systemd -------------------------------------------------

say "php-fpm pool $FPM_POOL_DIR/cloudspace.conf"
install -m 644 -o root -g root "$SRC_DIR/php-fpm/cloudspace.conf" "$FPM_POOL_DIR/cloudspace.conf"
"/usr/sbin/php-fpm${PHP_VERSION}" -t >/dev/null 2>&1 || { "/usr/sbin/php-fpm${PHP_VERSION}" -t; die "php-fpm configuration test failed"; }

say "nginx site /etc/nginx/sites-available/cloudspace"
install -m 644 -o root -g root "$SRC_DIR/nginx/cloudspace.conf" /etc/nginx/sites-available/cloudspace
ln -sfn /etc/nginx/sites-available/cloudspace /etc/nginx/sites-enabled/cloudspace
nginx -t 2>&1 | tail -n 2 || true
nginx -t >/dev/null 2>&1 || die "nginx configuration test failed (another site on 127.0.0.1:8000?)"

say "root scripts in /usr/local/sbin (root-owned copies)"
install -m 755 -o root -g root "$SRC_DIR/health.sh" /usr/local/sbin/cloudspace-health.sh
install -m 700 -o root -g root "$SRC_DIR/deploy.sh" /usr/local/sbin/cloudspace-deploy
install -m 700 -o root -g root "$SRC_DIR/rollback.sh" /usr/local/sbin/cloudspace-rollback
install -m 700 -o root -g root "$SRC_DIR/restore-drill.sh" /usr/local/sbin/cloudspace-restore-drill
install -m 700 -o root -g root "$SRC_DIR/backup-cloudspace.sh" /usr/local/sbin/backup-cloudspace.sh
install -m 755 -o root -g root "$SRC_DIR/manifest-fs.sh" /usr/local/sbin/cloudspace-manifest-fs

say "systemd units"
for unit in cloudspace-queue.service cloudspace-scheduler.service "cloudspace-alert@.service" \
    cloudspace-health.service cloudspace-health.timer; do
    install -m 644 -o root -g root "$SRC_DIR/systemd/$unit" "/etc/systemd/system/$unit"
done
install -d -m 755 "/etc/systemd/system/${FPM_SERVICE}.service.d"
install -m 644 -o root -g root "$SRC_DIR/systemd/php8.3-fpm.service.d/cloudspace.conf" \
    "/etc/systemd/system/${FPM_SERVICE}.service.d/cloudspace.conf"
systemctl daemon-reload

systemctl enable --quiet "$FPM_SERVICE" nginx
systemctl reload-or-restart "$FPM_SERVICE"
systemctl reload nginx

# The queue, the scheduler and the health timer need a deployed release.
systemctl enable --quiet cloudspace-queue.service cloudspace-scheduler.service cloudspace-health.timer
if [ -f "$APP_DIR/artisan" ] && [ -d "$APP_DIR/vendor" ]; then
    systemctl restart cloudspace-queue.service cloudspace-scheduler.service
    systemctl start cloudspace-health.timer
    say "queue, scheduler and health timer (re)started"
else
    say "queue, scheduler and health timer are enabled; deploy/deploy.sh starts them after the first deploy"
fi

cat <<EOF

Done. Next steps:
  1. Fill in $APP_DIR/.env (sudoedit $APP_DIR/.env, never print it): APP_URL, DB_*.
  2. From the development checkout:
       git remote add production $MIRROR   # once
       git push production <tag>
  3. sudo cloudspace-deploy <tag> --first-run
     (later deploys: sudo cloudspace-deploy <tag>; never run the scripts
      inside $APP_DIR/deploy as root)
  4. Backups (docs/operations.md, "Backups"): the root crontab line for
     /usr/local/sbin/backup-cloudspace.sh and the restic diff.
EOF
