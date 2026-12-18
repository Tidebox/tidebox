#!/usr/bin/env bash
# Deploy a release tag of Tidebox to /opt/cloudspace.
#
#   sudo cloudspace-deploy <tag> [--first-run] [--ignore-window]
#
# Run as root (sudo) from the root-owned copy /usr/local/sbin/cloudspace-deploy
# that deploy/install.sh installs (or from the owner's own development
# checkout), NEVER as /opt/cloudspace/deploy/deploy.sh: that tree belongs to
# the "cloudspace" user, and a root script read from it would let whoever can
# write the application run code as root (the script refuses to start then).
# Every step that touches the application runs as the "cloudspace" user,
# never as root: composer's post-autoload-dump and the Wayfinder Vite plugin
# both call artisan and would leave root-owned files in storage/ and
# bootstrap/cache, and the smoke test of the release runs as that user too
# (only its exit code is read).
#
# Steps:
#   1. pre-checks: tag given, outside the 01:00-02:30 UTC backup window, no
#      import running, data volume mounted, .env present;
#   2. fetch the tags from the mirror /srv/git/cloudspace.git, verify <tag>;
#   3. maintenance mode (php artisan down) BEFORE the code changes, so no
#      request ever runs half old, half new code;
#   4. checkout, composer install --no-dev, npm ci, npm run build;
#   5. database dump: tidebox:backup --label=predeploy (abort when it
#      fails; skipped only with --first-run, when there is nothing to dump);
#   6. migrate --force, optimize;
#   7. reload php-fpm (opcache.validate_timestamps is 0), restart the queue
#      and the scheduler, php artisan up;
#   8. fail when anything under storage/ or bootstrap/cache is not owned by
#      cloudspace; tidebox:doctor; deploy/smoke.sh (as cloudspace).
#
# Every deploy is logged in /var/log/cloudspace-deploys.log (root-owned:
# previous and new revision, predeploy dump) with the rollback command.
# When the release ships root scripts (deploy, rollback, restore drill,
# backup, health) that differ from the installed copies, the script says so:
# review the change and run deploy/install.sh again from your own checkout.
#
# When a step fails the site stays in maintenance mode and the script says
# how to roll back.

set -euo pipefail

APP_USER=cloudspace
APP_HOME=/var/lib/cloudspace
APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
DATA_MOUNT=/mnt/hdd
FPM_SERVICE=php8.3-fpm
# Root-owned: never append as root to a file in a directory the application
# user controls (a planted symlink would redirect the write).
DEPLOY_LOG=/var/log/cloudspace-deploys.log
SBIN=/usr/local/sbin

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

usage() {
    echo "usage: sudo $(basename -- "$0") <tag> [--first-run] [--ignore-window]" >&2
    exit 2
}

TAG=""
FIRST_RUN=0
IGNORE_WINDOW=0
for arg in "$@"; do
    case "$arg" in
        --first-run) FIRST_RUN=1 ;;
        --ignore-window) IGNORE_WINDOW=1 ;;
        -h|--help) usage ;;
        -*) echo "unknown option $arg" >&2; usage ;;
        *) [ -z "$TAG" ] || usage; TAG="$arg" ;;
    esac
done
[ -n "$TAG" ] || usage

# as_app <command...>: run in $APP_DIR as the cloudspace user.
as_app() {
    runuser -u "$APP_USER" -- env -C "$APP_DIR" HOME="$APP_HOME" \
        COMPOSER_HOME="$APP_HOME/.composer" npm_config_cache="$APP_HOME/.npm" \
        PATH=/usr/local/bin:/usr/bin:/bin "$@"
}
artisan() { as_app php artisan "$@"; }

# log_deploy <line>: one line in the root-owned deploy log.
log_deploy() {
    (umask 027; printf '%s\n' "$1" >> "$DEPLOY_LOG") 2>/dev/null || warn "could not write $DEPLOY_LOG"
}

# refuse_untrusted_self: this script runs as root, so the file it is read
# from (and its directory) must not be writable by the application user.
refuse_untrusted_self() {
    local self dir
    self="$(readlink -f -- "${BASH_SOURCE[0]}")"
    dir="$(dirname -- "$self")"
    case "$self" in
        "$APP_DIR"/*) die "do not run $self as root: it belongs to the application tree. Use sudo $SBIN/cloudspace-deploy (installed by deploy/install.sh from your own checkout)" ;;
    esac
    if runuser -u "$APP_USER" -- test -w "$self" 2>/dev/null || runuser -u "$APP_USER" -- test -w "$dir" 2>/dev/null; then
        die "$self can be changed by $APP_USER: refusing to run it as root"
    fi
}

# check_root_copies: tell when the release ships root scripts that differ
# from the installed root-owned copies (they are only ever replaced by
# deploy/install.sh, run by the owner from his own checkout).
check_root_copies() {
    local pair src dst stale=()
    for pair in deploy.sh:cloudspace-deploy rollback.sh:cloudspace-rollback \
        restore-drill.sh:cloudspace-restore-drill backup-cloudspace.sh:backup-cloudspace.sh \
        manifest-fs.sh:cloudspace-manifest-fs health.sh:cloudspace-health.sh; do
        src="$APP_DIR/deploy/${pair%%:*}"
        dst="$SBIN/${pair#*:}"
        [ -f "$src" ] && [ -f "$dst" ] || continue
        cmp -s -- "$src" "$dst" || stale+=("${pair#*:}")
    done
    if [ "${#stale[@]}" -gt 0 ]; then
        warn "this release ships different root scripts than the installed copies in $SBIN: ${stale[*]}"
        warn "review them (git diff in your checkout), then run: sudo deploy/install.sh   (from your own checkout at $TAG, never from $APP_DIR)"
    fi
}

# app_config <key>: one configuration value of the checked-out release,
# read in a PHP process of its own (nothing else of .env is printed).
app_config() {
    as_app php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo (string) config($argv[1]);
    ' "$1"
}

# --- 1. Pre-checks ------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || die "run it with sudo"
id "$APP_USER" >/dev/null 2>&1 || die "user $APP_USER does not exist (run deploy/install.sh first)"
refuse_untrusted_self
[ -d "$APP_DIR/.git" ] || die "$APP_DIR is not a git checkout (run deploy/install.sh first)"
[ -f "$APP_DIR/.env" ] || die "$APP_DIR/.env is missing (deploy/env.production.example)"
mountpoint -q "$DATA_MOUNT" || die "$DATA_MOUNT is not mounted"

now_hm=$((10#$(date -u +%H%M)))
if [ "$IGNORE_WINDOW" -eq 0 ] && [ "$now_hm" -ge 100 ] && [ "$now_hm" -lt 230 ]; then
    die "01:00-02:30 UTC is the backup window (database dump, restic): deploy later or pass --ignore-window"
fi
if pgrep -u "$APP_USER" -f 'artisan tidebox:import' >/dev/null 2>&1; then
    die "an import (tidebox:import) is running: deploy after it finished"
fi

# --- 2. Fetch -----------------------------------------------------------------

say "fetching tags from the mirror"
as_app git fetch --quiet --force --prune --tags origin
TARGET="$(as_app git rev-parse -q --verify "refs/tags/${TAG}^{commit}")" || die "tag $TAG not found in the mirror (git push production $TAG)"

PREVIOUS="$(as_app git rev-parse -q --verify HEAD 2>/dev/null)" || PREVIOUS=""
PREVIOUS_NAME=""
if [ -n "$PREVIOUS" ]; then
    PREVIOUS_NAME="$(as_app git describe --tags --exact-match "$PREVIOUS" 2>/dev/null)" || PREVIOUS_NAME="$PREVIOUS"
fi
if [ "$FIRST_RUN" -eq 0 ] && [ ! -f "$APP_DIR/artisan" ]; then
    die "nothing is deployed yet: use --first-run"
fi

say "deploying $TAG ($TARGET)${PREVIOUS_NAME:+, current $PREVIOUS_NAME}"

DOWN=0
STEP="start"
DUMP=""
on_error() {
    local code=$?
    trap - ERR
    echo >&2
    warn "deploy of $TAG failed during: $STEP (exit $code)"
    if [ "$DOWN" -eq 1 ]; then
        warn "the site is still in maintenance mode"
        if [ -n "$PREVIOUS_NAME" ]; then
            if [ "${MIGRATED:-0}" -eq 1 ] && [ -n "$DUMP" ]; then
                warn "roll back with: sudo $SBIN/cloudspace-rollback $PREVIOUS_NAME $DUMP"
                warn "(migrations of $TAG may have run: the dump restores the database as it was before)"
            else
                warn "roll back with: sudo $SBIN/cloudspace-rollback $PREVIOUS_NAME"
            fi
        fi
        warn "or fix the problem and run this deploy again"
    fi
    log_deploy "$(printf '%s FAILED %s -> %s at "%s"%s' "$(date -u +%FT%TZ)" "${PREVIOUS_NAME:-none}" "$TAG" "$STEP" "${DUMP:+ dump=$DUMP}")"
    exit "$code"
}
trap on_error ERR

# --- 3. Maintenance mode ------------------------------------------------------

if [ -f "$APP_DIR/artisan" ] && [ -d "$APP_DIR/vendor" ]; then
    STEP="artisan down"
    # --retry: clients see a 503 with Retry-After instead of an error.
    artisan down --retry=60 --refresh=30 || warn "could not enter maintenance mode (continuing)"
    DOWN=1
fi

# --- 4. Code and build ----------------------------------------------------------

STEP="git checkout"
as_app git -c advice.detachedHead=false checkout --quiet --force "$TARGET"
# The cached config, routes and events belong to the previous release: the
# commands below must read the new code's (optimize rebuilds them).
as_app rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php

STEP="composer install"
as_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress

if [ "$FIRST_RUN" -eq 1 ] && ! as_app grep -qE '^APP_KEY=.+' .env; then
    STEP="key:generate"
    artisan key:generate --force --no-interaction >/dev/null
    say "APP_KEY generated: copy it from $APP_DIR/.env into the password manager NOW (backups are useless without it)"
fi

# Laravel's own directories (git keeps only their .gitignore files).
STEP="storage directories"
as_app mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
# As cloudspace, not root: root's chmod would follow a planted symlink.
as_app chmod 750 storage bootstrap/cache

if [ "$DOWN" -eq 0 ]; then
    # First deploy: the site was never up, keep it closed until the end.
    STEP="artisan down"
    artisan down --retry=60 --refresh=30 || true
    DOWN=1
fi

STEP="npm ci"
as_app npm ci --no-audit --no-fund --loglevel=error
STEP="npm run build"
as_app npm run build

# --- 5. Database dump -----------------------------------------------------------

if [ "$FIRST_RUN" -eq 1 ]; then
    say "first run: no predeploy dump"
else
    STEP="tidebox:backup --label=predeploy"
    say "database dump before migrating"
    BACKUP_DIR="$(app_config tidebox.backup.path 2>/dev/null)" || BACKUP_DIR=""
    marker="$(mktemp)"
    artisan tidebox:backup --label=predeploy
    if [ -n "$BACKUP_DIR" ] && [ -d "$BACKUP_DIR" ]; then
        DUMP="$(find "$BACKUP_DIR" -type f -name 'cloudspace-db-*-predeploy.dump' -newer "$marker" -printf '%T@ %p\n' 2>/dev/null | sort -nr | head -n 1 | cut -d' ' -f2-)" || DUMP=""
    fi
    rm -f -- "$marker"
    if [ -n "$DUMP" ]; then
        say "predeploy dump: $DUMP"
    else
        warn "the dump was written but could not be located; see Settings > Backups"
    fi
fi

# --- 6. Migrate and cache -----------------------------------------------------------

STEP="migrate"
# migrate:status --pending=1 exits 1 while something is pending.
MIGRATED=0
artisan migrate:status --pending=1 >/dev/null 2>&1 || MIGRATED=1
artisan migrate --force --no-interaction
STEP="optimize"
artisan optimize

# --- 7. Restart -------------------------------------------------------------------

STEP="reload php-fpm"
# validate_timestamps=0: the new code is only seen after a reload.
systemctl reload "$FPM_SERVICE"
STEP="restart queue and scheduler"
systemctl restart cloudspace-queue.service cloudspace-scheduler.service
systemctl enable --now --quiet cloudspace-health.timer

STEP="artisan up"
artisan up
DOWN=0

# --- 8. Checks -------------------------------------------------------------------

STEP="ownership check"
wrong="$(find "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" ! -user "$APP_USER" -print -quit 2>/dev/null)" || true
if [ -n "$wrong" ]; then
    die "files under storage/ or bootstrap/cache are not owned by $APP_USER (first: $wrong); fix with: sudo chown -R $APP_USER: $APP_DIR/storage $APP_DIR/bootstrap/cache"
fi

STEP="tidebox:doctor"
if [ "$FIRST_RUN" -eq 1 ]; then
    artisan tidebox:doctor --first-run
else
    artisan tidebox:doctor
fi

STEP="smoke test"
# The smoke test is part of the release (application-owned): it runs as
# cloudspace and only its exit code is used here.
as_app env TIDEBOX_DIR="$APP_DIR" bash deploy/smoke.sh

trap - ERR
log_deploy "$(printf '%s OK %s -> %s (%s) migrated=%s%s' "$(date -u +%FT%TZ)" "${PREVIOUS_NAME:-none}" "$TAG" "$TARGET" "$MIGRATED" "${DUMP:+ dump=$DUMP}")"
say "deployed $TAG"
check_root_copies
if [ -n "$PREVIOUS_NAME" ]; then
    if [ "$MIGRATED" -eq 1 ] && [ -n "$DUMP" ]; then
        say "roll back with: sudo $SBIN/cloudspace-rollback $PREVIOUS_NAME $DUMP"
    else
        say "roll back with: sudo $SBIN/cloudspace-rollback $PREVIOUS_NAME"
    fi
fi
exit 0
