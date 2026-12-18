#!/usr/bin/env bash
# Nightly Tidebox database backup.
#
# Installed by deploy/install.sh as /usr/local/sbin/backup-cloudspace.sh
# (root:root 0700) and run from the root crontab, after the other services'
# dumps and before the 01:45 S3 sync and the 02:15 restic run:
#
#   30 1 * * * /usr/local/sbin/backup-cloudspace.sh >> /var/log/backup-cloudspace.log 2>&1
#
# Same scheme as the other /usr/local/sbin/backup-*.sh scripts: it sources
# backup-common.sh (send_backup_email, and the check that /mnt/backup-usb is
# mounted) and mails the result.
#
#   1. php artisan tidebox:backup, as the cloudspace user (never as root):
#      the dump goes to <TIDEBOX_BACKUP_PATH>/db/, with its manifest;
#   2. verifies the new dump: PostgreSQL with pg_restore -l (it must list the
#      users, files, file_versions and shares tables and their data), SQLite
#      by its header; the SHA-256 must match the dump's manifest;
#   3. php artisan tidebox:doctor and tidebox:fsck --quick, whose
#      results go into the mail (they do not make the dump fail).
#
# It does NOT prune (tidebox:backup is the only thing that deletes old
# dumps, TIDEBOX_BACKUP_KEEP) and does NOT copy .env anywhere: the backup
# directory is mirrored to S3 unencrypted. APP_KEY lives in the password
# manager and in the encrypted restic repository only.
#
# Options:
#   --no-mail             no mail when everything went well (a failure is
#                         always mailed, like the other backup scripts)
#   --backup-path DIR     write the dump into DIR instead of the configured
#                         TIDEBOX_BACKUP_PATH (tests; refused while the
#                         configuration is cached, because the application
#                         would ignore it)
#   --skip-checks         do not run tidebox:doctor and tidebox:fsck
#
# Environment: TIDEBOX_DIR (default /opt/cloudspace), TIDEBOX_USER
# (default cloudspace), BACKUP_COMMON (default /usr/local/sbin/backup-common.sh).
# Run as root it switches to TIDEBOX_USER for every application command;
# run as any other user (staging, development checkout) it runs them as
# itself.
#
# Exit code: 0 dump written and verified, checks green; 1 the dump failed or
# could not be verified (failure mail sent); 3 the dump is good but doctor or
# fsck reported a problem (mail subject "[Backup AVVISO]").
#
# Never run it with bash -x: nothing secret is printed, but the mail helper
# reads the SMTP credentials.

set -Eeuo pipefail
umask 077

NAME="cloudspace"
APP_USER="${TIDEBOX_USER:-${CLOUDSPACE_USER:-cloudspace}}"
APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
APP_HOME="$(getent passwd "$APP_USER" | cut -d: -f6 || true)"
APP_HOME="${APP_HOME:-/var/lib/cloudspace}"
COMMON="${BACKUP_COMMON:-/usr/local/sbin/backup-common.sh}"
LOG_HINT="/var/log/backup-cloudspace.log"
REQUIRED_TABLES=(users files file_versions shares)

MAIL=1
BACKUP_PATH=""
CHECKS=1
while [ $# -gt 0 ]; do
    case "$1" in
        --no-mail) MAIL=0; shift ;;
        --backup-path) BACKUP_PATH="${2:?--backup-path needs a directory}"; shift 2 ;;
        --backup-path=*) BACKUP_PATH="${1#--backup-path=}"; shift ;;
        --skip-checks) CHECKS=0; shift ;;
        -h|--help) sed -n '2,46p' "$0"; exit 0 ;;
        *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
done

ts() { date '+%Y-%m-%d %H:%M:%S'; }
log() { printf '%s %s\n' "$(ts)" "$*"; }

# --- Mail helper ----------------------------------------------------------------

if [ -r "$COMMON" ]; then
    # shellcheck source=/dev/null
    source "$COMMON"
elif [ "$(id -u)" -ne 0 ]; then
    # Staging or development run without the host's mail helper.
    send_backup_email() { log "mail (not sent, $COMMON missing): $1"; printf '%s\n' "$2" | sed 's/^/    /'; }
else
    echo "$(ts) $COMMON not found: cannot report the result" >&2
    exit 1
fi

# --- Running application commands -------------------------------------------------

STEP="start"
FAIL_DETAIL=""
WORK="$(mktemp -d)"
cleanup() { rm -rf -- "$WORK"; }
trap cleanup EXIT

on_error() {
    local code=$?
    trap - ERR
    [ "$code" -ne 0 ] || code=1
    log "FAILED during: $STEP (exit $code)"
    send_backup_email "[Backup FALLITO] ${NAME} - $(hostname)" "Il backup del database di Tidebox e FALLITO durante: ${STEP}.
${FAIL_DETAIL:+
${FAIL_DETAIL}
}
Controllare ${LOG_HINT} ed eseguire a mano: sudo /usr/local/sbin/backup-cloudspace.sh --no-mail
Le copie precedenti restano in Impostazioni > Backup." || true
    exit 1
}
trap on_error ERR

# fail <detail>: stop here, with a failure mail carrying <detail>.
fail() {
    FAIL_DETAIL="$1"
    log "$1"
    on_error
}

if [ "$(id -u)" -eq 0 ]; then
    id "$APP_USER" >/dev/null 2>&1 || { STEP="pre-checks"; fail "user $APP_USER does not exist"; }
    # This file runs as root: it must not be one the application user can change.
    self="$(readlink -f -- "${BASH_SOURCE[0]}")"
    case "$self" in
        "$APP_DIR"/*) STEP="pre-checks"; fail "do not run $self as root: use /usr/local/sbin/backup-cloudspace.sh (installed by deploy/install.sh)" ;;
    esac
    if runuser -u "$APP_USER" -- test -w "$self" 2>/dev/null || runuser -u "$APP_USER" -- test -w "$(dirname -- "$self")" 2>/dev/null; then
        STEP="pre-checks"; fail "$self can be changed by $APP_USER: refusing to run it as root"
    fi
    as_app() {
        runuser -u "$APP_USER" -- env -C "$APP_DIR" HOME="$APP_HOME" PATH=/usr/local/bin:/usr/bin:/bin "$@"
    }
else
    as_app() { env -C "$APP_DIR" "$@"; }
fi
# Long reads of the store at the lowest priority.
artisan() { as_app nice -n 10 ionice -c 3 php artisan "$@"; }

# app_config <key>: one value of the application's configuration.
app_config() {
    as_app php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $value = config($argv[1]);
        echo is_scalar($value) ? (string) $value : "";
    ' "$1"
}

STEP="pre-checks"
[ -f "$APP_DIR/artisan" ] || fail "$APP_DIR/artisan not found: is Tidebox deployed there?"

if [ -n "$BACKUP_PATH" ]; then
    case "$BACKUP_PATH" in /*) ;; *) fail "--backup-path must be absolute" ;; esac
    BACKUP_PATH="${BACKUP_PATH%/}"
    as_app mkdir -p -- "$BACKUP_PATH" || fail "cannot create $BACKUP_PATH as $APP_USER"
    # Read by the application through env() (a real environment variable
    # wins over .env); a cached configuration ignores it, hence the check.
    export TIDEBOX_BACKUP_PATH="$BACKUP_PATH"
fi

DIR="$(app_config tidebox.backup.path)" || fail "the application configuration could not be read"
[ -n "$DIR" ] || fail "tidebox.backup.path is empty"
if [ -n "$BACKUP_PATH" ] && [ "$(as_app realpath -m -- "$DIR")" != "$(as_app realpath -m -- "$BACKUP_PATH")" ]; then
    fail "the application writes to $DIR, not $BACKUP_PATH: its configuration is cached (php artisan config:clear on a test instance)"
fi
DRIVER="$(app_config database.default)"
log "backup of the $DRIVER database into $DIR/db"

# --- 1. Dump ------------------------------------------------------------------------

STEP="tidebox:backup"
START=$(date +%s)
# Not through the ERR trap: it would fire inside the redirected function and
# its message would end up in the output file instead of the log.
trap - ERR
set +e
artisan tidebox:backup > "$WORK/backup.out" 2>&1
rc=$?
set -e
trap on_error ERR
sed 's/^/    /' "$WORK/backup.out"
if [ "$rc" -ne 0 ]; then
    fail "tidebox:backup exited with code $rc:
$(tail -n 20 "$WORK/backup.out")"
fi

# "Database dumped to <dir>/<name> (<size>)." (later lines may name pruned dumps).
DUMP_NAME="$(grep -m 1 'Database dumped to' "$WORK/backup.out" \
    | grep -oE 'cloudspace-db-[0-9]{8}-[0-9]{6}(-[a-z0-9][a-z0-9-]*)?\.dump' | tail -n 1)" || DUMP_NAME=""
[ -n "$DUMP_NAME" ] || fail "tidebox:backup did not name the dump it wrote"
DUMP="$DIR/db/$DUMP_NAME"
SIDECAR="$DIR/db/${DUMP_NAME%.dump}.manifest.json"

# --- 2. Verify ----------------------------------------------------------------------

STEP="verifica del dump"
as_app test -s "$DUMP" || fail "$DUMP is missing or empty"
[ ! -e "$DUMP.partial" ] || fail "a partial file was left next to the dump"
BYTES="$(as_app stat -c %s -- "$DUMP")"

case "$DRIVER" in
    pgsql)
        command -v pg_restore >/dev/null 2>&1 || fail "pg_restore is not installed"
        as_app pg_restore --list -- "$DUMP" > "$WORK/toc" 2> "$WORK/toc.err" \
            || fail "pg_restore -l rejects the dump: $(head -c 500 "$WORK/toc.err")"
        missing=()
        for table in "${REQUIRED_TABLES[@]}"; do
            # "<id>; <oid> <oid> TABLE public <name> <owner>" and the same with "TABLE DATA".
            awk -v t="$table" '$4 == "TABLE" && $5 == "public" && $6 == t { found = 1 } END { exit found ? 0 : 1 }' "$WORK/toc" \
                || missing+=("$table")
            awk -v t="$table" '$4 == "TABLE" && $5 == "DATA" && $6 == "public" && $7 == t { found = 1 } END { exit found ? 0 : 1 }' "$WORK/toc" \
                || missing+=("$table (data)")
        done
        [ "${#missing[@]}" -eq 0 ] || fail "the dump has no ${missing[*]}"
        VERIFY="pg_restore -l: $(awk '$4 == "TABLE" && $5 == "public"' "$WORK/toc" | wc -l) tabelle, presenti ${REQUIRED_TABLES[*]}"
        ;;
    sqlite)
        magic="$(as_app head -c 15 -- "$DUMP")"
        [ "$magic" = "SQLite format 3" ] || fail "$DUMP is not an SQLite database"
        VERIFY="intestazione SQLite corretta"
        if command -v sqlite3 >/dev/null 2>&1; then
            tables="$(as_app sqlite3 -readonly "$DUMP" "select name from sqlite_master where type = 'table'")" \
                || fail "sqlite3 cannot read the dump"
            for table in "${REQUIRED_TABLES[@]}"; do
                grep -qxF "$table" <<< "$tables" || fail "the dump has no $table table"
            done
            VERIFY="$VERIFY, presenti ${REQUIRED_TABLES[*]}"
        fi
        ;;
    *)
        fail "unsupported database driver: $DRIVER"
        ;;
esac

# The manifest records the SHA-256 of the dump: compare.
if as_app test -f "$SIDECAR"; then
    expected="$(as_app cat -- "$SIDECAR" | python3 -I -c 'import json,sys; print((json.load(sys.stdin).get("dump") or {}).get("sha256") or "")' 2>/dev/null)" || expected=""
    actual="$(as_app sha256sum -- "$DUMP" | cut -d' ' -f1)"
    if [ -n "$expected" ]; then
        [ "$expected" = "$actual" ] || fail "SHA-256 of $DUMP_NAME does not match its manifest"
        VERIFY="$VERIFY, SHA-256 uguale al manifest"
    fi
    COUNTS="$(as_app cat -- "$SIDECAR" | python3 -I -c '
import json, sys
c = json.load(sys.stdin).get("counts") or {}
keys = ["users", "files_content", "folders", "file_versions", "shares", "trashed"]
print(", ".join(f"{k} {c[k]}" for k in keys if k in c))
' 2>/dev/null)" || COUNTS=""
else
    COUNTS=""
    VERIFY="$VERIFY (manifest assente: il dump resta valido)"
fi

DURATION=$(( $(date +%s) - START ))
SIZE="$(numfmt --to=iec --suffix=B "$BYTES" 2>/dev/null || echo "$BYTES bytes")"
COUNT="$(as_app find "$DIR/db" -maxdepth 1 -name 'cloudspace-db-*.dump' -type f | wc -l)"
log "dump ok: $DUMP_NAME ($SIZE, ${DURATION}s, $COUNT kept): $VERIFY"

# --- 3. Checks (reported, not fatal) --------------------------------------------------

trap - ERR
set +e
CHECK_STATE="OK"
DOCTOR_TEXT="(saltato: --skip-checks)"
FSCK_TEXT="(saltato: --skip-checks)"
if [ "$CHECKS" -eq 1 ]; then
    artisan tidebox:doctor > "$WORK/doctor.out" 2>&1
    doctor_rc=$?
    artisan tidebox:fsck --quick > "$WORK/fsck.out" 2>&1
    fsck_rc=$?
    # The tables of both commands, without colour codes, for the mail.
    strip() { sed -e 's/\x1b\[[0-9;]*m//g' "$1" | tail -n 60; }
    if [ "$doctor_rc" -eq 0 ]; then
        DOCTOR_TEXT="OK
$(strip "$WORK/doctor.out" | grep -iE 'warn|fail' | head -n 15)"
    else
        CHECK_STATE="AVVISO"
        DOCTOR_TEXT="PROBLEMI (codice $doctor_rc):
$(strip "$WORK/doctor.out")"
    fi
    if [ "$fsck_rc" -eq 0 ]; then
        FSCK_TEXT="OK
$(strip "$WORK/fsck.out" | tail -n 15)"
    else
        CHECK_STATE="AVVISO"
        FSCK_TEXT="PROBLEMI (codice $fsck_rc):
$(strip "$WORK/fsck.out")"
    fi
    log "tidebox:doctor exit $doctor_rc, tidebox:fsck --quick exit $fsck_rc"
fi
set -e

if [ "$MAIL" -eq 1 ] || [ "$CHECK_STATE" != "OK" ]; then
    send_backup_email "[Backup ${CHECK_STATE}] ${NAME} - $(hostname)" "Backup del database di Tidebox completato.
File: ${DUMP_NAME} (${SIZE})
Cartella: ${DIR}/db
Verifica: ${VERIFY}
Righe: ${COUNTS:-n/d}
Durata: ${DURATION}s
Dump conservati: ${COUNT} (li elimina solo tidebox:backup, TIDEBOX_BACKUP_KEEP)

I file (blob) sono coperti dal backup restic delle 02:15, non da questo dump.

tidebox:doctor: ${DOCTOR_TEXT}

tidebox:fsck --quick: ${FSCK_TEXT}" || log "the result mail could not be sent"
fi

[ "$CHECK_STATE" = "OK" ] || exit 3
exit 0
