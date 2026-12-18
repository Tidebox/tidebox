#!/usr/bin/env bash
# Roll Tidebox back to an earlier release.
#
#   sudo cloudspace-rollback <previous-tag> [<predeploy dump>] [--yes]
#
# Run as root from the root-owned copy /usr/local/sbin/cloudspace-rollback
# installed by deploy/install.sh (or from the owner's own checkout), never
# from /opt/cloudspace: the script refuses to run from a file the
# application user can change. Everything that touches the application,
# pg_restore and psql included, runs as the "cloudspace" user.
#
# Without a dump only the code goes back: right when the failed release ran
# no migration (deploy.sh says which command to use). With a dump, the
# database is also restored to the moment before the failed deploy
# (pg_restore --clean --if-exists), which is required when a migration ran:
# the old code does not know the new schema.
#
# Restoring a dump replaces every row written since that dump: files
# uploaded after it stay on disk but lose their entry (tidebox:fsck
# --orphans lists them). The script asks before doing it unless --yes.
#
# Steps: maintenance mode, checkout <previous-tag>, composer install, npm ci,
# npm run build, [pg_restore], optimize, reload php-fpm, restart the queue
# and the scheduler, up, tidebox:fsck --quick, tidebox:doctor, smoke
# test (as cloudspace).
#
# Exit code: 0 when the rollback went through and the checks after it
# passed, 1 when a step failed, 3 when the rollback went through but fsck,
# doctor or the smoke test reported a problem.

set -euo pipefail

APP_USER=cloudspace
APP_HOME=/var/lib/cloudspace
APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
FPM_SERVICE=php8.3-fpm
# Root-owned log (see deploy.sh).
DEPLOY_LOG=/var/log/cloudspace-deploys.log
SBIN=/usr/local/sbin

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

usage() {
    echo "usage: sudo $(basename -- "$0") <previous-tag> [<predeploy dump>] [--yes]" >&2
    exit 2
}

TAG=""
DUMP=""
YES=0
for arg in "$@"; do
    case "$arg" in
        --yes|-y) YES=1 ;;
        -h|--help) usage ;;
        -*) echo "unknown option $arg" >&2; usage ;;
        *)
            if [ -z "$TAG" ]; then TAG="$arg"
            elif [ -z "$DUMP" ]; then DUMP="$arg"
            else usage
            fi
            ;;
    esac
done
[ -n "$TAG" ] || usage

as_app() {
    runuser -u "$APP_USER" -- env -C "$APP_DIR" HOME="$APP_HOME" \
        COMPOSER_HOME="$APP_HOME/.composer" npm_config_cache="$APP_HOME/.npm" \
        PATH=/usr/local/bin:/usr/bin:/bin "$@"
}
artisan() { as_app php artisan "$@"; }

log_deploy() {
    (umask 027; printf '%s\n' "$1" >> "$DEPLOY_LOG") 2>/dev/null || warn "could not write $DEPLOY_LOG"
}

# The file this root script is read from must not be writable by the
# application user (see deploy.sh).
refuse_untrusted_self() {
    local self dir
    self="$(readlink -f -- "${BASH_SOURCE[0]}")"
    dir="$(dirname -- "$self")"
    case "$self" in
        "$APP_DIR"/*) die "do not run $self as root: it belongs to the application tree. Use sudo $SBIN/cloudspace-rollback (installed by deploy/install.sh from your own checkout)" ;;
    esac
    if runuser -u "$APP_USER" -- test -w "$self" 2>/dev/null || runuser -u "$APP_USER" -- test -w "$dir" 2>/dev/null; then
        die "$self can be changed by $APP_USER: refusing to run it as root"
    fi
}

# pg <program> <args...>: a PostgreSQL client as the cloudspace user, with
# the application's credentials. The password travels in the environment
# only (never on a command line); PG_* are read from the configuration of
# the checked-out release.
pg() {
    local program="$1"
    shift
    (
        export PGPASSWORD="$PG_PASS" PGCONNECT_TIMEOUT=15
        as_app "$program" -h "${PG_HOST:-127.0.0.1}" -p "${PG_PORT:-5432}" -U "$PG_USER" "$@"
    )
}

app_config() {
    as_app php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $value = config($argv[1]);
        echo is_scalar($value) ? (string) $value : "";
    ' "$1"
}

# --- Pre-checks -------------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || die "run it with sudo"
id "$APP_USER" >/dev/null 2>&1 || die "user $APP_USER does not exist"
refuse_untrusted_self
[ -d "$APP_DIR/.git" ] || die "$APP_DIR is not a git checkout"

as_app git fetch --quiet --force --prune --tags origin || warn "could not fetch from the mirror; using the tags already here"
TARGET="$(as_app git rev-parse -q --verify "refs/tags/${TAG}^{commit}")" \
    || TARGET="$(as_app git rev-parse -q --verify "${TAG}^{commit}")" \
    || die "$TAG is neither a tag nor a commit of $APP_DIR"

CURRENT="$(as_app git describe --tags --exact-match HEAD 2>/dev/null)" || CURRENT="$(as_app git rev-parse --short HEAD)"

if [ -n "$DUMP" ]; then
    DUMP="$(readlink -f -- "$DUMP")" || die "dump not found"
    [ -f "$DUMP" ] || die "dump $DUMP not found"
    command -v pg_restore >/dev/null 2>&1 || die "pg_restore is not installed"
    # pg_restore runs as cloudspace: the dump must be readable by it (the
    # predeploy dumps in the backup directory are).
    as_app test -r "$DUMP" || die "$DUMP is not readable by $APP_USER (sudo chown $APP_USER: \"$DUMP\")"
    DRIVER="$(app_config database.default)"
    [ "$DRIVER" = "pgsql" ] || die "the database connection is \"$DRIVER\": only PostgreSQL dumps are restored by this script (see docs/RESTORE.md)"
    as_app pg_restore --list -- "$DUMP" >/dev/null 2>&1 || die "$DUMP is not a pg_dump custom-format archive"

    if [ "$YES" -ne 1 ]; then
        echo
        echo "This restores the database from"
        echo "  $DUMP ($(date -u -r "$DUMP" +'%F %T UTC'))"
        echo "Every change since then is lost (uploads keep their bytes on disk but lose their entry)."
        read -r -p "Type ROLLBACK to go on: " answer || answer=""
        [ "$answer" = "ROLLBACK" ] || die "cancelled, nothing changed"
    fi
fi

say "rolling back from $CURRENT to $TAG ($TARGET)${DUMP:+ with the database from $DUMP}"

STEP="start"
on_error() {
    local code=$?
    trap - ERR
    warn "rollback failed during: $STEP (exit $code); the site is in maintenance mode"
    log_deploy "$(printf '%s ROLLBACK FAILED %s -> %s at "%s"' "$(date -u +%FT%TZ)" "$CURRENT" "$TAG" "$STEP")"
    exit "$code"
}
trap on_error ERR

STEP="artisan down"
artisan down --retry=60 --refresh=30 || warn "could not enter maintenance mode (continuing)"

# The queue must not run jobs against a database being replaced.
STEP="stop queue and scheduler"
systemctl stop cloudspace-queue.service cloudspace-scheduler.service

STEP="git checkout"
as_app git -c advice.detachedHead=false checkout --quiet --force "$TARGET"
# Caches of the release being left must not be read by the commands below.
as_app rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php
STEP="composer install"
as_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
STEP="npm ci"
as_app npm ci --no-audit --no-fund --loglevel=error
STEP="npm run build"
as_app npm run build

if [ -n "$DUMP" ]; then
    STEP="pg_restore"
    say "restoring the database"
    # Cached config of the failed release must not be read by app_config.
    artisan config:clear >/dev/null
    PG_HOST="$(app_config database.connections.pgsql.host)"
    PG_PORT="$(app_config database.connections.pgsql.port)"
    PG_NAME="$(app_config database.connections.pgsql.database)"
    PG_USER="$(app_config database.connections.pgsql.username)"
    PG_PASS="$(app_config database.connections.pgsql.password)"
    [ -n "$PG_NAME" ] && [ -n "$PG_USER" ] || die "database name or user missing in the configuration"
    pg pg_restore --clean --if-exists --no-owner --no-privileges \
        --single-transaction --exit-on-error -d "$PG_NAME" -- "$DUMP"

    # Tables the failed release created are not in the dump and survive
    # --clean; the next deploy of that release would trip over them.
    dump_tables="$(as_app pg_restore --list -- "$DUMP" | awk '$4 == "TABLE" && $5 == "public" {print $6}')" || dump_tables=""
    extra=""
    if [ -n "$dump_tables" ]; then
        extra="$(pg psql -X -A -t -d "$PG_NAME" \
            -c "select tablename from pg_tables where schemaname = 'public' order by 1" 2>/dev/null \
            | grep -vxF -f <(printf '%s\n' "$dump_tables") || true)"
    fi
    unset PG_PASS
    if [ -n "$extra" ]; then
        warn "tables not in the dump (created by the release rolled back): $(echo "$extra" | paste -sd ' ' -)"
        warn "they hold no data the old release uses; drop them before deploying that release again"
    fi
fi

STEP="optimize"
artisan optimize
STEP="reload php-fpm"
systemctl reload "$FPM_SERVICE"
STEP="start queue and scheduler"
systemctl start cloudspace-queue.service cloudspace-scheduler.service
STEP="artisan up"
artisan up

trap - ERR
log_deploy "$(printf '%s ROLLBACK OK %s -> %s%s' "$(date -u +%FT%TZ)" "$CURRENT" "$TAG" "${DUMP:+ dump=$DUMP}")"

CHECKS_OK=1
say "integrity check (tidebox:fsck --quick)"
artisan tidebox:fsck --quick || { CHECKS_OK=0; warn "fsck found problems: see its report above and the Backups page"; }
artisan tidebox:doctor || { CHECKS_OK=0; warn "tidebox:doctor reports failures (above)"; }
# Part of the release (application-owned): run as cloudspace, exit code only.
as_app env TIDEBOX_DIR="$APP_DIR" bash deploy/smoke.sh || { CHECKS_OK=0; warn "smoke test failed (above)"; }

say "rolled back to $TAG"
if [ "$CHECKS_OK" -ne 1 ]; then
    warn "the rollback went through but a check failed (above)"
    exit 3
fi
