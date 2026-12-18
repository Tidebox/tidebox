#!/usr/bin/env bash
# Tidebox smoke test: a handful of curl requests against nginx.
#
#   deploy/smoke.sh [--base http://127.0.0.1:8000] [--host <host[:port]>]
#
# The host defaults to the one of APP_URL in /opt/cloudspace/.env (only that
# line is read). Laravel pins the Host header to APP_URL, so the positive
# checks send it, together with X-Forwarded-Proto https as tailscale serve
# would; a request for another host must be refused with 400.
#
# Checks: /up 200; /login 200 with nosniff, frame and referrer headers; the
# first /build/assets/*.js referenced by /login is served (200, JavaScript
# type, long cache); /manifest.webmanifest 200; /register 404; /storage/x
# 404; a wrong Host 400; OPTIONS /dav 401.
#
# Exit code: the number of failed checks (0 = all good).

set -uo pipefail

APP_DIR="${TIDEBOX_DIR:-${CLOUDSPACE_DIR:-/opt/cloudspace}}"
BASE="http://127.0.0.1:8000"
HOST=""

while [ $# -gt 0 ]; do
    case "$1" in
        --base) BASE="${2:?--base needs a URL}"; shift 2 ;;
        --host) HOST="${2:?--host needs a host name}"; shift 2 ;;
        -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
        *) echo "unknown argument $1" >&2; exit 64 ;;
    esac
done
BASE="${BASE%/}"

if [ -z "$HOST" ]; then
    line="$(grep -E '^[[:space:]]*APP_URL=' "$APP_DIR/.env" 2>/dev/null | tail -n 1)" || line=""
    url="${line#*=}"
    url="${url%\"}"; url="${url#\"}"; url="${url%\'}"; url="${url#\'}"
    HOST="${url#*://}"
    HOST="${HOST%%/*}"
fi
if [ -z "$HOST" ]; then
    echo "cannot read APP_URL from $APP_DIR/.env: pass --host" >&2
    exit 64
fi

TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT

FAILED=0
if [ -t 1 ]; then OK=$'\033[32mok\033[0m  '; KO=$'\033[31mFAIL\033[0m'; else OK='ok  '; KO='FAIL'; fi
pass() { printf '  %s  %s\n' "$OK" "$*"; }
fail() { printf '  %s  %s\n' "$KO" "$*"; FAILED=$((FAILED + 1)); }

# req <name> <method> <path> [extra curl args...]: body in $TMP/<name>.body,
# headers in $TMP/<name>.headers, prints the status code.
req() {
    local name="$1" method="$2" path="$3"
    shift 3
    curl -s -o "$TMP/$name.body" -D "$TMP/$name.headers" -w '%{http_code}' \
        --max-time 30 -X "$method" "$@" "$BASE$path" 2>/dev/null || true
}
good() {
    local name="$1" method="$2" path="$3"
    shift 3
    req "$name" "$method" "$path" -H "Host: $HOST" -H 'X-Forwarded-Proto: https' "$@"
}
header() {
    # header <name> <Header-Name>: value of a response header (last one wins).
    grep -i "^$2:" "$TMP/$1.headers" 2>/dev/null | tail -n 1 | cut -d: -f2- | tr -d '\r' | sed 's/^ *//'
}
expect() {
    # expect <label> <wanted status> <actual status>
    if [ "$3" = "$2" ]; then pass "$1 -> $3"; else fail "$1 -> ${3:-no answer} (wanted $2)"; fi
}

echo "Tidebox smoke test: $BASE (Host: $HOST)"

code="$(good up GET /up)"
expect "GET /up" 200 "$code"

code="$(good login GET /login)"
expect "GET /login" 200 "$code"
if [ "$code" = "200" ]; then
    for h in X-Content-Type-Options X-Frame-Options Referrer-Policy; do
        value="$(header login "$h")"
        if [ -n "$value" ]; then pass "  /login $h: $value"; else fail "  /login has no $h header"; fi
    done
    [ "$(header login X-Content-Type-Options)" = "nosniff" ] || fail "  /login X-Content-Type-Options is not nosniff"
fi

asset="$(grep -oE '/build/assets/[A-Za-z0-9._-]+\.js' "$TMP/login.body" 2>/dev/null | head -n 1)" || asset=""
if [ -z "$asset" ]; then
    fail "no /build/assets/*.js referenced by /login (was npm run build run?)"
else
    code="$(good asset GET "$asset")"
    expect "GET $asset" 200 "$code"
    type="$(header asset Content-Type)"
    case "$type" in
        *javascript*) pass "  content type $type" ;;
        *) fail "  content type is '${type:-none}', not JavaScript" ;;
    esac
    case "$(header asset Cache-Control)" in
        *immutable*) pass "  cached as immutable" ;;
        *) fail "  no immutable Cache-Control on built assets" ;;
    esac
fi

code="$(good manifest GET /manifest.webmanifest)"
expect "GET /manifest.webmanifest" 200 "$code"

code="$(good register GET /register)"
expect "GET /register (registration closed)" 404 "$code"

code="$(good storage GET /storage/x)"
expect "GET /storage/x" 404 "$code"

code="$(req badhost GET /login -H 'Host: not-cloudspace.invalid' -H 'X-Forwarded-Proto: https')"
expect "GET /login with a wrong Host" 400 "$code"

code="$(good dav OPTIONS /dav)"
expect "OPTIONS /dav without credentials" 401 "$code"

if [ "$FAILED" -eq 0 ]; then
    echo "All smoke checks passed."
else
    echo "$FAILED smoke check(s) failed."
fi
exit "$FAILED"
