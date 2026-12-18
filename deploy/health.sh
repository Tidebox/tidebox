#!/usr/bin/env bash
# Tidebox health check and alert forwarder.
#
# Installed by deploy/install.sh as /usr/local/sbin/cloudspace-health.sh
# (root:root 0755) and run as root:
#
#   cloudspace-health.sh                   every 5 minutes (cloudspace-health.timer)
#   cloudspace-health.sh --unit-failed U   by cloudspace-alert@U.service (OnFailure=)
#
# The periodic run checks
#   - /up through nginx, with the Host header of APP_URL and
#     X-Forwarded-Proto https (Laravel pins the host, so 127.0.0.1 alone
#     would be refused);
#   - php8.3-fpm, nginx, cloudspace-queue and cloudspace-scheduler are active;
#   - /mnt/hdd is mounted and carries the store sentinel;
#   - the scheduler heartbeat (storage/app/scheduler-heartbeat) is younger
#     than 15 minutes;
# and alerts through the host notifier only when the result changes (one
# message when something breaks, one when it is healthy again). It then
# forwards the alerts the application spooled in storage/app/alerts
# (failed scheduled tasks, see App\Support\ScheduleAlerts) and deletes them.
#
# It never prints secrets: only the APP_URL line of .env is read.
# Exit code: 0 unless it was called wrongly (failures are reported, not
# returned, so the timer never ends up "failed").

set -uo pipefail
umask 077

APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
NOTIFIER="${TIDEBOX_NOTIFIER:-${CLOUDSPACE_NOTIFIER:-/usr/local/sbin/app-notify.sh}}"
STATE_DIR="${STATE_DIRECTORY:-/var/lib/cloudspace-health}"
ORIGIN_URL="${TIDEBOX_HEALTH_URL:-${CLOUDSPACE_HEALTH_URL:-http://127.0.0.1:8000}}"
DATA_MOUNT="${TIDEBOX_DATA_MOUNT:-${CLOUDSPACE_DATA_MOUNT:-/mnt/hdd}}"
BLOB_ROOT="${TIDEBOX_BLOB_ROOT:-${CLOUDSPACE_BLOB_ROOT:-/mnt/hdd/cloudspace/blobs}}"
SERVICES=(php8.3-fpm nginx cloudspace-queue cloudspace-scheduler)
HEARTBEAT_MAX_SECONDS=900
SPOOL_BATCH=20
SECTION=cloudspace

log() {
    printf '%s\n' "$*"
}

# notify <text> <origin>: best effort, never fails.
notify() {
    if [ -x "$NOTIFIER" ]; then
        "$NOTIFIER" "$1" "$SECTION" "$2" >/dev/null 2>&1 || true
    else
        logger -t cloudspace-health -- "$1" 2>/dev/null || true
    fi
    log "alert: $1"
}

# APP_URL from .env, without printing anything else of the file.
app_url() {
    local line
    line="$(grep -E '^[[:space:]]*APP_URL=' "$APP_DIR/.env" 2>/dev/null | tail -n 1)" || true
    line="${line#*=}"
    line="${line%\"}"; line="${line#\"}"
    line="${line%\'}"; line="${line#\'}"
    printf '%s' "$line"
}

# host[:port] part of a URL.
url_authority() {
    local rest="${1#*://}"
    rest="${rest%%/*}"
    printf '%s' "$rest"
}

unit_failed() {
    local unit="$1" result
    result="$(systemctl show -p Result --value -- "$unit" 2>/dev/null)" || result=""
    notify "Tidebox: ${unit} failed (result: ${result:-unknown}). Logs: journalctl -u ${unit} -n 50" "cloudspace:unit:${unit}"
}

forward_spool() {
    local spool="$APP_DIR/storage/app/alerts" count=0 file text origin

    [ -d "$spool" ] || return 0
    if [ ! -x "$NOTIFIER" ]; then
        log "notifier $NOTIFIER missing: spooled alerts stay in $spool"
        return 0
    fi

    # Never follow a symlink the application user could plant: drop the link
    # itself (not its target) and read regular files only.
    find "$spool" -maxdepth 1 -type l -name '*.json' -delete 2>/dev/null || true

    while IFS= read -r -d '' file; do
        count=$((count + 1))
        [ "$count" -gt "$SPOOL_BATCH" ] && break

        text=""; origin=""
        {
            IFS= read -r -d '' text
            IFS= read -r -d '' origin
        } < <(head -c 16384 -- "$file" | python3 -I -c '
import json, sys
try:
    d = json.load(sys.stdin)
    text = str(d.get("text") or "")[:4000]
    origin = str(d.get("origin") or "cloudspace")[:200]
except Exception:
    text, origin = "", ""
sys.stdout.write(text.replace("\0", "") + "\0" + origin.replace("\0", "") + "\0")
' 2>/dev/null)

        if [ -n "$text" ]; then
            notify "$text" "${origin:-cloudspace}"
        else
            log "unreadable alert file dropped: $file"
        fi
        rm -f -- "$file"
    done < <(find "$spool" -maxdepth 1 -type f -name '*.json' -print0 2>/dev/null | sort -z)
}

check() {
    local problems=() url host code service state since since_s now heartbeat age

    now="$(date +%s)"

    # --- data volume ---
    if ! mountpoint -q "$DATA_MOUNT"; then
        problems+=("$DATA_MOUNT is not mounted")
    elif [ ! -f "$BLOB_ROOT/.cloudspace-store" ]; then
        problems+=("store sentinel missing in $BLOB_ROOT")
    fi

    # --- HTTP through nginx ---
    url="$(app_url)"
    host="$(url_authority "$url")"
    if [ -z "$host" ]; then
        problems+=("APP_URL not readable in $APP_DIR/.env")
    else
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
            -H "Host: $host" -H 'X-Forwarded-Proto: https' \
            "$ORIGIN_URL/up" 2>/dev/null)" || true
        [ "$code" = "200" ] || problems+=("/up answered ${code:-000}")
    fi

    # --- services ---
    for service in "${SERVICES[@]}"; do
        state="$(systemctl is-active -- "$service" 2>/dev/null)" || true
        [ "$state" = "active" ] || problems+=("$service is ${state:-unknown}")
    done

    # --- scheduler heartbeat ---
    heartbeat="$APP_DIR/storage/app/scheduler-heartbeat"
    if [ -f "$heartbeat" ]; then
        age=$(( now - $(stat -c %Y -- "$heartbeat" 2>/dev/null || echo 0) ))
        [ "$age" -le "$HEARTBEAT_MAX_SECONDS" ] || problems+=("scheduler heartbeat is $((age / 60)) min old")
    else
        # Right after the first start there is no beat yet.
        since="$(systemctl show -p ActiveEnterTimestamp --value cloudspace-scheduler 2>/dev/null)" || since=""
        since_s="$(date -d "$since" +%s 2>/dev/null)" || since_s=""
        if [ -z "$since_s" ] || [ $(( now - since_s )) -gt 600 ]; then
            problems+=("no scheduler heartbeat")
        fi
    fi

    # --- compare with the last state ---
    local summary="" previous="" item
    for item in "${problems[@]}"; do
        summary+="${summary:+; }$item"
    done

    mkdir -p -- "$STATE_DIR"
    previous="$(cat -- "$STATE_DIR/state" 2>/dev/null)" || previous=""

    if [ "$summary" != "$previous" ]; then
        if [ -z "$summary" ]; then
            notify "Tidebox is healthy again (was: $previous)" "cloudspace:health"
        else
            notify "Tidebox health check: $summary" "cloudspace:health"
        fi
        printf '%s' "$summary" > "$STATE_DIR/state.tmp" && mv -f -- "$STATE_DIR/state.tmp" "$STATE_DIR/state"
    fi

    if [ -z "$summary" ]; then
        log "ok"
    else
        log "problems: $summary"
    fi
}

case "${1:-}" in
    --unit-failed)
        [ -n "${2:-}" ] || { echo "usage: $0 --unit-failed <unit>" >&2; exit 2; }
        unit_failed "$2"
        ;;
    "")
        check
        forward_spool
        ;;
    *)
        echo "usage: $0 [--unit-failed <unit>]" >&2
        exit 2
        ;;
esac

exit 0
