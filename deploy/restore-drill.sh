#!/usr/bin/env bash
# Tidebox restore drill: proves that last night's backup can be restored.
#
#   sudo cloudspace-restore-drill [--dump FILE] [--samples 20] [--max-size-mb 256]
#                                 [--snapshot latest] [--no-blobs] [--keep]
#                                 [--work DIR]
#
# Installed by deploy/install.sh as /usr/local/sbin/cloudspace-restore-drill
# (root:root 0700). Run as root (it needs the postgres superuser to create
# and drop the scratch database, and root's restic credentials), never from
# /opt/cloudspace. Nothing it does touches the live database or the store:
#
#   1. restores the newest dump of <TIDEBOX_BACKUP_PATH>/db (or --dump)
#      into a NEW scratch database "cloudspace_drill_<UTC time>", owned by
#      the application's role. pg_restore and psql run as the cloudspace
#      user with the application's own credentials: the dump is data the
#      application wrote, and it is never replayed with superuser rights;
#   2. prints the row counts of the restored database next to the counts in
#      the dump's manifest (users, files, file_versions, shares, ...);
#   3. picks --samples random blobs (at most --max-size-mb each) that the
#      restored database refers to, restores exactly those paths with
#      restic from --snapshot into a root-only scratch directory and
#      compares their size and SHA-256 with the database;
#   4. drops the scratch database and deletes the scratch directory (also
#      when something fails; --keep leaves both for inspection).
#
# restic: the repository settings are read from /etc/cloudspace-restic.env
# when it exists (root-owned, not writable by anybody else; plain
# KEY=value lines):
#
#   RESTIC_REPOSITORY=rclone:t1700
#   RESTIC_PASSWORD_FILE=/root/.config/restic-t1700.pass
#   RESTIC_RCLONE_PROGRAM="ssh -i /root/.ssh/restic_t1700 -o BatchMode=yes restic@<t1700 address>"
#
# Without that file the values of /usr/local/sbin/backup-restic-t1700.sh are
# assumed, with the host "t1700" (set RESTIC_T1700_HOST to its tailnet
# address when the name does not resolve). The restore uses --no-lock, so it
# never blocks the nightly backup or a "restic check".
#
# The result line at the end can be pasted into the table at the end of
# docs/RESTORE.md. Exit code 0 = every check passed, 1 = a check failed or
# the drill could not run.

set -Eeuo pipefail
umask 077

APP_USER="${TIDEBOX_USER:-${CLOUDSPACE_USER:-cloudspace}}"
APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
APP_HOME="$(getent passwd "$APP_USER" | cut -d: -f6 || true)"
APP_HOME="${APP_HOME:-/var/lib/cloudspace}"
SBIN=/usr/local/sbin
RESTIC_ENV="${TIDEBOX_RESTIC_ENV:-${CLOUDSPACE_RESTIC_ENV:-/etc/cloudspace-restic.env}}"
COUNT_TABLES=(users files file_versions shares upload_sessions app_passwords devices passkeys)

DUMP=""
SAMPLES=20
MAX_MB=256
SNAPSHOT=latest
BLOBS=1
KEEP=0
WORK_PARENT=/var/tmp

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }
usage() {
    sed -n '2,8p' "$0" >&2
    exit 2
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dump) DUMP="${2:?--dump needs a file}"; shift 2 ;;
        --dump=*) DUMP="${1#--dump=}"; shift ;;
        --samples) SAMPLES="${2:?--samples needs a number}"; shift 2 ;;
        --samples=*) SAMPLES="${1#--samples=}"; shift ;;
        --max-size-mb) MAX_MB="${2:?--max-size-mb needs a number}"; shift 2 ;;
        --max-size-mb=*) MAX_MB="${1#--max-size-mb=}"; shift ;;
        --snapshot) SNAPSHOT="${2:?--snapshot needs an id}"; shift 2 ;;
        --snapshot=*) SNAPSHOT="${1#--snapshot=}"; shift ;;
        --work) WORK_PARENT="${2:?--work needs a directory}"; shift 2 ;;
        --work=*) WORK_PARENT="${1#--work=}"; shift ;;
        --no-blobs) BLOBS=0; shift ;;
        --keep) KEEP=1; shift ;;
        -h|--help) sed -n '2,46p' "$0"; exit 0 ;;
        *) echo "unknown argument: $1" >&2; usage ;;
    esac
done

[[ "$SAMPLES" =~ ^[0-9]+$ ]] && [ "$SAMPLES" -le 1000 ] || die "--samples must be a number from 0 to 1000"
[[ "$MAX_MB" =~ ^[0-9]+$ ]] && [ "$MAX_MB" -ge 1 ] || die "--max-size-mb must be a positive number"
[[ "$SNAPSHOT" =~ ^[A-Za-z0-9]+$ ]] || die "--snapshot must be \"latest\" or a snapshot id"
[ "$SAMPLES" -gt 0 ] || BLOBS=0

# --- Pre-checks -------------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || die "run it with sudo"
id "$APP_USER" >/dev/null 2>&1 || die "user $APP_USER does not exist"
id postgres >/dev/null 2>&1 || die "no local postgres user: the drill needs the local PostgreSQL server"

self="$(readlink -f -- "${BASH_SOURCE[0]}")"
case "$self" in
    "$APP_DIR"/*) die "do not run $self as root: use sudo $SBIN/cloudspace-restore-drill (installed by deploy/install.sh)" ;;
esac
if runuser -u "$APP_USER" -- test -w "$self" 2>/dev/null || runuser -u "$APP_USER" -- test -w "$(dirname -- "$self")" 2>/dev/null; then
    die "$self can be changed by $APP_USER: refusing to run it as root"
fi

for cmd in pg_restore psql createdb dropdb runuser python3 sha256sum; do
    command -v "$cmd" >/dev/null 2>&1 || die "$cmd is not installed"
done
[ "$BLOBS" -eq 0 ] || command -v restic >/dev/null 2>&1 || die "restic is not installed (or use --no-blobs)"
[ -f "$APP_DIR/artisan" ] || die "$APP_DIR/artisan not found"

as_app() {
    runuser -u "$APP_USER" -- env -C "$APP_DIR" HOME="$APP_HOME" PATH=/usr/local/bin:/usr/bin:/bin "$@"
}
as_postgres() {
    runuser -u postgres -- env -C / "$@"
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

DRIVER="$(app_config database.default)" || die "the application configuration could not be read"
[ "$DRIVER" = "pgsql" ] || die "the database connection is \"$DRIVER\": this drill restores PostgreSQL dumps (docs/RESTORE.md covers SQLite)"
PG_HOST="$(app_config database.connections.pgsql.host)"
PG_PORT="$(app_config database.connections.pgsql.port)"
PG_USER="$(app_config database.connections.pgsql.username)"
PG_PASS="$(app_config database.connections.pgsql.password)"
[[ "$PG_USER" =~ ^[A-Za-z_][A-Za-z0-9_]{0,62}$ ]] || die "unexpected database role name in the configuration"

# pg <program> <args...>: a PostgreSQL client as cloudspace, with the
# application's role; the password travels in the environment only.
pg() {
    local program="$1"
    shift
    (
        export PGPASSWORD="$PG_PASS" PGCONNECT_TIMEOUT=15
        as_app "$program" -h "${PG_HOST:-127.0.0.1}" -p "${PG_PORT:-5432}" -U "$PG_USER" "$@"
    )
}

# --- The dump -------------------------------------------------------------------------

if [ -z "$DUMP" ]; then
    BACKUP_DIR="$(app_config tidebox.backup.path)"
    [ -n "$BACKUP_DIR" ] || die "tidebox.backup.path is empty"
    DUMP="$(as_app find "$BACKUP_DIR/db" -maxdepth 1 -type f -name 'cloudspace-db-*.dump' -printf '%T@ %p\n' 2>/dev/null \
        | sort -nr | head -n 1 | cut -d' ' -f2-)" || DUMP=""
    [ -n "$DUMP" ] || die "no dump found in $BACKUP_DIR/db"
fi
DUMP="$(readlink -f -- "$DUMP")" || die "dump not found"
as_app test -r "$DUMP" || die "$DUMP is missing or not readable by $APP_USER"
as_app pg_restore --list -- "$DUMP" >/dev/null 2>&1 || die "$DUMP is not a pg_dump custom-format archive"
SIDECAR="${DUMP%.dump}.manifest.json"
MANIFEST_JSON=""
if as_app test -r "$SIDECAR"; then
    MANIFEST_JSON="$(as_app cat -- "$SIDECAR")"
else
    warn "no manifest next to the dump ($SIDECAR): counts cannot be compared"
fi

# manifest_get <dotted.key>: a scalar of the dump's manifest ("" when absent).
manifest_get() {
    [ -n "$MANIFEST_JSON" ] || return 0
    printf '%s' "$MANIFEST_JSON" | python3 -I -c '
import json, sys
v = json.load(sys.stdin)
for key in sys.argv[1].split("."):
    v = v.get(key) if isinstance(v, dict) else None
print(v if isinstance(v, (str, int, float)) and not isinstance(v, bool) else "")
' "$1" 2>/dev/null || true
}

# --- Scratch database and directory -------------------------------------------------------

STAMP="$(date -u +%Y%m%d%H%M%S)"
SCRATCH_DB="cloudspace_drill_${STAMP}"
CREATED_DB=0
WORK=""

cleanup() {
    local code=$?
    trap - EXIT ERR
    if [ "$KEEP" -eq 1 ]; then
        [ "$CREATED_DB" -eq 1 ] && say "kept the scratch database $SCRATCH_DB (drop it with: sudo -u postgres dropdb $SCRATCH_DB)"
        [ -n "$WORK" ] && say "kept the scratch directory $WORK (remove it with: sudo rm -rf $WORK)"
    else
        if [ "$CREATED_DB" -eq 1 ]; then
            as_postgres dropdb --if-exists -- "$SCRATCH_DB" || warn "could not drop $SCRATCH_DB: sudo -u postgres dropdb $SCRATCH_DB"
        fi
        if [ -n "$WORK" ] && [ -d "$WORK" ]; then
            rm -rf -- "$WORK"
        fi
    fi
    exit "$code"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

exists="$(as_postgres psql -X -A -t -c "select 1 from pg_database where datname = '${SCRATCH_DB}'")" || die "cannot ask PostgreSQL (as postgres) for its databases"
[ -z "$exists" ] || die "$SCRATCH_DB already exists"

say "scratch database $SCRATCH_DB (owner $PG_USER)"
as_postgres createdb --owner="$PG_USER" --template=template0 --encoding=UTF8 -- "$SCRATCH_DB"
CREATED_DB=1

if [ "$BLOBS" -eq 1 ]; then
    [ -d "$WORK_PARENT" ] && [ ! -L "$WORK_PARENT" ] || die "$WORK_PARENT is not a directory"
    # Root-owned and private: never a directory the application user owns.
    owner="$(stat -c %U -- "$WORK_PARENT")"
    [ "$owner" = root ] || die "$WORK_PARENT belongs to $owner: use a root-owned directory for --work"
    WORK="$(mktemp -d "$WORK_PARENT/cloudspace-drill.XXXXXX")"
fi

# --- 1. Restore the dump ---------------------------------------------------------------------

say "restoring $(basename -- "$DUMP") ($(du -h -- "$DUMP" | cut -f1))"
restore_log="$(mktemp)"
set +e
pg pg_restore --no-owner --no-privileges -d "$SCRATCH_DB" -- "$DUMP" 2> "$restore_log"
restore_rc=$?
set -e
RESTORE_ERRORS="$(grep -c 'error:' "$restore_log" || true)"
if [ "$restore_rc" -ne 0 ]; then
    warn "pg_restore exited with $restore_rc and reported $RESTORE_ERRORS error(s):"
    grep 'error:' "$restore_log" | head -n 20 | sed 's/^/    /' >&2
fi
rm -f -- "$restore_log"

# --- 2. Row counts -----------------------------------------------------------------------------

FAILED=0
COUNTS_OK=1
say "row counts (restored / manifest)"
present="$(pg psql -X -A -t -d "$SCRATCH_DB" -c "select tablename from pg_tables where schemaname = 'public'")" \
    || die "the restored database cannot be read"
for table in "${COUNT_TABLES[@]}"; do
    grep -qxF "$table" <<< "$present" || continue
    restored="$(pg psql -X -A -t -d "$SCRATCH_DB" -c "select count(*) from ${table}")"
    expected="$(manifest_get "counts.${table}")"
    if [ -z "$expected" ]; then
        printf '  %-16s %10s\n' "$table" "$restored"
    elif [ "$restored" = "$expected" ]; then
        printf '  %-16s %10s  = %s\n' "$table" "$restored" "$expected"
    else
        printf '  %-16s %10s  != %s  MISMATCH\n' "$table" "$restored" "$expected"
        COUNTS_OK=0
    fi
done
for table in users files file_versions shares; do
    grep -qxF "$table" <<< "$present" || { warn "table $table is missing from the restored database"; COUNTS_OK=0; }
done
if [ "$COUNTS_OK" -ne 1 ]; then
    FAILED=1
    warn "counts differ from the manifest (the manifest is read right after the dump; a busy instance can differ by a few rows, at 01:30 it should not)"
fi

# --- 3. Blobs ------------------------------------------------------------------------------------

SAMPLED=0
BLOBS_OK=0
if [ "$BLOBS" -eq 1 ]; then
    ROOT="$(manifest_get blobs.root)"
    if [ -z "$ROOT" ]; then
        disk="$(manifest_get blobs.disk)"
        ROOT="$(app_config "filesystems.disks.${disk:-cloudspace}.root")"
    fi
    ROOT="${ROOT%/}"
    [[ "$ROOT" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "unexpected blob root \"$ROOT\""

    max_bytes=$((MAX_MB * 1024 * 1024))
    samples="$(pg psql -X -A -t -F $'\t' -d "$SCRATCH_DB" -c "
        select disk_path, max(size), lower(max(sha256)) from (
            select disk_path, size, sha256 from files
             where type = 'file' and disk_path is not null and sha256 is not null and size <= ${max_bytes}
            union all
            select disk_path, size, sha256 from file_versions
             where disk_path is not null and sha256 is not null and size <= ${max_bytes}
        ) refs
        group by disk_path
        order by random()
        limit ${SAMPLES}")" || die "cannot pick the sample blobs"

    includes=()
    declare -A want_size=() want_sha=()
    while IFS=$'\t' read -r path size sha; do
        [ -n "$path" ] || continue
        # Paths come from the database: only plain relative store paths.
        if [[ ! "$path" =~ ^[A-Za-z0-9._/-]+$ ]] || [[ "$path" == /* ]] || [[ "/$path/" == */../* ]]; then
            warn "skipping an unexpected blob path in the database: $path"
            continue
        fi
        includes+=(--include "$ROOT/$path")
        want_size["$path"]="$size"
        want_sha["$path"]="$sha"
    done <<< "$samples"
    SAMPLED="${#want_size[@]}"

    if [ "$SAMPLED" -eq 0 ]; then
        warn "the dump refers to no blob with a checksum (empty instance?): nothing to compare"
    else
        if [ -r "$RESTIC_ENV" ]; then
            [ "$(stat -c %u -- "$RESTIC_ENV")" = 0 ] || die "$RESTIC_ENV is not owned by root"
            mode="$(stat -c %a -- "$RESTIC_ENV")"
            (( (8#$mode & 8#022) == 0 )) || die "$RESTIC_ENV is writable by group or others"
            # shellcheck source=/dev/null
            set -a; source "$RESTIC_ENV"; set +a
        fi
        export RESTIC_REPOSITORY="${RESTIC_REPOSITORY:-rclone:t1700}"
        export RESTIC_PASSWORD_FILE="${RESTIC_PASSWORD_FILE:-/root/.config/restic-t1700.pass}"
        RCLONE_PROGRAM="${RESTIC_RCLONE_PROGRAM:-ssh -i /root/.ssh/restic_t1700 -o BatchMode=yes -o ServerAliveInterval=60 restic@${RESTIC_T1700_HOST:-t1700}}"
        restic_opts=(--no-lock)
        case "$RESTIC_REPOSITORY" in
            rclone:*) restic_opts+=(-o "rclone.program=$RCLONE_PROGRAM") ;;
        esac

        say "restoring $SAMPLED blob(s) from snapshot \"$SNAPSHOT\" into $WORK"
        restic "${restic_opts[@]}" restore "$SNAPSHOT" --target "$WORK" "${includes[@]}" \
            || { warn "restic restore failed"; FAILED=1; }

        say "comparing size and SHA-256"
        for path in "${!want_size[@]}"; do
            file="$WORK$ROOT/$path"
            if [ ! -f "$file" ]; then
                printf '  MISSING   %s\n' "$path"
                continue
            fi
            size="$(stat -c %s -- "$file")"
            sha="$(sha256sum -- "$file" | cut -d' ' -f1)"
            if [ "$size" = "${want_size[$path]}" ] && [ "$sha" = "${want_sha[$path]}" ]; then
                printf '  ok        %s (%s bytes)\n' "$path" "$size"
                BLOBS_OK=$((BLOBS_OK + 1))
            else
                printf '  DIFFERENT %s (size %s, wanted %s)\n' "$path" "$size" "${want_size[$path]}"
            fi
        done
        [ "$BLOBS_OK" -eq "$SAMPLED" ] || FAILED=1
    fi
fi

# --- Result -------------------------------------------------------------------------------------------

echo
if [ "$FAILED" -eq 0 ]; then
    say "restore drill PASSED"
else
    warn "restore drill FAILED (see above)"
fi
counts_word=$([ "$COUNTS_OK" -eq 1 ] && echo yes || echo NO)
if [ "$BLOBS" -eq 1 ]; then
    blob_note="$BLOBS_OK/$SAMPLED blobs from snapshot $SNAPSHOT identical"
else
    blob_note="blobs not checked"
fi
[ "${RESTORE_ERRORS:-0}" -eq 0 ] || blob_note="$blob_note; pg_restore reported $RESTORE_ERRORS error(s)"
echo "Line for docs/RESTORE.md:"
echo "| $(date -u +%F) | $(basename -- "$DUMP") | $counts_word | $blob_note |"

[ "$FAILED" -eq 0 ] || exit 1
exit 0
