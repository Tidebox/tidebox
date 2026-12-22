#!/bin/sh
# Tidebox installer: one command, Docker underneath.
#
#   curl -fsSL https://tidebox.dev/install.sh | sh
#
# What it does (Enter always keeps the proposal):
#   1. asks the language (Italian or English; the system one is proposed);
#   2. checks the machine: system, Docker (offers to install it on Linux),
#      Docker Compose, processor, memory, disks, free ports;
#   3. asks where to keep the files, on which port to answer and how
#      people reach it: the home network (default), an own domain with
#      automatic HTTPS (Caddy), or private HTTPS through Tailscale;
#   4. offers the optional ML service (search photos by content, similar
#      shots), with a recommendation from the hardware it found;
#   5. writes a folder with docker-compose.yml, a private .env (random
#      APP_KEY, database password, setup code and ML token, mode 600) and
#      the "tidebox" helper (start, stop, status, logs, update, backup,
#      import, address, link);
#   6. downloads the ML model when chosen (sha256 checked), starts
#      PostgreSQL, migrates, takes a first backup, starts everything and
#      waits until it answers (and for the HTTPS certificate);
#   7. prints the link that creates the owner account in the browser.
#
# Nothing is overwritten: when the folder already holds an installation it
# only refreshes the ./tidebox helper and says how to manage it; when an
# earlier run stopped half way (no .installed marker) it resumes with the
# same choices and secrets. Settings for automation (all optional):
#   TIDEBOX_DIR       install folder     (~/tidebox, /opt/tidebox as root)
#   TIDEBOX_DATA      files and database (<install folder>/data)
#   TIDEBOX_PORT      HTTP port          (first free from 8080)
#   TIDEBOX_ACCESS    local, domain or tailscale: how people reach it (local)
#   TIDEBOX_DOMAIN    the name for "domain", e.g. cloud.example.org
#   TIDEBOX_ACME_EMAIL e-mail for the certificate authority (none)
#   TIDEBOX_TAILSCALE_PORT HTTPS port on Tailscale (443, else 8443-8449)
#   TIDEBOX_SUBNET    the stack's network (first free of 172.31.250-254.0/24,
#                     10.250.250.0/24)
#   TIDEBOX_ML        1 or 0: the ML service (default: the recommendation)
#   TIDEBOX_IMAGE     application image
#   TIDEBOX_ML_IMAGE  ML service image
#   TIDEBOX_MODELS_URL where the ML model files are downloaded from
#   TIDEBOX_NAME      Docker Compose project name (tidebox)
#   TIDEBOX_YES=1     accept every proposal, ask nothing
#   TIDEBOX_LANG      it or en           (from LANG)
#
# Every step is a function and main runs on the last line, so a download
# cut short by the network never runs half of the script.

# The release this installer sets up, and where its pieces are public.
# scripts/release/export.sh stamps both lines for every release (from
# VERSION and scripts/release/public.env): the copy on tidebox.dev always
# installs one fixed version, and its images carry the same tag.
RELEASE="0.5.0"
PUBLIC_REPO="tidebox/tidebox"
DEFAULT_IMAGE="ghcr.io/$PUBLIC_REPO:$RELEASE"
DEFAULT_ML_IMAGE="ghcr.io/$PUBLIC_REPO-ml:$RELEASE"
# The model files are assets of the release tagged with the model's name.
DEFAULT_MODELS_URL="https://github.com/$PUBLIC_REPO/releases/download"
# A text file with the number of the newest release: ./tidebox update.
LATEST_URL="https://tidebox.dev/install/latest"
POSTGRES_IMAGE="postgres:16-alpine"
ML_MODEL="clip-xlmr-b32"
ML_MODEL_FILES="manifest.json LICENSE tokenizer.json textual.onnx visual.onnx"
# The application runs as this uid inside its image (Dockerfile).
APP_UID=1000

# ── Output ──────────────────────────────────────────────────────────────────

COLOR=0
if [ -t 1 ] && [ "${TERM:-dumb}" != dumb ] && [ -z "${NO_COLOR:-}" ]; then
    COLOR=1
fi

esc() { printf '\033[%sm' "$1"; }

if [ "$COLOR" = 1 ]; then
    B=$(esc 1); D=$(esc 2); R=$(esc 0); N=$(esc 49)
    OK=$(esc 32); KO=$(esc 31); WARN=$(esc 33)
    case "${COLORTERM:-}" in
        truecolor|24bit)
            # The icon's colours (public/favicon.svg).
            Ft=$(esc '38;2;0;119;127'); Bt=$(esc '48;2;0;119;127')
            Fw=$(esc '38;2;255;255;255'); Bw=$(esc '48;2;255;255;255')
            Fa=$(esc '38;2;249;186;110'); AC=$(esc '38;2;43;179;187') ;;
        *)
            case "${TERM:-}" in
                *256*) Ft=$(esc '38;5;30'); Bt=$(esc '48;5;30'); Fw=$(esc '38;5;231'); Bw=$(esc '48;5;231')
                       Fa=$(esc '38;5;215'); AC=$(esc '38;5;37') ;;
                *)     Ft=$(esc 36); Bt=$(esc 46); Fw=$(esc 97); Bw=$(esc 107); Fa=$(esc 33); AC=$(esc 36) ;;
            esac ;;
    esac
else
    B=; D=; R=; N=; OK=; KO=; WARN=; Ft=; Bt=; Fw=; Bw=; Fa=; AC=
fi

# m "italiano" "english": the text in the installer's language.
m() {
    if [ "$LANG_UI" = it ]; then printf '%s' "$1"; else printf '%s' "$2"; fi
}

say()  { printf '%s\n' "$*"; }
info() { printf '  %s%s%s\n' "$D" "$*" "$R"; }
# row "label" "value": an aligned detail line.
row()  { printf '  %s%-14s%s %s\n' "$D" "$1" "$R" "$2"; }
section() { printf '\n  %s%s▍%s %s%s%s\n\n' "$Ft" "$B" "$R" "$B" "$1" "$R"; }
step() { printf '  %s•%s %s… ' "$AC" "$R" "$1"; }
done_() { printf '%s✓%s\n' "$OK" "$R"; }
fail() {
    printf '\n  %s✗ %s%s\n' "$KO" "$1" "$R" >&2
    [ -n "${2:-}" ] && printf '    %s\n' "$2" >&2
    exit 1
}

# The icon, 24 x 24 pixels drawn with half blocks, the name beside it.
logo() {
    say ""
    if [ "$COLOR" != 1 ]; then
        say "  tidebox"
        return
    fi
    say "    ${Ft}${N}▄██████████████████▄${R}"
    say "  ${Ft}${N}▄██████████████████████▄${R}"
    say "  ${Ft}${N}███████${Ft}${Bw}▀▀▀${Ft}${N}██████████████${R}"
    say "  ${Ft}${N}████${Ft}${Bw}▀${Fw}${N}███████${Ft}${Bw}▀▀${Ft}${N}███${Ft}${Bw}▀▀▀${Ft}${N}████${R}"
    say "  ${Ft}${N}████${Fw}${Bt}▀${Fw}${N}█${Fw}${Bt}▀${Ft}${N}███${Fw}${Bt}▀${Fw}${N}████████${Fw}${Bt}▀${Ft}${N}████${R}    ${B}tidebox${R}"
    say "  ${Ft}${N}███████████${Fw}${N}██${Fw}${Bt}▀▀▀▀▀${Ft}${N}██████${R}    ${D}$1${R}"
    say "  ${Ft}${N}███████████${Fw}${N}██${Ft}${N}███████████${R}"
    say "  ${Ft}${N}███████████${Fw}${N}██${Ft}${N}███████████${R}    ${D}installer${R}"
    say "  ${Ft}${N}███████████${Fw}${N}██${Ft}${N}███${Fa}${N}███${Ft}${N}█████${R}"
    say "  ${Ft}${N}███████████${Fw}${Bt}▀▀${Ft}${N}████${Fa}${Bt}▀${Ft}${N}██████${R}"
    say "  ${Ft}${N}▀██████████████████████▀${R}"
    say "    ${Ft}${N}▀██████████████████▀${R}"
}

# box "line": the line framed, for the link at the end.
box() {
    w=$((${#1} + 2))
    line=$(printf "%${w}s" '' | sed 's/ /─/g')
    printf '  %s╭%s╮%s\n' "$Ft" "$line" "$R"
    printf '  %s│%s %s%s%s %s│%s\n' "$Ft" "$R" "$B$AC" "$1" "$R" "$Ft" "$R"
    printf '  %s╰%s╯%s\n' "$Ft" "$line" "$R"
}

# ── Questions (read from the terminal even when piped from curl) ──────────

INTERACTIVE=0
detect_terminal() {
    if [ "${TIDEBOX_YES:-0}" != 1 ] && (exec </dev/tty) 2>/dev/null; then
        INTERACTIVE=1
    fi
}

# ask "question" "proposal" -> REPLY (the proposal on Enter)
ask() {
    REPLY=$2
    [ "$INTERACTIVE" = 1 ] || return 0
    printf '  %s%s%s %s[%s]%s ' "$B" "$1" "$R" "$D" "$2" "$R"
    IFS= read -r answer </dev/tty || answer=
    [ -n "$answer" ] && REPLY=$answer
    return 0
}

# yesno "question" y|n -> success on yes; Enter keeps the proposal.
yesno() {
    if [ "$INTERACTIVE" != 1 ]; then
        [ "$2" = y ]
        return
    fi
    if [ "$2" = y ]; then hint=$(m 'S/n' 'Y/n'); else hint=$(m 's/N' 'y/N'); fi
    printf '  %s%s%s %s[%s]%s ' "$B" "$1" "$R" "$D" "$hint" "$R"
    IFS= read -r answer </dev/tty || answer=
    case "$answer" in
        [sSyY]*) return 0 ;;
        [nN]*) return 1 ;;
        *) [ "$2" = y ] ;;
    esac
}

# ── Machine ─────────────────────────────────────────────────────────────────

SUDO=
DOCKER=docker

# The language of the installer, and of Tidebox afterwards (APP_LOCALE):
# asked first, the system language proposed.
guess_language() {
    case "${TIDEBOX_LANG:-${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}}" in
        it*) LANG_UI=it ;;
        *) LANG_UI=en ;;
    esac
}

setup_language() {
    if [ "$LANG_UI" = it ]; then proposal=1; else proposal=2; fi
    [ "$INTERACTIVE" = 1 ] && [ -z "${TIDEBOX_LANG:-}" ] || return 0
    say ""
    say "  ${B}Lingua${R} ${D}/${R} ${B}Language${R}"
    say "    ${AC}1${R}  Italiano"
    say "    ${AC}2${R}  English"
    while :; do
        printf '  %s›%s %s[%s]%s ' "$AC" "$R" "$D" "$proposal" "$R"
        IFS= read -r answer </dev/tty || answer=
        case "${answer:-$proposal}" in
            1|it*|It*|IT*) LANG_UI=it; break ;;
            2|en*|En*|EN*) LANG_UI=en; break ;;
        esac
    done
}

check_system() {
    OS=$(uname -s)
    case "$OS" in
        Linux|Darwin) ;;
        *) fail "$(m "Sistema non supportato: $OS." "Unsupported system: $OS.")" \
                "$(m 'Su Windows usa WSL2 con Docker Desktop.' 'On Windows, use WSL2 with Docker Desktop.')" ;;
    esac
    # A 64-bit kernel can run a 32-bit system (Raspberry Pi OS 32-bit on a
    # Pi 4 says aarch64): what counts is the system's word size.
    machine=$(uname -m)
    if [ "$OS" = Linux ] && [ "$(getconf LONG_BIT 2>/dev/null)" = 32 ]; then
        case "$machine" in aarch64|arm64) machine=armhf ;; x86_64|amd64) machine=i686 ;; esac
    fi
    check_arch "$machine"
    if [ "$(id -u)" != 0 ] && command -v sudo >/dev/null 2>&1; then
        SUDO=sudo
    fi
    row "$(m 'Sistema' 'System')" "$(system_name), $(uname -m)"
}

# ARCH, the platform of the images to run (amd64 or arm64), from a machine
# name: uname -m, or the Docker server's own architecture, which wins when
# they differ (a Mac shell under Rosetta, a 32-bit Docker on a 64-bit kernel).
check_arch() {
    case "$1" in
        x86_64|amd64) ARCH=amd64 ;;
        aarch64|arm64) ARCH=arm64 ;;
        armv6*|armv7*|armv8l|armhf|arm)
            fail "$(m "Sistema ARM a 32 bit ($1): Tidebox richiede un sistema a 64 bit." \
                      "32-bit ARM system ($1): Tidebox needs a 64-bit system.")" \
                 "$(m 'Su un Raspberry Pi 4 o 5 installa Raspberry Pi OS a 64 bit (Raspberry Pi Imager).' \
                      'On a Raspberry Pi 4 or 5, install the 64-bit Raspberry Pi OS (Raspberry Pi Imager).')" ;;
        *) fail "$(m "Processore $1: le immagini esistono per x86-64 e ARM a 64 bit." \
                     "$1 processor: the images exist for x86-64 and 64-bit ARM.")" ;;
    esac
}

system_name() {
    if [ -r /etc/os-release ]; then
        (. /etc/os-release && printf '%s' "${PRETTY_NAME:-$NAME}")
    elif [ "$OS" = Darwin ]; then
        printf 'macOS %s' "$(sw_vers -productVersion 2>/dev/null)"
    else
        printf '%s' "$OS"
    fi
}

check_docker() {
    if ! command -v docker >/dev/null 2>&1; then
        if [ "$OS" = Darwin ]; then
            fail "$(m 'Docker non è installato.' 'Docker is not installed.')" \
                 "$(m 'Installa Docker Desktop (https://docs.docker.com/desktop/) e rilancia il comando.' \
                      'Install Docker Desktop (https://docs.docker.com/desktop/) and run the command again.')"
        fi
        say "  $(m 'Docker non è installato: serve per far girare Tidebox.' 'Docker is not installed: Tidebox runs on it.')"
        yesno "$(m "Lo installo con lo script ufficiale di Docker (get.docker.com)?" \
                   "Install it with Docker's official script (get.docker.com)?")" y \
            || fail "$(m 'Installa Docker e rilancia il comando.' 'Install Docker and run the command again.')" \
                    "https://docs.docker.com/engine/install/"
        [ "$(id -u)" = 0 ] || [ -n "$SUDO" ] \
            || fail "$(m "Per installare Docker servono i permessi di root (sudo)." 'Installing Docker needs root (sudo).')"
        curl -fsSL https://get.docker.com | $SUDO sh \
            || fail "$(m "L'installazione di Docker non è riuscita." 'Installing Docker failed.')"
    fi

    if ! docker info >/dev/null 2>&1; then
        if [ -n "$SUDO" ] && $SUDO docker info >/dev/null 2>&1; then
            DOCKER="sudo docker"
            info "$(m "Uso sudo per Docker: il tuo utente non è nel gruppo docker." \
                      'Using sudo for Docker: your user is not in the docker group.')"
        else
            fail "$(m 'Docker è installato ma non risponde.' 'Docker is installed but does not answer.')" \
                 "$(m 'Avvialo (sudo systemctl start docker) e rilancia il comando.' \
                      'Start it (sudo systemctl start docker) and run the command again.')"
        fi
    fi

    $DOCKER compose version >/dev/null 2>&1 \
        || fail "$(m 'Manca Docker Compose v2.' 'Docker Compose v2 is missing.')" \
                "$(m 'Su Debian/Ubuntu: sudo apt install docker-compose-plugin' 'On Debian/Ubuntu: sudo apt install docker-compose-plugin')"

    # Docker pulls the images of its own architecture.
    darch=$($DOCKER version --format '{{.Server.Arch}}' 2>/dev/null)
    case "$darch" in
        ''|"$ARCH") ;;
        *) check_arch "$darch"
           info "$(m "Docker usa immagini $ARCH." "Docker runs $ARCH images.")" ;;
    esac

    row "Docker" "$($DOCKER version --format '{{.Server.Version}}' 2>/dev/null), Compose $($DOCKER compose version --short 2>/dev/null)"
}

# Processor, threads, AVX2 and memory, as Docker sees them (on a Mac that
# is the Docker Desktop VM, which is what the containers get).
# CPU_KIND: x86, apple (Apple M chips, fast like x86 with AVX2) or arm
# (Raspberry Pi and other ARM boards and servers). AVX2 means nothing on ARM.
check_hardware() {
    if [ "$OS" = Darwin ]; then
        CPU=$(sysctl -n machdep.cpu.brand_string 2>/dev/null)
        sysctl -n machdep.cpu.leaf7_features 2>/dev/null | grep -qi avx2 && AVX2=1 || AVX2=0
    else
        CPU=$(sed -n 's/^model name[[:space:]]*: //p' /proc/cpuinfo 2>/dev/null | head -n 1)
        grep -qw avx2 /proc/cpuinfo 2>/dev/null && AVX2=1 || AVX2=0
        if [ "$ARCH" = arm64 ]; then
            # The core from lscpu (Cortex-A76 on a Pi 5, Cortex-A72 on a Pi 4),
            # the board from the device tree when there is one.
            core=$(LC_ALL=C lscpu 2>/dev/null | sed -n 's/^Model name:[[:space:]]*//p' | head -n 1)
            [ "$core" = - ] && core=
            board=$(tr -d '\000' </proc/device-tree/model 2>/dev/null)
            CPU="${board:+$board, }${core:-$CPU}"
            CPU=${CPU%, }
        fi
    fi
    if [ "$ARCH" = amd64 ]; then CPU_KIND=x86
    elif [ "$OS" = Darwin ]; then CPU_KIND=apple
    else CPU_KIND=arm; fi
    CPU=$(printf '%s' "${CPU:-$(uname -m)}" | sed 's/([RTMrtm]*)//g; s/ CPU//; s/ @.*//; s/  */ /g')
    THREADS=$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)
    MEM_MB=$(( $($DOCKER info --format '{{.MemTotal}}' 2>/dev/null || echo 0) / 1048576 ))
    FREE_MB=
    if [ -r /proc/meminfo ]; then
        FREE_MB=$(awk '/^MemAvailable:/ {print int($2 / 1024)}' /proc/meminfo)
    fi
    if [ "$CPU_KIND" != x86 ]; then avx=", ARM64"
    elif [ "$AVX2" = 1 ]; then avx=", AVX2"; else avx=", $(m 'senza AVX2' 'no AVX2')"; fi
    row "$(m 'Processore' 'Processor')" "$CPU, $THREADS thread$avx"
    if [ -n "$FREE_MB" ]; then
        row "$(m 'Memoria' 'Memory')" "$(gb "$MEM_MB") GB ($(gb "$FREE_MB") GB $(m 'libera' 'free'))"
    else
        row "$(m 'Memoria' 'Memory')" "$(gb "$MEM_MB") GB"
    fi
}

# MB -> GB with one decimal, in the installer's style (7,1 or 7.1).
gb() {
    awk -v mb="$1" -v sep="$(m ',' '.')" 'BEGIN { s = sprintf("%.1f", mb / 1024); sub(/\./, sep, s); print s }'
}

first_free_port() {
    p=8080
    while [ "$p" -lt 8200 ] && port_busy "$p"; do p=$((p + 1)); done
    printf '%s' "$p"
}

# Free space of the nearest existing folder of $1: "free_kb" or human.
free_kb() {
    d=$1
    while [ ! -d "$d" ]; do d=$(dirname "$d"); done
    df -Pk "$d" 2>/dev/null | awk 'NR==2 {print $4}'
}
free_space() {
    free_kb "$1" | awk -v sep="$(m ',' '.')" '{
        k=$1; split("KB MB GB TB", u, " "); i=1
        while (k >= 1024 && i < 4) { k /= 1024; i++ }
        s = sprintf(k < 10 ? "%.1f" : "%.0f", k); sub(/\./, sep, s)
        printf "%s %s", s, u[i] }'
}

# Big disks mounted under /mnt, /media, /srv or /data: likely homes for files.
other_disks() {
    df -Pk 2>/dev/null | awk 'NR>1 && $2 > 50*1024*1024 && $6 ~ /^\/(mnt|media|srv|data)(\/|$)/ {print $6}'
}

# ── Access (shared with ./tidebox) ──────────────────────────────────────────

# How people reach the server, TIDEBOX_ACCESS in .env: "local" (the port on
# the home network), "domain" (the owner's own name, HTTPS by Caddy) or
# "tailscale" (private HTTPS by tailscale serve). These functions are
# loaded by main (eval) and copied into the ./tidebox helper by
# write_helper, so the installer and "./tidebox address" run the same
# checks. Their own variables start with a_ and never clobber the caller's.
address_lib() {
    cat <<'LIB'
a_ok()   { printf '  %s✓%s %s\n' "${OK:-}" "${R:-}" "$1"; }
a_warn() { printf '  %s!%s %s\n' "${WARN:-}" "${R:-}" "$1"; }
a_no()   { printf '  %s✗%s %s\n' "${KO:-}" "${R:-}" "$1"; }
a_note() { printf '    %s\n' "$1"; }

# Forwarded headers (X-Forwarded-For, -Proto, -Host) are believed from
# these addresses. Local mode: loopback, as always. Domain and Tailscale
# modes publish the app's port on 127.0.0.1 only (TIDEBOX_HTTP_BIND), so
# nothing on the network reaches the app except through the proxy: Caddy
# on the compose network, or a program of this machine (tailscale serve)
# through Docker's port forward, which arrives from the network's gateway.
# Both come from the stack's own subnet (TIDEBOX_SUBNET, fixed in
# docker-compose.yml), so trusting that subnet is safe there. ("*" is
# refused on purpose by config/trustedproxy.php.)
LOCAL_PROXIES=127.0.0.1,::1
proxied_proxies() { printf '127.0.0.1,::1,%s' "$1"; }

# subnet_pick: a /24 for the stack's network that overlaps no Docker
# network and no route of this machine.
subnet_pick() {
    a_used=$( { $DOCKER network inspect --format '{{range .IPAM.Config}}{{.Subnet}} {{end}}' $($DOCKER network ls -q) 2>/dev/null
                if command -v ip >/dev/null 2>&1; then ip -4 route 2>/dev/null | awk '{ print $1 }'; fi
              } | tr ' ' '\n' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+(/[0-9]+)?$')
    for a_c in 172.31.250.0/24 172.31.251.0/24 172.31.252.0/24 172.31.253.0/24 172.31.254.0/24 10.250.250.0/24; do
        if printf '%s\n' "$a_used" | awk -v c="$a_c" '
            function ip(s,  p) { split(s, p, "."); return ((p[1] * 256 + p[2]) * 256 + p[3]) * 256 + p[4] }
            function size(s,  a) { return split(s, a, "/") > 1 ? 2 ^ (32 - a[2]) : 1 }
            function lo(s,  a) { split(s, a, "/"); return ip(a[1]) - ip(a[1]) % size(s) }
            $0 != "" && lo(c) <= lo($0) + size($0) - 1 && lo($0) <= lo(c) + size(c) - 1 { bad = 1 }
            END { exit bad }'; then
            printf '%s' "$a_c"
            return 0
        fi
    done
    return 1
}
subnet_valid() {
    printf '%s' "$1" | grep -Eq '^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}/[0-9]{1,2}$'
}

# The stack's network with that fixed subnet (end of docker-compose.yml).
networks_block() {
    cat <<'YAML'

# The stack's own network, on a fixed subnet (TIDEBOX_SUBNET): behind
# Caddy or tailscale serve the app believes forwarded headers from it only.
networks:
  default:
    ipam:
      config:
        - subnet: ${TIDEBOX_SUBNET:?}
YAML
}

port_busy() {
    if command -v ss >/dev/null 2>&1; then
        ss -ltnH 2>/dev/null | awk '{print $4}' | grep -q "[:.]$1\$"
    elif command -v lsof >/dev/null 2>&1; then
        lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1
    elif command -v netstat >/dev/null 2>&1; then
        netstat -an 2>/dev/null | grep LISTEN | grep -q "[:.]$1 "
    else
        return 1
    fi
}

host_address() {
    a_ip=
    if command -v ip >/dev/null 2>&1; then
        a_ip=$(ip route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") {print $(i+1); exit}}')
    fi
    [ -z "$a_ip" ] && [ "$(uname -s)" = Darwin ] && a_ip=$(ipconfig getifaddr en0 2>/dev/null)
    [ -z "$a_ip" ] && a_ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    printf '%s' "${a_ip:-localhost}"
}

# The names the browser may use for this server: its address ($ADDRESS),
# its host name (also .local, mDNS), localhost.
trusted_hosts() {
    a_host=$(hostname 2>/dev/null | cut -d. -f1)
    printf '%s' "$ADDRESS"
    [ -n "$a_host" ] && printf ',%s,%s.local' "$a_host" "$a_host"
    printf ',localhost,127.0.0.1'
}

# hosts_merge LIST DROP ADD: the comma list LIST without the name DROP,
# plus the names of ADD, each once (names the owner added stay).
hosts_merge() {
    { printf '%s\n' "$1" | tr ',' '\n' | grep -vxF -e "$2"; printf '%s\n' "$3" | tr ',' '\n'; } |
        awk '{ gsub(/[[:space:]]/, "") } $0 != "" && !seen[$0]++ { out = out (out == "" ? "" : ",") $0 } END { print out }'
}

# The host of an address: https://cloud.example.org:8443/x -> cloud.example.org
url_host() { printf '%s' "$1" | sed 's#^[a-z]*://##; s#[:/].*$##'; }

# domain_valid NAME: a public name a certificate can be issued for, set in
# A_NAME (lower case, no scheme, no trailing dot).
domain_valid() {
    A_NAME=$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed 's#^[a-z]*://##; s#/.*$##; s/\.$//')
    [ "${#A_NAME}" -le 253 ] || return 1
    case "$A_NAME" in
        ''|*[!a-z0-9.-]*|.*|*.|*..*|-*|*-|*.-*|*-.*) return 1 ;;
        *.*) ;;
        *) return 1 ;;
    esac
    case "$A_NAME" in
        *[!0-9.]*) ;;
        *) return 1 ;;
    esac
    case "$A_NAME" in
        localhost|*.localhost|*.local|*.internal|*.home.arpa|*.lan) return 1 ;;
    esac
    return 0
}

# An e-mail for the certificate authority: empty, or a plain address.
email_valid() {
    case "$1" in
        '') return 0 ;;
        *[!A-Za-z0-9@._+-]*|*@*@*|@*|*@) return 1 ;;
        *@*.*) return 0 ;;
    esac
    return 1
}

# What NAME resolves to here (no outside service is asked).
domain_addresses() {
    if command -v getent >/dev/null 2>&1; then
        getent ahosts "$1" 2>/dev/null | awk '{ print $1 }'
    elif command -v host >/dev/null 2>&1; then
        host "$1" 2>/dev/null | awk '/has (IPv6 )?address/ { print $NF }'
    elif command -v nslookup >/dev/null 2>&1; then
        nslookup "$1" 2>/dev/null | awk '/^Name:/ { n = 1; next } n && /^Address/ { print $NF }'
    fi | awk '!seen[$0]++' | tr '\n' ' ' | sed 's/ *$//'
}

a_private() {
    case "$1" in
        10.*|127.*|192.168.*|169.254.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*|100.6[4-9].*|100.[7-9][0-9].*|100.1[01][0-9].*|100.12[0-7].*|fc*|fd*|fe80*|::1) return 0 ;;
    esac
    return 1
}

# domain_check NAME APP_PORT [ours]: the checks before HTTPS with an own
# name. "ours": Caddy of this install already holds ports 80 and 443.
domain_check() {
    a_busy=
    if [ "${3:-}" != ours ]; then
        for a_p in 80 443; do
            if [ "$a_p" = "$2" ] || port_busy "$a_p"; then a_busy="$a_busy $a_p"; fi
        done
    fi
    if [ -n "$a_busy" ]; then
        a_no "$(m "Porta già usata su questo server:$a_busy. Per HTTPS servono libere la 80 e la 443." "Port already in use on this server:$a_busy. HTTPS needs 80 and 443 free.")"
        return 1
    fi
    a_ok "$(m 'Porte 80 e 443 libere' 'Ports 80 and 443 free')"
    if ! command -v getent >/dev/null 2>&1 && ! command -v host >/dev/null 2>&1 && ! command -v nslookup >/dev/null 2>&1; then
        a_warn "$(m "Non posso controllare il DNS qui (mancano getent, host e nslookup)." "Cannot check DNS here (no getent, host or nslookup).")"
    else
        a_ips=$(domain_addresses "$1")
        if [ -z "$a_ips" ]; then
            a_warn "$(m "$1 non risolve ancora: un record DNS nuovo può richiedere tempo. Vado avanti." "$1 does not resolve yet: a new DNS record can take a while. Carrying on.")"
        else
            a_ok "$1 → $a_ips"
            for a_ip in $a_ips; do
                if a_private "$a_ip"; then
                    a_warn "$(m "$a_ip è un indirizzo privato: per il certificato $1 deve puntare all'indirizzo pubblico di casa." "$a_ip is a private address: for a certificate, $1 must point to your public (home) address.")"
                    break
                fi
            done
        fi
    fi
    a_note "$(m "Sul router inoltra le porte TCP 80 e 443 a $(host_address), questo server." "On the router, forward TCP ports 80 and 443 to $(host_address), this server.")"
}

# tailscale, with sudo when the user is not its operator. "tailscale
# serve" may wait for HTTPS to be enabled: cut after 60 s where timeout
# exists, its link is in the output.
ts_run() {
    a_t=
    command -v timeout >/dev/null 2>&1 && a_t="timeout 60"
    a_rc=0
    a_out=$($a_t tailscale "$@" 2>&1) || a_rc=$?
    if [ "$a_rc" != 0 ] && [ "$(id -u)" != 0 ] && [ -n "${SUDO:-}" ]; then
        case "$a_out" in
            *denied*|*Denied*|*permission*|*operator*|*sudo*|*root*)
                a_rc=0
                a_out=$($SUDO $a_t tailscale "$@" 2>&1) || a_rc=$? ;;
        esac
    fi
    printf '%s\n' "$a_out"
    return "$a_rc"
}

# TS_NAME: this machine's name on Tailscale, when the CLI is there and
# logged in; TS_CERTS=1 when the tailnet has HTTPS certificates on;
# otherwise TS_WHY says what is missing.
ts_detect() {
    TS_NAME=; TS_CERTS=0; TS_WHY=
    if ! command -v tailscale >/dev/null 2>&1; then
        TS_WHY=$(m 'Tailscale non è installato su questo server' 'Tailscale is not installed on this server')
        return 1
    fi
    a_js=$(tailscale status --json 2>/dev/null | tr -d ' \t\r\n')
    case "$a_js" in
        *'"BackendState":"Running"'*) ;;
        *) TS_WHY=$(m 'Tailscale non è connesso: prima «tailscale up»' 'Tailscale is not logged in: run "tailscale up" first')
           return 1 ;;
    esac
    TS_NAME=$(printf '%s' "$a_js" | sed -n 's/.*"Self":{[^}]*"DNSName":"\([^"]*\)".*/\1/p' | sed 's/\.$//')
    if [ -z "$TS_NAME" ]; then
        TS_WHY=$(m 'Tailscale non dà un nome a questo server: attiva MagicDNS' 'Tailscale gives this server no name: turn on MagicDNS')
        return 1
    fi
    case "$a_js" in *'"CertDomains":["'*) TS_CERTS=1 ;; esac
    return 0
}

ts_url() { if [ "$2" = 443 ]; then printf 'https://%s' "$1"; else printf 'https://%s:%s' "$1" "$2"; fi; }

# ts_target STATUS_JSON PORT: where tailscale serve sends HTTPS on PORT.
ts_target() {
    printf '%s' "$1" | sed -n "s/.*:$2\":{\"Handlers\":{\"\/\":{\"Proxy\":\"\([^\"]*\)\".*/\1/p" | head -n 1
}
# ts_handlers STATUS_JSON PORT: how many paths tailscale serve answers on PORT.
ts_handlers() {
    printf '%s' "$1" | awk -v k=":$2\":{\"Handlers\":{" '{
        i = index($0, k); if (!i) { print 0; exit }
        s = substr($0, i + length(k)); j = index(s, "}}"); if (j) s = substr(s, 1, j)
        print gsub(/":[{]/, "", s) }'
}
a_is_ours() {
    case "$1" in
        "http://127.0.0.1:$2"|"http://127.0.0.1:$2/"|"http://localhost:$2"|"http://localhost:$2/") return 0 ;;
    esac
    return 1
}

# ts_status: tailscale serve status --json without blanks, in A_ST. A
# status that cannot be read stops the caller: it never means "free".
ts_status() {
    a_rc=0
    A_ST=$(ts_run serve status --json) || a_rc=$?
    if [ "$a_rc" != 0 ]; then
        a_no "$(m 'Non riesco a leggere tailscale serve status:' 'Cannot read tailscale serve status:')"
        printf '%s\n' "$A_ST" | tail -n 3 | sed 's/^/    /'
        return 1
    fi
    A_ST=$(printf '%s' "$A_ST" | tr -d ' \t\r\n')
}

# ts_pick_port APP_PORT [WANTED]: the HTTPS port on Tailscale, in TS_PORT:
# WANTED, else 443, else the first of 8443-8449 free or already ours.
ts_pick_port() {
    TS_PORT=
    case "${2:-}" in
        *[!0-9]*) a_no "$(m "Porta non valida: $2" "Not a port: $2")"; return 1 ;;
    esac
    ts_status || return 1
    a_st=$A_ST
    for a_p in ${2:-443 8443 8444 8445 8446 8447 8448 8449}; do
        case "$a_st" in
            *"\"$a_p\":{"*) a_is_ours "$(ts_target "$a_st" "$a_p")" "$1" && { TS_PORT=$a_p; return 0; } ;;
            *) TS_PORT=$a_p; return 0 ;;
        esac
    done
    if [ -n "${2:-}" ]; then
        a_no "$(m "Su Tailscale la porta $2 serve già altro." "On Tailscale, port $2 already serves something else.")"
    else
        a_no "$(m 'Su Tailscale le porte 443 e 8443-8449 servono già altro.' 'On Tailscale, ports 443 and 8443-8449 already serve something else.')"
    fi
    return 1
}

# ts_serve_on PORT APP_PORT: HTTPS on PORT of the Tailscale name, to the
# app on this machine; kept across reboots (--bg).
ts_serve_on() {
    a_rc=0
    a_out=$(ts_run serve --bg --https="$1" "http://127.0.0.1:$2") || a_rc=$?
    if [ "$a_rc" = 0 ]; then
        a_ok "$(m 'Tailscale serve attivo' 'Tailscale serve on'): $(ts_url "$TS_NAME" "$1") → 127.0.0.1:$2"
        return 0
    fi
    a_link=$(printf '%s\n' "$a_out" | grep -o 'https://[^ ]*' | grep -v '\.ts\.net' | head -n 1)
    if [ -n "$a_link" ]; then
        a_no "$(m 'Tailscale chiede di attivare HTTPS per il tuo tailnet. Aprilo qui, poi riprova:' 'Tailscale asks to enable HTTPS for your tailnet. Open this, then try again:')"
        a_note "$a_link"
    else
        a_no "$(m 'tailscale serve non è riuscito:' 'tailscale serve failed:')"
        printf '%s\n' "$a_out" | tail -n 5 | sed 's/^/    /'
    fi
    return 1
}

# ts_serve_off PORT APP_PORT: removes the entry on PORT, only when it is
# the one that leads to this install. "--https=N off" may drop every path
# on that port, so it is used only when our "/" is the only one there;
# otherwise only our path goes ("--set-path=/").
ts_serve_off() {
    if ! ts_status; then
        a_warn "$(m "Non tolgo la voce di tailscale serve sulla porta $1: controlla con tailscale serve status." "Not removing the tailscale serve entry on port $1: check it with tailscale serve status.")"
        return 0
    fi
    a_is_ours "$(ts_target "$A_ST" "$1")" "$2" || return 0
    if [ "$(ts_handlers "$A_ST" "$1")" = 1 ]; then
        set -- "$1" "$2" --https="$1"
    else
        set -- "$1" "$2" --https="$1" --set-path=/
    fi
    if ts_run serve "$3" ${4:+"$4"} off >/dev/null; then
        a_ok "$(m "Tolta la voce di tailscale serve sulla porta $1" "Removed the tailscale serve entry on port $1")"
    else
        a_warn "$(m "Non riesco a togliere la voce di tailscale serve sulla porta $1: sudo tailscale serve $3 ${4:+$4 }off" "Cannot remove the tailscale serve entry on port $1: sudo tailscale serve $3 ${4:+$4 }off")"
    fi
}

# caddyfile_write FILE NAME EMAIL. Written in place (a new file would not
# reach the running container through its bind mount).
caddyfile_write() {
    {
        printf '# Tidebox (./tidebox address): Caddy gets the certificate for this name\n'
        printf '# and renews it by itself. Request bodies stream through with no size\n'
        printf '# limit; a transfer may pause for up to an hour (Caddy stops idle ones\n'
        printf '# after a minute by default), as in the nginx inside the app.\n'
        printf '{\n'
        if [ -n "$3" ]; then printf '\temail %s\n' "$3"; fi
        printf '\tservers {\n\t\ttimeouts {\n\t\t\tread_body_idle 1h\n\t\t\twrite_idle 1h\n\t\t}\n\t}\n}\n\n'
        printf '%s {\n\treverse_proxy app:8080\n}\n' "$2"
    } >"$1"
}

# The Caddy service of docker-compose.yml: written by the installer, added
# by ./tidebox address to files written before it existed.
proxy_service() {
    cat <<'YAML'

  # Optional (COMPOSE_PROFILES=https, set by ./tidebox address domain):
  # HTTPS for your own domain. Caddy gets and renews the certificate
  # (Caddyfile next to this file) and passes every request to the app.
  proxy:
    image: caddy:2
    profiles: ["https"]
    restart: unless-stopped
    ports:
      - "80:80"
      - "443:443"
      - "443:443/udp"
    volumes:
      - ./Caddyfile:/etc/caddy/Caddyfile:ro
      - ${TIDEBOX_DATA_DIR:?}/caddy/data:/data
      - ${TIDEBOX_DATA_DIR:?}/caddy/config:/config
    depends_on:
      - app
    security_opt:
      - no-new-privileges:true
    logging:
      driver: json-file
      options:
        max-size: 10m
        max-file: "3"
YAML
}

wait_app() {
    a_i=0
    while [ "$a_i" -lt 60 ]; do
        curl -fsS -o /dev/null --max-time 5 "http://127.0.0.1:$1/up" 2>/dev/null && return 0
        a_i=$((a_i + 1))
        sleep 2
    done
    return 1
}

# A valid certificate for NAME, asked of Caddy on this machine.
cert_check() {
    curl -fsS -o /dev/null --max-time 10 --resolve "$1:443:127.0.0.1" "https://$1/up" 2>/dev/null
}

# What Caddy's log says about a certificate that does not come.
cert_diagnose() {
    a_log=$(compose logs --no-color --tail 80 proxy 2>&1)
    a_said=0
    case "$a_log" in
        *rateLimited*|*"rate limit"*|*"too many certificates"*)
            a_warn "$(m 'Troppe richieste di certificato per questo nome: Caddy riproverà più tardi.' 'Too many certificate requests for this name: Caddy will try again later.')"
            a_said=1 ;;
    esac
    case "$a_log" in
        *NXDOMAIN*|*"acme:error:dns"*|*"no valid A records"*)
            a_warn "$(m "$1 non punta ancora a nessun indirizzo: controlla il record DNS." "$1 does not point anywhere yet: check its DNS record.")"
            a_said=1 ;;
    esac
    case "$a_log" in
        *"acme:error:connection"*|*"Timeout during connect"*|*"onnection refused"*|*"likely firewall problem"*)
            a_warn "$(m "Da fuori non si raggiunge questo server: sul router inoltra le porte TCP 80 e 443 a $(host_address)." "This server cannot be reached from outside: on the router, forward TCP ports 80 and 443 to $(host_address).")"
            a_said=1 ;;
    esac
    case "$a_log" in
        *"acme:error:unauthorized"*|*"Invalid response from"*)
            a_warn "$(m "$1 punta a un'altra macchina, o il router manda le porte 80 e 443 altrove." "$1 points to another machine, or the router sends ports 80 and 443 elsewhere.")"
            a_said=1 ;;
    esac
    [ "$a_said" = 1 ] || a_warn "$(m 'Il certificato non è ancora arrivato: dettagli con ./tidebox logs proxy' 'The certificate has not arrived yet: details with ./tidebox logs proxy')"
}

# cert_wait NAME APP_PORT: up to 90 s for the first certificate. Never
# fatal: Caddy keeps trying by itself.
cert_wait() {
    printf '  %s•%s %s… ' "${AC:-}" "${R:-}" "$(m 'Aspetto il certificato HTTPS (fino a 90 secondi)' 'Waiting for the HTTPS certificate (up to 90 seconds)')"
    a_end=$(($(date +%s) + 90))
    while :; do
        if cert_check "$1"; then
            printf '%s✓%s\n' "${OK:-}" "${R:-}"
            a_ok "$(m 'Certificato ottenuto: si rinnova da solo.' 'Certificate obtained: it renews by itself.')"
            return 0
        fi
        [ "$(date +%s)" -lt "$a_end" ] || break
        sleep 3
    done
    printf '%s!%s\n' "${WARN:-}" "${R:-}"
    cert_diagnose "$1"
    a_note "$(m 'Caddy continua a riprovare da solo: appena il problema è risolto, il certificato arriva.' 'Caddy keeps trying by itself: once the problem is fixed, the certificate arrives.')"
    a_note "$(m "Intanto, da un tuo computer: ssh -L 8080:127.0.0.1:$2 $(id -un)@$(host_address)" "Meanwhile, from your computer: ssh -L 8080:127.0.0.1:$2 $(id -un)@$(host_address)")"
    a_note "$(m "poi apri http://localhost:8080 (anche il link di setup, con http://localhost:8080 al posto di https://$1)." "then open http://localhost:8080 (the setup link too, with http://localhost:8080 in place of https://$1).")"
    a_note "$(m 'Per tornare alla rete di casa: ./tidebox address local' 'To go back to the home network: ./tidebox address local')"
    return 0
}

# access_after_start MODE NAME URL APP_PORT: the check once it runs.
access_after_start() {
    case "$1" in
        domain) cert_wait "$2" "$4" ;;
        tailscale)
            if curl -fsS -o /dev/null --max-time 15 "$3/up" 2>/dev/null; then
                a_ok "$(m "Risponde su $3" "Answering at $3")"
            else
                a_warn "$(m "$3 non risponde da questo server, che a volte non può raggiungere sé stesso: provalo da un altro dispositivo del tuo Tailscale." "$3 does not answer from this server, which sometimes cannot reach itself: try it from another device on your Tailscale.")"
            fi ;;
    esac
    return 0
}
LIB
}

# ── Choices ─────────────────────────────────────────────────────────────────

choose_place() {
    if [ "$(id -u)" = 0 ]; then home_dir=/opt/tidebox; else home_dir=$HOME/tidebox; fi
    DIR=${TIDEBOX_DIR:-$home_dir}
    PROJECT=${TIDEBOX_NAME:-tidebox}
    IMAGE=${TIDEBOX_IMAGE:-$DEFAULT_IMAGE}
    ML_IMAGE=${TIDEBOX_ML_IMAGE:-$DEFAULT_ML_IMAGE}
    MODELS_URL=${TIDEBOX_MODELS_URL:-$DEFAULT_MODELS_URL}

    if [ -f "$DIR/.installed" ]; then
        say ""
        say "  $(m "Tidebox è già installato in $DIR." "Tidebox is already installed in $DIR.")"
        # The only thing a new run changes: the helper, so an older install
        # gets the commands added since (./tidebox ml on...). Files,
        # settings and containers are left alone.
        if write_helper; then
            say "  $(m 'Ho aggiornato il comando ./tidebox.' 'The ./tidebox command is now up to date.')"
        fi
        say "  $(m 'Per gestirlo:' 'To manage it:') ${AC}cd $DIR && ./tidebox update | status | ml on${R}"
        exit 0
    fi
    if [ -f "$DIR/.env" ]; then
        resume
        return
    fi

    section "$(m 'Dove e come' 'Where and how')"
    disks=$(other_disks)
    if [ -n "$disks" ]; then
        say "  $(m 'Dischi trovati:' 'Disks found:')"
        for disk in $disks; do info "  $disk  ($(free_space "$disk") $(m 'liberi' 'free'))"; done
        say ""
    fi
    ask "$(m 'Dove tengo i tuoi file?' 'Where should your files live?')" "${TIDEBOX_DATA:-$DIR/data}"
    DATA=$REPLY
    case "$DATA" in
        /*) ;;
        "~"*) DATA="$HOME${DATA#\~}" ;;
        *) DATA="$(pwd)/$DATA" ;;
    esac
    info "$(m 'Spazio libero lì' 'Free space there'): $(free_space "$DATA")"
    say ""

    while :; do
        ask "$(m 'Su quale porta rispondo?' 'Which port should it answer on?')" "${TIDEBOX_PORT:-$(first_free_port)}"
        PORT=$REPLY
        case "$PORT" in
            ''|*[!0-9]*) say "  $(m 'Scrivi un numero, per esempio 8080.' 'Type a number, for example 8080.')" ;;
            *) if port_busy "$PORT"; then
                   say "  $(m "La porta $PORT è già usata da un altro programma." "Port $PORT is already in use.")"
                   [ "$INTERACTIVE" = 1 ] || fail "$(m "Porta $PORT occupata." "Port $PORT is taken.")"
               else
                   break
               fi ;;
        esac
    done

    ADDRESS=$(host_address)
    choose_access
}

# How people reach it: the home network (default), an own domain with
# automatic HTTPS, or Tailscale. The checks are the ones of ./tidebox
# address (address_lib); nothing changes before the summary's yes.
ACCESS=local
DOMAIN=
ACME_EMAIL=
TS_NAME=
TS_PORT=
choose_access() {
    section "$(m 'Come ci arrivi' 'How you reach it')"
    ts_detect || :
    choice=${TIDEBOX_ACCESS:-}
    while :; do
        if [ -z "$choice" ] && [ "$INTERACTIVE" != 1 ]; then
            choice=local
        fi
        if [ -z "$choice" ]; then
            say "    ${AC}1${R}  $(m 'Dalla rete di casa' 'From your home network')  ${D}http://$ADDRESS:$PORT${R}"
            say "    ${AC}2${R}  $(m 'Con un tuo dominio, HTTPS automatico' 'With your own domain, automatic HTTPS')  ${D}$(m 'es.' 'e.g.') cloud.example.org${R}"
            if [ -n "$TS_NAME" ]; then
                say "    ${AC}3${R}  $(m 'Con Tailscale, HTTPS privato per i tuoi dispositivi' 'With Tailscale, private HTTPS for your devices')  ${D}https://$TS_NAME${R}"
            else
                say "    ${AC}3${R}  $(m 'Con Tailscale, HTTPS privato per i tuoi dispositivi' 'With Tailscale, private HTTPS for your devices')  ${D}($TS_WHY)${R}"
            fi
            info "$(m 'Il dominio richiede un record DNS e le porte 80 e 443 inoltrate dal router; Tailscale nessuna delle due.' \
                      'A domain needs a DNS record and ports 80 and 443 forwarded on the router; Tailscale needs neither.')"
            ask "$(m 'Scegli' 'Choose')" 1
            case "$REPLY" in
                1|l*) choice=local ;;
                2|d*) choice=domain ;;
                3|t*) choice=tailscale ;;
                *) continue ;;
            esac
            say ""
        fi
        case "$choice" in
            local) ACCESS=local; break ;;
            domain) if access_domain; then ACCESS=domain; break; fi ;;
            tailscale) if access_tailscale; then ACCESS=tailscale; break; fi ;;
            *) fail "$(m "TIDEBOX_ACCESS=$choice: usa local, domain o tailscale." "TIDEBOX_ACCESS=$choice: use local, domain or tailscale.")" ;;
        esac
        [ "$INTERACTIVE" = 1 ] || fail "$(m "Non posso preparare l'accesso «$choice»." "Cannot set up the \"$choice\" access.")"
        say "  $(m 'Scegli un altro modo.' 'Pick another way.')"
        say ""
        choice=
    done
    access_url
}

access_domain() {
    while :; do
        ask "$(m 'Il tuo dominio' 'Your domain')" "${TIDEBOX_DOMAIN:-}"
        if domain_valid "$REPLY"; then
            DOMAIN=$A_NAME
            break
        fi
        if [ -n "$REPLY" ]; then
            say "  $(m "«$REPLY» non va: serve un nome pubblico come cloud.example.org (niente indirizzi IP, .local, .lan)." \
                       "\"$REPLY\" will not do: it takes a public name such as cloud.example.org (no IP address, .local, .lan).")"
        elif [ "$INTERACTIVE" != 1 ]; then
            say "  $(m 'Manca il nome: TIDEBOX_DOMAIN=cloud.example.org' 'The name is missing: TIDEBOX_DOMAIN=cloud.example.org')"
        fi
        [ "$INTERACTIVE" = 1 ] || return 1
    done
    while :; do
        ask "$(m "E-mail per l'autorità dei certificati (facoltativa)" 'E-mail for the certificate authority (optional)')" "${TIDEBOX_ACME_EMAIL:-}"
        if email_valid "$REPLY"; then
            ACME_EMAIL=$REPLY
            break
        fi
        say "  $(m "«$REPLY» non sembra un indirizzo e-mail." "\"$REPLY\" does not look like an e-mail address.")"
        [ "$INTERACTIVE" = 1 ] || return 1
    done
    say ""
    domain_check "$DOMAIN" "$PORT"
}

access_tailscale() {
    if [ -z "$TS_NAME" ]; then
        say "  $TS_WHY."
        return 1
    fi
    ts_pick_port "$PORT" "${TIDEBOX_TAILSCALE_PORT:-}" || return 1
    if [ "$TS_PORT" != 443 ] && [ -z "${TIDEBOX_TAILSCALE_PORT:-}" ]; then
        info "$(m "Su Tailscale la porta 443 serve già altro: propongo la $TS_PORT." "On Tailscale, port 443 already serves something else: proposing $TS_PORT.")"
        ask "$(m 'Porta HTTPS su Tailscale' 'HTTPS port on Tailscale')" "$TS_PORT"
        if [ "$REPLY" != "$TS_PORT" ]; then
            ts_pick_port "$PORT" "$REPLY" || return 1
        fi
    fi
    a_ok "$(ts_url "$TS_NAME" "$TS_PORT")"
    if [ "$TS_CERTS" != 1 ]; then
        a_warn "$(m 'I certificati HTTPS del tuo tailnet non risultano attivi: Tailscale darà il link per attivarli.' \
                    'HTTPS certificates do not look enabled for your tailnet: Tailscale will give the link to enable them.')"
    fi
}

access_url() {
    case "$ACCESS" in
        domain)    URL="https://$DOMAIN" ;;
        tailscale) URL=$(ts_url "$TS_NAME" "$TS_PORT") ;;
        *)         URL="http://$ADDRESS:$PORT" ;;
    esac
}

# A run that stopped half way (no .installed yet): same choices and
# secrets, read back from .env; the images become the ones of this
# installer. Every start step can run again safely.
RESUME=0
env_value() { sed -n "s/^$1=//p" "$DIR/.env" | head -n 1; }
resume() {
    RESUME=1
    DATA=$(env_value TIDEBOX_DATA_DIR)
    PORT=$(env_value TIDEBOX_HTTP_PORT)
    URL=$(env_value APP_URL)
    SETUP_TOKEN=$(env_value TIDEBOX_SETUP_TOKEN)
    PROJECT=$(env_value COMPOSE_PROJECT_NAME)
    case "$(env_value COMPOSE_PROFILES)" in *ml*) ML=1 ;; *) ML=0 ;; esac
    ACCESS=$(env_value TIDEBOX_ACCESS)
    ACCESS=${ACCESS:-local}
    DOMAIN=$(env_value TIDEBOX_DOMAIN)
    ACME_EMAIL=$(env_value TIDEBOX_ACME_EMAIL)
    TS_PORT=$(env_value TIDEBOX_TAILSCALE_HTTPS_PORT)
    [ -n "$DATA" ] && [ -n "$URL" ] && [ -n "$SETUP_TOKEN" ] \
        || fail "$(m "La configurazione in $DIR/.env è incompleta." "The configuration in $DIR/.env is incomplete.")" \
                "$(m "Spostala o cancellala e rilancia il comando." 'Move or delete it and run the command again.')"
    section "$(m 'Riprendo' 'Resuming')"
    say "  $(m "Un'installazione precedente si è fermata a metà: la riprendo con le stesse scelte." \
                'An earlier installation stopped half way: resuming it with the same choices.')"
    say ""
    row "$(m 'Cartella' 'Folder')" "$DIR"
    row "$(m 'File' 'Files')" "$DATA"
    row "$(m 'Indirizzo' 'Address')" "$URL"
    if [ "$ML" = 1 ]; then row "$(m 'Ricerca' 'Smart search')" "$(m 'attiva' 'on')"; else row "$(m 'Ricerca' 'Smart search')" "$(m 'spenta' 'off')"; fi
    say ""
    yesno "$(m 'Riprendo?' 'Resume?')" y \
        || fail "$(m "Non ho cambiato niente. Per ricominciare da capo, cancella $DIR." "Nothing was changed. To start over, delete $DIR.")"
    tmp="$DIR/.env.tmp"
    sed -e "s#^TIDEBOX_IMAGE=.*#TIDEBOX_IMAGE=$IMAGE#" -e "s#^TIDEBOX_ML_IMAGE=.*#TIDEBOX_ML_IMAGE=$ML_IMAGE#" "$DIR/.env" >"$tmp" \
        && chmod 600 "$tmp" && mv "$tmp" "$DIR/.env"
    section "$(m 'Installazione' 'Installing')"
    case "$ACCESS" in
        domain)
            # Never let Docker create ./Caddyfile as a folder.
            caddyfile_write "$DIR/Caddyfile" "$DOMAIN" "$ACME_EMAIL" \
                || fail "$(m "Non posso scrivere $DIR/Caddyfile." "Cannot write $DIR/Caddyfile.")" ;;
        tailscale)
            # The entry may be missing when the last run stopped right on it.
            TS_NAME=$(url_host "$URL")
            ts_status || fail "$(m 'Tailscale non risponde.' 'Tailscale does not answer.')"
            if ! a_is_ours "$(ts_target "$A_ST" "${TS_PORT:-443}")" "$PORT"; then
                ts_serve_on "${TS_PORT:-443}" "$PORT" \
                    || fail "$(m 'Installazione fermata.' 'Installation stopped.')" \
                            "$(m 'Quando è risolto, rilancia lo stesso comando: riprende da qui.' 'Once fixed, run the same command again: it resumes from here.')"
            fi ;;
    esac
}

# The optional ML service: what it does, what it needs, what this machine
# has, a recommendation, a question whose default follows it.
choose_ml() {
    section "$(m 'Ricerca intelligente nelle foto' 'Smart photo search') ${D}($(m 'facoltativa' 'optional'))${R}"
    info "$(m 'Cerca le foto per quello che mostrano («spiaggia», «cane») e trova gli scatti simili.' \
              'Find photos by what they show ("beach", "dog") and spot similar shots.')"
    info "$(m 'Gira tutto sul tuo server: nessuna foto esce di casa.' 'It all runs on your server: no photo leaves home.')"
    say ""
    case "$CPU_KIND" in
        x86)
            row "$(m 'Serve' 'Needs')" "$(m '~1 GB di RAM, ~630 MB di modello, CPU con AVX2' '~1 GB of RAM, ~630 MB model, a CPU with AVX2')"
            row "$(m 'Questo server' 'This server')" "$THREADS thread, $(gb "$MEM_MB") GB RAM$( [ "$AVX2" = 1 ] && printf ', AVX2' || m ', senza AVX2' ', no AVX2')" ;;
        apple)
            row "$(m 'Serve' 'Needs')" "$(m '~1 GB di RAM, ~630 MB di modello' '~1 GB of RAM, ~630 MB model')"
            row "$(m 'Questo server' 'This server')" "$THREADS thread, $(gb "$MEM_MB") GB RAM" ;;
        arm)
            row "$(m 'Serve' 'Needs')" "$(m '~1 GB di RAM, ~630 MB di modello; su ARM meglio 8 GB e 4 thread' '~1 GB of RAM, ~630 MB model; on ARM, 8 GB and 4 threads')"
            row "$(m 'Questo server' 'This server')" "$THREADS thread, $(gb "$MEM_MB") GB RAM, ARM64" ;;
    esac
    say ""

    # Threads the service may use, and a rough speed: about 0.27 s of one
    # core per photo with AVX2 (measured on a Ryzen 5 5500U), three times
    # that without. Apple M chips: counted like AVX2. ARM boards: 1 s, an
    # estimate (not measured yet: to be measured on a Raspberry Pi 5; a Pi 4
    # is slower), so the message says "estimate".
    ML_THREADS=$((THREADS / 2))
    [ "$ML_THREADS" -lt 1 ] && ML_THREADS=1
    [ "$ML_THREADS" -gt 4 ] && ML_THREADS=4
    if [ "$CPU_KIND" = arm ]; then factor=100
    elif [ "$AVX2" = 1 ] || [ "$CPU_KIND" = apple ]; then factor=27; else factor=81; fi
    minutes=$(( 10000 * factor / ML_THREADS / 100 / 60 ))
    disk_mb=$(( $(free_kb "$DATA") / 1024 ))

    if [ "$CPU_KIND" = x86 ] && [ "$AVX2" != 1 ]; then
        level=no
        why=$(m "il processore non ha AVX2: l'analisi sarebbe molto lenta." 'the processor has no AVX2: analysis would be very slow.')
    elif [ "$MEM_MB" -lt 3500 ]; then
        level=no
        why=$(m "con $(gb "$MEM_MB") GB di RAM Tidebox e la ricerca starebbero stretti (ne servono almeno 4)." \
                "with $(gb "$MEM_MB") GB of RAM Tidebox and the search would be cramped (4 at least).")
    elif [ "$disk_mb" -lt 3072 ]; then
        level=no
        why=$(m 'poco spazio libero sul disco dei file.' 'little free space on the files disk.')
    elif [ "$CPU_KIND" = arm ]; then
        # 8 GB boards report a little less (7.6-7.9 GB).
        if [ "$MEM_MB" -lt 7000 ] || [ "$THREADS" -lt 4 ]; then
            level=maybe
            why=$(m 'funziona, ma su ARM sarà lenta e userà buona parte della memoria.' \
                    'it works, but on ARM it will be slow and use much of the memory.')
        else
            level=yes
            why=$(m 'funziona bene, ma su ARM la prima analisi richiede tempo.' \
                    'it works well, but on ARM the first analysis takes a while.')
        fi
    elif [ "$MEM_MB" -lt 6000 ] || [ "$THREADS" -lt 4 ]; then
        level=maybe
        why=$(m 'funziona, ma userà buona parte della memoria e la prima analisi sarà lenta.' \
                "it works, but it will use much of the memory and the first analysis will be slow.")
    else
        level=yes
        why=$(m 'questo server ha risorse in abbondanza.' 'this server has plenty of resources.')
    fi

    case "$level" in
        yes)   say "  ${OK}✓ $(m 'Consigliata' 'Recommended'):${R} $why"; default=y ;;
        maybe) say "  ${WARN}~ $(m 'Possibile' 'Possible'):${R} $why"; default=n ;;
        no)    say "  ${KO}✗ $(m 'Sconsigliata' 'Not recommended'):${R} $why"; default=n ;;
    esac
    if [ "$level" != no ] && [ "$CPU_KIND" = arm ]; then
        info "  $(m "La prima analisi di 10.000 foto richiede circa $minutes minuti (stima), poi solo le foto nuove." \
                    "The first analysis of 10,000 photos takes about $minutes minutes (estimate), then only new photos.")"
    elif [ "$level" != no ]; then
        info "  $(m "La prima analisi di 10.000 foto richiede circa $minutes minuti, poi solo le foto nuove." \
                    "The first analysis of 10,000 photos takes about $minutes minutes, then only new photos.")"
    fi
    say ""

    case "${TIDEBOX_ML:-}" in
        1) ML=1 ;;
        0) ML=0 ;;
        *) if yesno "$(m 'Attivo la ricerca intelligente?' 'Turn on smart search?')" "$default"; then ML=1; else ML=0; fi ;;
    esac
    [ "$ML" = 1 ] || info "$(m 'Puoi attivarla in seguito: docs/install.md.' 'You can turn it on later: docs/install.md.')"
}

summary() {
    section "$(m 'Riepilogo' 'Summary')"
    row "$(m 'Cartella' 'Folder')" "$DIR"
    row "$(m 'File' 'Files')" "$DATA"
    row "$(m 'Indirizzo' 'Address')" "$URL"
    if [ "$ML" = 1 ]; then
        row "$(m 'Ricerca' 'Smart search')" "$(m 'attiva' 'on') ${D}($(m 'scarico ~630 MB' 'downloads ~630 MB'))${R}"
    else
        row "$(m 'Ricerca' 'Smart search')" "$(m 'spenta' 'off')"
    fi
    say ""
    yesno "$(m 'Procedo?' 'Go ahead?')" y \
        || fail "$(m 'Installazione annullata: non ho cambiato niente.' 'Installation cancelled: nothing was changed.')"
}

# ── Files ───────────────────────────────────────────────────────────────────

random_hex() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }

make_dir() {
    mkdir -p "$1" 2>/dev/null && return 0
    [ -n "$SUDO" ] || return 1
    $SUDO mkdir -p "$1" && $SUDO chown "$(id -u):$(id -g)" "$1"
}

# ./tidebox: the helper of the install folder. Written at install time and
# again by a run on an installed folder, so older installs get new commands.
# The values of this installer go in a short header; the rest is literal.
write_helper() {
    tmp="$DIR/.tidebox.tmp"
    cat >"$tmp" <<HEADER || return 1
#!/bin/sh
DOCKER="$DOCKER"
lang_default="$LANG_UI"
models_url="$MODELS_URL"
ml_model="$ML_MODEL"
ml_files="$ML_MODEL_FILES"
latest_url="$LATEST_URL"
HEADER
    address_lib >>"$tmp" || return 1
    cat >>"$tmp" <<'HELPER' || return 1
# Manage this Tidebox (written by install.sh; running the installer again
# refreshes it).
cd "$(dirname "$0")" || exit 1
lang=${TIDEBOX_LANG:-$lang_default}
m() { if [ "$lang" = it ]; then printf '%s' "$1"; else printf '%s' "$2"; fi; }
OK=; KO=; WARN=; R=; AC=
SUDO=
if [ "$(id -u)" != 0 ] && command -v sudo >/dev/null 2>&1; then SUDO=sudo; fi
compose() { $DOCKER compose "$@"; }
env_get() { sed -n "s/^$1=//p" .env | head -n 1; }
# env_set NAME value: replace the line, or add it; .env stays private.
env_set() {
    # A last line without its newline would glue to an added one.
    if [ -s .env ] && [ -n "$(tail -c 1 .env)" ]; then printf '\n' >>.env; fi
    if grep -q "^$1=" .env; then
        tmp=$(mktemp ./.env.XXXXXX) || exit 1
        # Through ENVIRON, not -v: awk would eat the backslashes of the value.
        TB_K=$1 TB_V=$2 awk 'index($0, ENVIRON["TB_K"] "=") == 1 { print ENVIRON["TB_K"] "=" ENVIRON["TB_V"]; next } { print }' .env >"$tmp" &&
            chmod 600 "$tmp" && mv "$tmp" .env
    else
        printf '%s=%s\n' "$1" "$2" >>.env
    fi
}
sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi
}
# profiles_edit +name | -name: COMPOSE_PROFILES with that profile added or
# removed, the others kept ("ml,https").
profiles_edit() {
    env_get COMPOSE_PROFILES | tr -d '\n' | awk -v op="$1" 'BEGIN { RS = ","; n = substr(op, 2) }
        { gsub(/[[:space:]]/, "") } $0 != "" && $0 != n { out = out (out == "" ? "" : ",") $0 }
        END { if (substr(op, 1, 1) == "+") out = out (out == "" ? "" : ",") n; print out }'
}

# The app's port line as older installers wrote it, as a first version of
# "address" wrote it, and as it is now.
ports_old='      - "${TIDEBOX_HTTP_PORT:-8080}:8080"'
ports_mid='      - "${TIDEBOX_HTTP_BIND:-0.0.0.0}:${TIDEBOX_HTTP_PORT:-8080}:8080"'
ports_new='      - "${TIDEBOX_HTTP_BIND:+${TIDEBOX_HTTP_BIND}:}${TIDEBOX_HTTP_PORT:-8080}:8080"'
# A proxy service directly under services:, at the services' own indent.
compose_has_proxy() {
    awk '/^[^[:space:]#]/ { ins = ($0 ~ /^services:[[:space:]]*$/); next }
        ins && /^[[:space:]]+[^[:space:]#]/ {
            match($0, /^[[:space:]]+/); if (!ind) ind = RLENGTH
            if (RLENGTH == ind && $0 ~ /^[[:space:]]+proxy:[[:space:]]*(#.*)?$/) found = 1 }
        END { exit !found }' docker-compose.yml
}
# compose_plan 0|1: what a docker-compose.yml written by an older
# installer lacks (fix_ports, add_proxy, add_net); 1 = an HTTPS mode, which
# needs all of it. A file edited by hand stops here, before anything is
# written.
compose_plan() {
    fix_ports=0; add_proxy=0; add_net=0
    if grep -qxF "$ports_old" docker-compose.yml || grep -qxF "$ports_mid" docker-compose.yml; then fix_ports=1; fi
    [ "$1" = 1 ] || return 0
    compose_has_proxy || add_proxy=1
    grep -q 'TIDEBOX_SUBNET' docker-compose.yml || add_net=1
    why=
    if [ "$fix_ports" = 0 ] && ! grep -qxF "$ports_new" docker-compose.yml; then
        why=$(m "la riga della porta dell'app" "the app's port line")
    elif [ "$add_proxy" = 1 ] && [ "$(grep '^[^[:space:]#]' docker-compose.yml | tail -n 1)" != 'services:' ]; then
        why=$(m 'manca il servizio proxy e services: non è in fondo' 'no proxy service, and services: is not the last section')
    elif [ "$add_net" = 1 ] && grep -q '^networks:' docker-compose.yml; then
        why=$(m 'ha già una sezione networks:' 'it already has a networks: section')
    elif [ "$add_net" = 1 ] && ! vols=$(compose config --volumes 2>/dev/null); then
        why=$(m 'docker compose config non riesce a leggerlo' 'docker compose config cannot read it')
    elif [ "$add_net" = 1 ] && [ -n "$vols" ]; then
        # The network is made again with "down": safe only when every
        # volume is a folder of this machine (bind mount), as written.
        why=$(m "volumi con nome ($vols): rifare la rete non è sicuro" "named volumes ($vols): making the network again is not safe")
    fi
    if [ -n "$why" ]; then
        echo "$(m "docker-compose.yml è stato cambiato a mano ($why): non ho cambiato niente." "docker-compose.yml was edited by hand ($why): nothing was changed.")"
        echo "$(m 'Confrontalo con quello che scrive l’installer: docs/install.md, «How you reach it».' 'Compare it with the one the installer writes: docs/install.md, "How you reach it".')"
        return 1
    fi
}
# compose_write: applies the plan; the old file stays as docker-compose.yml.bak.
compose_write() {
    [ "$fix_ports" = 1 ] || [ "$add_proxy" = 1 ] || [ "$add_net" = 1 ] || return 0
    cp -p docker-compose.yml docker-compose.yml.bak || return 1
    tmp=$(mktemp ./.compose.XXXXXX) || return 1
    TB_OLD=$ports_old TB_MID=$ports_mid TB_NEW=$ports_new awk '
        $0 == ENVIRON["TB_OLD"] || $0 == ENVIRON["TB_MID"] { print ENVIRON["TB_NEW"]; next } { print }' docker-compose.yml >"$tmp" &&
        if [ "$add_proxy" = 1 ]; then proxy_service >>"$tmp"; fi &&
        if [ "$add_net" = 1 ]; then networks_block >>"$tmp"; fi &&
        chmod 644 "$tmp" && mv "$tmp" docker-compose.yml || { rm -f "$tmp"; return 1; }
    echo "$(m 'docker-compose.yml aggiornato (il vecchio è docker-compose.yml.bak).' 'docker-compose.yml updated (the old one is docker-compose.yml.bak).')"
}
address_usage() {
    echo "usage: ./tidebox address [local | domain <name> [--email <address>] | tailscale [--port N]]"
    exit 1
}
# ./tidebox address: the mode, the address, the state of its HTTPS.
address_show() {
    mode=$(env_get TIDEBOX_ACCESS)
    echo "$(m 'Accesso' 'Access'): ${mode:-local}"
    echo "$(m 'Indirizzo' 'Address'): $url"
    case "$mode" in
        domain)
            if cert_check "$(url_host "$url")"; then
                a_ok "$(m 'Certificato HTTPS valido.' 'Valid HTTPS certificate.')"
            else
                a_warn "$(m 'Nessun certificato valido per ora: ./tidebox logs proxy' 'No valid certificate yet: ./tidebox logs proxy')"
            fi ;;
        tailscale)
            p=$(env_get TIDEBOX_TAILSCALE_HTTPS_PORT)
            ts_status || return 0
            target=$(ts_target "$A_ST" "${p:-443}")
            if [ -n "$target" ]; then
                a_ok "tailscale serve: https ${p:-443} → $target"
            else
                a_warn "$(m 'Nessuna voce di tailscale serve: ./tidebox address tailscale' 'No tailscale serve entry: ./tidebox address tailscale')"
            fi ;;
    esac
    echo "./tidebox address local | domain <name> [--email <address>] | tailscale [--port N]"
}
# ./tidebox address local | domain NAME [--email E] | tailscale [--port N]
address_set() {
    new=$1; shift
    name=; email=; want=
    while [ $# -gt 0 ]; do
        case "$1" in
            --email) [ $# -ge 2 ] || address_usage; email=$2; shift 2 ;;
            --email=*) email=${1#*=}; shift ;;
            --port) [ $# -ge 2 ] || address_usage; want=$2; shift 2 ;;
            --port=*) want=${1#*=}; shift ;;
            -*) address_usage ;;
            *) if [ "$new" = domain ] && [ -z "$name" ]; then name=$1; shift; else address_usage; fi ;;
        esac
    done
    if [ "$new" = domain ] && [ -z "$name" ]; then address_usage; fi
    mode=$(env_get TIDEBOX_ACCESS); mode=${mode:-local}
    old_name=$(url_host "$url")
    old_ts=$(env_get TIDEBOX_TAILSCALE_HTTPS_PORT)
    # Behind a proxy the app's port must answer on this machine only, and
    # the stack needs its fixed network: checked before anything changes.
    https=1
    [ "$new" != local ] || https=0
    compose_plan "$https" || exit 1
    subnet=$(env_get TIDEBOX_SUBNET)
    if [ "$https" = 1 ] && [ -z "$subnet" ]; then
        subnet=$(subnet_pick) || {
            echo "$(m 'Non trovo una rete libera per Tidebox: scrivine una in .env, per esempio TIDEBOX_SUBNET=10.250.251.0/24' 'No free network for Tidebox: write one in .env, for example TIDEBOX_SUBNET=10.250.251.0/24')"
            exit 1
        }
    fi
    TS_PORT=
    case "$new" in
        domain)
            if ! domain_valid "$name"; then
                echo "$(m "«$name» non va: serve un nome pubblico come cloud.example.org (niente indirizzi IP, .local, .lan)." "\"$name\" will not do: it takes a public name such as cloud.example.org (no IP address, .local, .lan).")"
                exit 1
            fi
            name=$A_NAME
            [ -n "$email" ] || email=$(env_get TIDEBOX_ACME_EMAIL)
            email_valid "$email" || { echo "$(m "«$email» non sembra un indirizzo e-mail." "\"$email\" does not look like an e-mail address.")"; exit 1; }
            ours=
            if [ "$mode" = domain ] && [ -n "$(compose ps -q proxy 2>/dev/null)" ]; then ours=ours; fi
            domain_check "$name" "$port" "$ours" || exit 1
            new_url="https://$name" ;;
        tailscale)
            ts_detect || { echo "$TS_WHY."; exit 1; }
            name=$TS_NAME
            # Already on Tailscale: the same port unless another is asked.
            [ -n "$want" ] || want=${TIDEBOX_TAILSCALE_PORT:-}
            if [ -z "$want" ] && [ "$mode" = tailscale ]; then want=$old_ts; fi
            ts_pick_port "$port" "$want" || exit 1
            if [ "$TS_CERTS" != 1 ]; then
                a_warn "$(m 'I certificati HTTPS del tuo tailnet non risultano attivi: Tailscale darà il link per attivarli.' 'HTTPS certificates do not look enabled for your tailnet: Tailscale will give the link to enable them.')"
            fi
            ts_serve_on "$TS_PORT" "$port" || exit 1
            new_url=$(ts_url "$name" "$TS_PORT") ;;
        local)
            new_url="http://$(host_address):$port" ;;
    esac
    # Leaving Tailscale, or moving to another port: only the entry this
    # install made goes away.
    if [ "$mode" = tailscale ] && [ -n "$old_ts" ] && [ "$old_ts" != "$TS_PORT" ]; then
        ts_serve_off "$old_ts" "$port"
    fi

    # An older stack moves to its fixed network: "down" (never -v: files and
    # database are folders of this machine) and up again below.
    if [ "$add_net" = 1 ]; then
        echo "$(m "Tidebox si riavvia sulla sua rete ($subnet): file e database restano." "Tidebox restarts on its own network ($subnet): files and database stay.")"
        compose down || exit 1
    fi
    compose_write || exit 1

    ADDRESS=$(host_address)
    drop=
    case "$mode" in domain|tailscale) drop=$old_name ;; esac
    add=
    [ "$new" = local ] || add=$name
    cp -p .env .env.bak || exit 1
    env_set TIDEBOX_ACCESS "$new"
    env_set APP_URL "$new_url"
    env_set TIDEBOX_TRUSTED_HOSTS "$(hosts_merge "$(env_get TIDEBOX_TRUSTED_HOSTS),$(trusted_hosts)" "$drop" "$add")"
    if [ "$new" = local ]; then
        env_set TIDEBOX_HTTP_BIND ''
        env_set TRUSTED_PROXIES "$LOCAL_PROXIES"
        env_set SESSION_SECURE_COOKIE false
    else
        env_set TIDEBOX_SUBNET "$subnet"
        env_set TIDEBOX_HTTP_BIND 127.0.0.1
        env_set TRUSTED_PROXIES "$(proxied_proxies "$subnet")"
        env_set SESSION_SECURE_COOKIE true
    fi
    if [ "$new" = domain ]; then
        env_set TIDEBOX_DOMAIN "$name"
        env_set TIDEBOX_ACME_EMAIL "$email"
        env_set COMPOSE_PROFILES "$(profiles_edit +https)"
    else
        env_set TIDEBOX_DOMAIN ''
        env_set COMPOSE_PROFILES "$(profiles_edit -https)"
    fi
    env_set TIDEBOX_TAILSCALE_HTTPS_PORT "$TS_PORT"
    echo "$(m 'Configurazione aggiornata (la precedente è in .env.bak).' 'Configuration updated (the previous one is in .env.bak).')"

    if [ "$new" = domain ]; then
        caddyfile_write Caddyfile "$name" "$email" || exit 1
        compose pull --quiet proxy 2>/dev/null || true
    else
        # Switching the profile off does not stop a running Caddy: stop and
        # remove it by name, with its profile on for this one call.
        if compose_has_proxy; then compose --profile https rm -sf proxy >/dev/null 2>&1; fi
        rm -f Caddyfile
    fi
    compose up -d || exit 1
    # A Caddy that was already running reads the new Caddyfile.
    if [ "$new" = domain ] && [ "$mode" = domain ]; then compose restart proxy >/dev/null 2>&1; fi
    url=$new_url
    wait_app "$port" || a_warn "$(m 'Tidebox non risponde ancora: ./tidebox logs app' 'Tidebox does not answer yet: ./tidebox logs app')"
    access_after_start "$new" "$name" "$new_url" "$port"
    echo ""
    echo "$(m 'Indirizzo' 'Address'): $new_url"
}
port=$(env_get TIDEBOX_HTTP_PORT)
url=$(env_get APP_URL)
case "${1:-}" in
    start)  $DOCKER compose up -d ;;
    stop)   $DOCKER compose stop ;;
    status) $DOCKER compose ps ;;
    logs)   shift; $DOCKER compose logs -f --tail=100 "$@" ;;
    update)
        # Images tagged with a release number move to the newest release
        # (or to the one given: ./tidebox update 0.3.0); any other image,
        # such as one built at home, is only pulled again.
        want=${2:-}
        if [ -z "$want" ]; then
            want=$(curl -fsSL --max-time 30 "$latest_url" 2>/dev/null | tr -d ' \r\n')
        fi
        image=$(env_get TIDEBOX_IMAGE)
        have=${image##*:}
        is_release() { printf '%s' "$1" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$'; }
        if is_release "$have" && [ "$image" != "$have" ]; then
            is_release "$want" || {
                echo "$(m 'Non riesco a sapere qual è l’ultima versione' 'Cannot find out the newest version') ($latest_url)."
                exit 1
            }
            if [ "$want" = "$have" ]; then
                echo "$(m "Tidebox $have è già l’ultima versione." "Tidebox $have is already the newest version.")"
            else
                older=$(printf '%s\n%s\n' "$have" "$want" | awk -F. '{ printf "%09d%09d%09d %s\n", $1, $2, $3, $0 }' | sort | head -n 1 | cut -d' ' -f2)
                if [ "$older" = "$want" ]; then
                    # Moving back needs the version spelled out, and a yes:
                    # the database keeps the newer version's changes.
                    if [ -z "${2:-}" ]; then
                        echo "$(m "Questa installazione ($have) è più recente di $want: non cambio niente." "This installation ($have) is newer than $want: nothing changed.")"
                        exit 0
                    fi
                    echo "$(m "Torni da $have a $want: il database resta com'è dopo la $have, e la $want potrebbe non funzionare. Prima c'è un backup." \
                              "Going back from $have to $want: the database stays as $have left it, and $want may not work with it. A backup is taken first.")"
                    printf '%s ' "$(m 'Continuo? [s/N]' 'Continue? [y/N]')"
                    read -r answer || answer=
                    case "$answer" in [sSyY]*) ;; *) exit 1 ;; esac
                fi
                new_image="${image%:*}:$want"
                ml_image=$(env_get TIDEBOX_ML_IMAGE)
                new_ml=
                is_release "${ml_image##*:}" && new_ml="${ml_image%:*}:$want"
                # Download first: .env changes only once the images are here.
                echo "$(m "Scarico Tidebox $want…" "Downloading Tidebox $want…")"
                $DOCKER pull --quiet "$new_image" >/dev/null || {
                    echo "$(m "Non riesco a scaricare $new_image: non ho cambiato niente." "Cannot download $new_image: nothing changed.")"
                    exit 1
                }
                case "$(env_get COMPOSE_PROFILES)" in
                    *ml*) if [ -n "$new_ml" ]; then
                              $DOCKER pull --quiet "$new_ml" >/dev/null || {
                                  echo "$(m "Non riesco a scaricare $new_ml: non ho cambiato niente." "Cannot download $new_ml: nothing changed.")"
                                  exit 1
                              }
                          fi ;;
                esac
                echo "$(m "Aggiorno Tidebox da $have a $want." "Updating Tidebox from $have to $want.")"
                env_set TIDEBOX_IMAGE "$new_image"
                [ -n "$new_ml" ] && env_set TIDEBOX_ML_IMAGE "$new_ml"
            fi
        elif [ -n "${2:-}" ]; then
            echo "$(m "L'immagine $image non ha il numero di una versione: la riscarico e basta." "The image $image carries no version number: it is only pulled again.")"
        fi
        $DOCKER compose pull --quiet 2>/dev/null || true
        $DOCKER compose up -d --wait postgres &&
        $DOCKER compose run --rm --no-deps app php artisan tidebox:backup &&
        $DOCKER compose run --rm --no-deps app php artisan migrate --force &&
        $DOCKER compose up -d ;;
    backup)
        $DOCKER compose run --rm --no-deps app php artisan tidebox:backup ;;
    import)
        # A folder of this server into the files: mounted into a one-off
        # container at /import, read-only unless --mode=move asks to
        # remove the sources. Every other option goes to tidebox:import.
        shift
        src=${1:-}
        if [ -z "$src" ] || [ ! -d "$src" ]; then
            echo "usage: ./tidebox import /folder/on/this/server [--into=/Folder] [--dry-run] [--mode=move] ..."
            exit 1
        fi
        shift
        src=$(cd "$src" && pwd) || exit 1
        access=ro
        prev=
        for a in "$@"; do
            case "$prev:$a" in
                *:--mode=move|--mode:move) access=rw ;;
            esac
            prev=$a
        done
        $DOCKER compose run --rm --no-deps -v "$src:/import:$access" app php artisan tidebox:import /import "$@" ;;
    ml)
        # The optional ML service (search by content, text in pictures):
        # "on" downloads the model (sha256 checked; files already there are
        # kept), switches the service on in .env and starts it.
        case "${2:-}" in
            on)
                data=$(env_get TIDEBOX_DATA_DIR)
                dest="$data/ml-models/$ml_model"
                mkdir -p "$dest" || exit 1
                echo "$(m 'Scarico il modello della ricerca (~630 MB, una volta sola)…' 'Downloading the search model (~630 MB, once)…')"
                curl -fsSL -o "$dest/manifest.json" "$models_url/$ml_model/manifest.json" \
                    || { echo "$(m 'Non riesco a scaricare il modello' 'Cannot download the model'): $models_url/$ml_model/"; exit 1; }
                for f in $ml_files; do
                    [ "$f" = manifest.json ] && continue
                    want=$(sed -n "s/.*\"$f\": *\"\([0-9a-f]\{64\}\)\".*/\1/p" "$dest/manifest.json")
                    [ -n "$want" ] || { echo "$(m 'Il manifesto del modello non elenca' 'The model manifest does not list') $f"; exit 1; }
                    if [ -f "$dest/$f" ] && [ "$(sha256_of "$dest/$f")" = "$want" ]; then
                        continue
                    fi
                    echo "  $f"
                    curl -fL --progress-bar -o "$dest/$f.part" "$models_url/$ml_model/$f" \
                        || { echo "$(m 'Download non riuscito' 'Download failed'): $f"; exit 1; }
                    if [ "$(sha256_of "$dest/$f.part")" != "$want" ]; then
                        rm -f "$dest/$f.part"
                        echo "$(m 'File danneggiato, rilancia il comando' 'Damaged file, run the command again'): $f"
                        exit 1
                    fi
                    mv "$dest/$f.part" "$dest/$f"
                done
                env_set COMPOSE_PROFILES "$(profiles_edit +ml)"
                env_set TIDEBOX_ML_URL http://ml:8091
                [ -n "$(env_get TIDEBOX_ML_TOKEN)" ] || env_set TIDEBOX_ML_TOKEN "$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
                $DOCKER compose pull --quiet ml 2>/dev/null || true
                $DOCKER compose up -d --wait --wait-timeout 180 ml &&
                    $DOCKER compose up -d &&
                    echo "$(m 'Ricerca intelligente attiva: le foto vengono analizzate in background.' 'Smart search is on: photos are analysed in the background.')" ;;
            off)
                env_set COMPOSE_PROFILES "$(profiles_edit -ml)"
                env_set TIDEBOX_ML_URL ''
                $DOCKER compose stop ml 2>/dev/null
                $DOCKER compose rm -f ml >/dev/null 2>&1
                $DOCKER compose up -d &&
                    echo "$(m 'Ricerca intelligente spenta. Il modello resta in' 'Smart search is off. The model stays in') $(env_get TIDEBOX_DATA_DIR)/ml-models." ;;
            *)
                if [ -n "$(env_get TIDEBOX_ML_URL)" ]; then
                    echo "$(m 'Ricerca intelligente: attiva' 'Smart search: on')"
                else
                    echo "$(m 'Ricerca intelligente: spenta' 'Smart search: off')"
                fi
                echo "./tidebox ml on | off" ;;
        esac ;;
    link)
        if [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/setup")" = 200 ]; then
            printf '%s/setup?token=%s\n' "$url" "$(sed -n 's/^TIDEBOX_SETUP_TOKEN=//p' .env)"
        else
            printf '%s\n' "$url"
        fi ;;
    address)
        # How people reach it: the home network, an own domain (HTTPS by
        # Caddy) or Tailscale (tailscale serve). Alone: what it is now.
        shift
        case "${1:-}" in
            '') address_show ;;
            local|domain|tailscale) address_set "$@" ;;
            *) address_usage ;;
        esac ;;
    help|-h|--help)
        echo "usage: ./tidebox start | stop | status | logs [service] | update | backup | import <folder> [options] | ml on|off | address [local | domain <name> | tailscale] | link" ;;
    *)
        echo "usage: ./tidebox start | stop | status | logs [service] | update | backup | import <folder> [options] | ml on|off | address [local | domain <name> | tailscale] | link"
        exit 1 ;;
esac
HELPER
    chmod 755 "$tmp" && mv "$tmp" "$DIR/tidebox"
}

write_files() {
    section "$(m 'Installazione' 'Installing')"
    step "$(m 'Preparo le cartelle' 'Creating the folders')"
    make_dir "$DIR" || fail "$(m "Non posso creare $DIR." "Cannot create $DIR.")"
    make_dir "$DATA" || fail "$(m "Non posso creare $DATA." "Cannot create $DATA.")"
    mkdir -p "$DATA/storage" "$DATA/postgres" "$DATA/ml-models" 2>/dev/null \
        || $SUDO mkdir -p "$DATA/storage" "$DATA/postgres" "$DATA/ml-models" \
        || fail "$(m "Non posso scrivere in $DATA." "Cannot write to $DATA.")"
    done_

    step "$(m 'Scrivo la configurazione' 'Writing the configuration')"
    choose_subnet
    write_env
    write_compose
    write_helper || fail "$(m "Non posso scrivere $DIR/tidebox." "Cannot write $DIR/tidebox.")"
    done_

    # The Tailscale entry once .env records it: a run that stops after
    # this point resumes and makes it again, ./tidebox address removes it.
    if [ "$ACCESS" = tailscale ] && ! ts_serve_on "$TS_PORT" "$PORT"; then
        if [ "$INTERACTIVE" = 1 ] && yesno "$(m 'Continuo con la rete di casa? Poi: ./tidebox address tailscale' 'Carry on with the home network? Later: ./tidebox address tailscale')" y; then
            ACCESS=local
            access_url
            write_env
        else
            fail "$(m 'Installazione fermata.' 'Installation stopped.')" \
                 "$(m 'Quando è risolto, rilancia lo stesso comando: riprende da qui.' 'Once fixed, run the same command again: it resumes from here.')"
        fi
    fi
}

# The subnet of the stack's network (see subnet_pick); TIDEBOX_SUBNET wins.
choose_subnet() {
    SUBNET=${TIDEBOX_SUBNET:-}
    if [ -n "$SUBNET" ]; then
        subnet_valid "$SUBNET" || fail "$(m "TIDEBOX_SUBNET=$SUBNET: serve una rete come 172.31.250.0/24." "TIDEBOX_SUBNET=$SUBNET: it takes a network such as 172.31.250.0/24.")"
        return 0
    fi
    SUBNET=$(subnet_pick) \
        || fail "$(m 'Non trovo una rete libera per Tidebox tra 172.31.250-254.0/24 e 10.250.250.0/24.' 'No free network for Tidebox among 172.31.250-254.0/24 and 10.250.250.0/24.')" \
                "$(m 'Scegline una libera con TIDEBOX_SUBNET=10.x.y.0/24 e rilancia.' 'Pick a free one with TIDEBOX_SUBNET=10.x.y.0/24 and run again.')"
}

# The private .env, from the choices (written again when Tailscale fails
# and the install carries on in local mode: nothing used it yet).
write_env() {
    SETUP_TOKEN=$(random_hex 16)
    if [ "$ML" = 1 ]; then
        profiles=ml; ml_url=http://ml:8091
    else
        profiles=; ml_url=
    fi
    if [ "$ACCESS" = local ]; then
        http_bind=; proxies=$LOCAL_PROXIES; secure=false; hosts=$(trusted_hosts)
    else
        http_bind=127.0.0.1; proxies=$(proxied_proxies "$SUBNET"); secure=true
        hosts=$(hosts_merge "$(trusted_hosts)" '' "$(url_host "$URL")")
    fi
    if [ "$ACCESS" = domain ]; then
        profiles=${profiles:+$profiles,}https
    fi
    ts_port=
    [ "$ACCESS" = tailscale ] && ts_port=$TS_PORT
    old_umask=$(umask)
    umask 077
    cat >"$DIR/.env" <<ENV
# Tidebox, installed $(date +%F) by install.sh. Private: never share or
# commit this file. After a change: ./tidebox start

# --- Stack (read by docker compose) -------------------------------------------
COMPOSE_PROJECT_NAME=$PROJECT
# "ml" starts the ML service too (models in \$TIDEBOX_DATA_DIR/ml-models),
# "https" the Caddy proxy of an own domain (./tidebox address).
COMPOSE_PROFILES=$profiles
TIDEBOX_IMAGE=$IMAGE
TIDEBOX_ML_IMAGE=$ML_IMAGE
TIDEBOX_DATA_DIR=$DATA
TIDEBOX_HTTP_PORT=$PORT

# The stack's network, fixed: behind a proxy only it is trusted (below).
TIDEBOX_SUBNET=$SUBNET

# How people reach it: local, domain or tailscale. Change it with
# ./tidebox address, which rewrites these and the related lines below.
# TIDEBOX_HTTP_BIND empty: the port answers on every address (home
# network, IPv4 and IPv6); 127.0.0.1: on this machine only, the proxy in
# front (Caddy, tailscale serve) is the way in.
TIDEBOX_ACCESS=$ACCESS
TIDEBOX_HTTP_BIND=$http_bind
TIDEBOX_DOMAIN=$DOMAIN
TIDEBOX_ACME_EMAIL=$ACME_EMAIL
TIDEBOX_TAILSCALE_HTTPS_PORT=$ts_port

# --- Application ----------------------------------------------------------------
APP_NAME=Tidebox
APP_ENV=production
APP_KEY=base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')
APP_DEBUG=false
APP_URL=$URL
APP_LOCALE=$LANG_UI
APP_FALLBACK_LOCALE=en
LOG_CHANNEL=stderr
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=tidebox
DB_USERNAME=tidebox
DB_PASSWORD=$(random_hex 24)

SESSION_DRIVER=database
SESSION_LIFETIME=20160
# true with HTTPS (domain, tailscale): the sign-in cookie never travels in clear.
SESSION_SECURE_COOKIE=$secure
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=log

# Who may tell the app the visitor's address and https (X-Forwarded-*).
# Behind Caddy or tailscale serve the app's port is on 127.0.0.1 only, so
# only they reach it, from the stack's network (TIDEBOX_SUBNET): trusted.
TRUSTED_PROXIES=$proxies

# Names this server answers to (others get "400 Bad Request"): add yours,
# comma separated, then ./tidebox start. ./tidebox address adds the domain
# or the Tailscale name by itself.
TIDEBOX_TRUSTED_HOSTS=$hosts

# First run: the account is created from $URL/setup?token=...
# (./tidebox link shows it again); useless once the account exists.
TIDEBOX_SETUP_TOKEN=$SETUP_TOKEN
TIDEBOX_ROOT=/var/www/html/storage/blobs
TIDEBOX_TMP=/var/www/html/storage/tmp/uploads
TIDEBOX_REQUIRE_STORE_SENTINEL=false
# No quota: the disk is the limit (writes stop 2 GB before it is full).
TIDEBOX_STORAGE_QUOTA=0
TIDEBOX_BACKUP_PATH=/var/www/html/storage/backups
# The scheduler dumps the database every night at 01:30 UTC; keep a week.
TIDEBOX_BACKUP_KEEP=7

# Optional ML service (docs/ml.md). Empty URL: off.
TIDEBOX_ML_URL=$ml_url
TIDEBOX_ML_TOKEN=$(random_hex 32)
TIDEBOX_ML_THREADS=$ML_THREADS
ENV
    umask "$old_umask"
    chmod 600 "$DIR/.env"
}

write_compose() {
    cat >"$DIR/docker-compose.yml" <<'YAML'
# Tidebox, written by install.sh. Settings and secrets are in .env next to
# this file; manage it with ./tidebox (start, stop, status, logs, update).
#
#   app        the web app (nginx + php-fpm), port TIDEBOX_HTTP_PORT
#   worker     background jobs: thumbnails, previews, large copies
#   scheduler  periodic tasks: trash, change log, media scan, backups
#   postgres   the database
#   ml         optional (COMPOSE_PROFILES=ml): search photos by content
#   proxy      optional (COMPOSE_PROFILES=https): HTTPS for your own domain
# Data: ${TIDEBOX_DATA_DIR}/storage (files), ${TIDEBOX_DATA_DIR}/postgres,
# ${TIDEBOX_DATA_DIR}/ml-models, ${TIDEBOX_DATA_DIR}/caddy (certificates).

x-app: &app
  image: ${TIDEBOX_IMAGE}
  restart: unless-stopped
  env_file: .env
  volumes:
    - ${TIDEBOX_DATA_DIR:?}/storage:/var/www/html/storage
  depends_on:
    postgres:
      condition: service_healthy
  security_opt:
    - no-new-privileges:true
  logging:
    driver: json-file
    options:
      max-size: 10m
      max-file: "3"

services:
  app:
    <<: *app
    command: ["web"]
    ports:
      # TIDEBOX_HTTP_BIND empty answers on every address (the home network,
      # IPv4 and IPv6); 127.0.0.1 on this machine only, when Caddy or
      # tailscale serve are in front.
      - "${TIDEBOX_HTTP_BIND:+${TIDEBOX_HTTP_BIND}:}${TIDEBOX_HTTP_PORT:-8080}:8080"
    deploy:
      resources:
        limits:
          memory: 512M

  worker:
    <<: *app
    command: ["worker"]
    environment:
      TIDEBOX_WORKER_MEMORY: "384"
    healthcheck:
      disable: true
    deploy:
      resources:
        limits:
          memory: 512M

  scheduler:
    <<: *app
    command: ["scheduler"]
    healthcheck:
      test: ["CMD-SHELL", "find /var/www/html/storage/app/scheduler-heartbeat -mmin -11 | grep -q ."]
      interval: 1m
      timeout: 5s
      start_period: 6m
      retries: 2
    deploy:
      resources:
        limits:
          memory: 256M

  postgres:
    image: postgres:16-alpine
    restart: unless-stopped
    environment:
      POSTGRES_DB: ${DB_DATABASE}
      POSTGRES_USER: ${DB_USERNAME}
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    command: ["postgres", "-c", "shared_buffers=128MB", "-c", "max_connections=50"]
    volumes:
      - ${TIDEBOX_DATA_DIR:?}/postgres:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U \"$${POSTGRES_USER}\" -d \"$${POSTGRES_DB}\""]
      interval: 5s
      timeout: 5s
      retries: 10
      start_period: 20s
    security_opt:
      - no-new-privileges:true
    logging:
      driver: json-file
      options:
        max-size: 10m
        max-file: "3"

  # Reached only by the app, inside this stack: no port on the host. Only
  # the token comes from .env, never the other secrets.
  ml:
    image: ${TIDEBOX_ML_IMAGE}
    profiles: ["ml"]
    restart: unless-stopped
    environment:
      TIDEBOX_ML_TOKEN: ${TIDEBOX_ML_TOKEN}
      TIDEBOX_ML_HOST: 0.0.0.0
      TIDEBOX_ML_THREADS: ${TIDEBOX_ML_THREADS:-2}
    volumes:
      - ${TIDEBOX_DATA_DIR:?}/ml-models:/models:ro
    security_opt:
      - no-new-privileges:true
    deploy:
      resources:
        limits:
          memory: 1536M
    logging:
      driver: json-file
      options:
        max-size: 10m
        max-file: "3"
YAML
    proxy_service >>"$DIR/docker-compose.yml"
    networks_block >>"$DIR/docker-compose.yml"
    if [ "$ACCESS" = domain ]; then
        caddyfile_write "$DIR/Caddyfile" "$DOMAIN" "$ACME_EMAIL" \
            || fail "$(m "Non posso scrivere $DIR/Caddyfile." "Cannot write $DIR/Caddyfile.")"
    fi
}

# ── Start ───────────────────────────────────────────────────────────────────

compose() { (cd "$DIR" && $DOCKER compose "$@"); }

# run "label" command...: quiet unless it fails, then the last lines of its output.
run() {
    label=$1; shift
    step "$label"
    log=$(mktemp)
    if "$@" >"$log" 2>&1; then
        done_
        rm -f "$log"
    else
        printf '%s✗%s\n' "$KO" "$R"
        tail -n 15 "$log" | sed 's/^/    /' >&2
        rm -f "$log"
        fail "$(m "Non è andata: l'errore è qui sopra." 'It failed: the error is above.')" \
             "$(m 'Quando è risolto, rilancia lo stesso comando: riprende da qui.' 'Once fixed, run the same command again: it resumes from here.')"
    fi
}

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d' ' -f1
    else
        shasum -a 256 "$1" | cut -d' ' -f1
    fi
}

# The ML model, checked against the sha256 sums of its manifest; files
# already there and correct are kept (a second run resumes).
download_model() {
    dest="$DATA/ml-models/$ML_MODEL"
    mkdir -p "$dest" 2>/dev/null || $SUDO mkdir -p "$dest" \
        || fail "$(m "Non posso scrivere in $dest." "Cannot write to $dest.")"
    say "  ${AC}•${R} $(m 'Scarico il modello della ricerca (~630 MB, una volta sola)' 'Downloading the search model (~630 MB, once)')"
    curl -fsSL -o "$dest/manifest.json" "$MODELS_URL/$ML_MODEL/manifest.json" \
        || fail "$(m 'Non riesco a scaricare il modello.' 'Cannot download the model.')" "$MODELS_URL/$ML_MODEL/"
    for f in $ML_MODEL_FILES; do
        [ "$f" = manifest.json ] && continue
        want=$(sed -n "s/.*\"$f\": *\"\([0-9a-f]\{64\}\)\".*/\1/p" "$dest/manifest.json")
        [ -n "$want" ] || fail "$(m "Il manifesto del modello non elenca $f." "The model manifest does not list $f.")"
        if [ -f "$dest/$f" ] && [ "$(sha256_of "$dest/$f")" = "$want" ]; then
            continue
        fi
        printf '    %s%s%s\n' "$D" "$f" "$R"
        curl -fL --progress-bar -o "$dest/$f.part" "$MODELS_URL/$ML_MODEL/$f" \
            || fail "$(m "Download di $f non riuscito." "Downloading $f failed.")"
        [ "$(sha256_of "$dest/$f.part")" = "$want" ] \
            || { rm -f "$dest/$f.part"; fail "$(m "$f è arrivato danneggiato: rilancia il comando." "$f arrived damaged: run the command again.")"; }
        mv "$dest/$f.part" "$dest/$f"
    done
    printf '  %s•%s %s… %s✓%s\n' "$AC" "$R" "$(m 'Modello verificato' 'Model verified')" "$OK" "$R"
}

pull_image() {
    if ! $DOCKER image inspect "$1" >/dev/null 2>&1; then
        say "  ${AC}•${R} $2"
        $DOCKER pull "$1" || fail "$(m "Non riesco a scaricare $1." "Cannot download $1.")" \
            "$(m 'Quando è risolto, rilancia lo stesso comando: riprende da qui.' 'Once fixed, run the same command again: it resumes from here.')"
    fi
}

start_stack() {
    pull_image "$IMAGE" "$(m 'Scarico Tidebox (circa 200 MB, solo la prima volta)…' 'Downloading Tidebox (about 200 MB, first time only)…')"
    if ! $DOCKER image inspect "$POSTGRES_IMAGE" >/dev/null 2>&1; then
        run "$(m 'Scarico PostgreSQL' 'Downloading PostgreSQL')" $DOCKER pull -q "$POSTGRES_IMAGE"
    fi
    if [ "$ML" = 1 ]; then
        pull_image "$ML_IMAGE" "$(m 'Scarico il servizio di ricerca…' 'Downloading the search service…')"
        download_model
    fi
    # Always the newest Caddy 2: the Caddyfile uses its current options.
    if [ "$ACCESS" = domain ]; then
        run "$(m 'Scarico Caddy' 'Downloading Caddy')" compose pull --quiet proxy
    fi
    # The app writes its files as uid $APP_UID: give it the files folder.
    run "$(m 'Preparo la cartella dei file' 'Preparing the files folder')" \
        $DOCKER run --rm --user 0 --entrypoint chown -v "$DATA/storage:/s" "$IMAGE" -R "$APP_UID:$APP_UID" /s
    run "$(m 'Avvio il database' 'Starting the database')" compose up -d --wait --wait-timeout 120 postgres
    run "$(m 'Preparo il database' 'Preparing the database')" compose run --rm --no-deps app php artisan migrate --force
    # A first dump at once: the daily one starts tomorrow, and a new
    # instance should not open on a "backup overdue" warning.
    run "$(m 'Faccio il primo backup del database' 'Taking the first database backup')" \
        compose run --rm --no-deps app php artisan tidebox:backup
    if [ "$ML" = 1 ]; then
        run "$(m 'Avvio la ricerca intelligente' 'Starting smart search')" compose up -d --wait --wait-timeout 120 ml
    fi
    run "$(m 'Avvio Tidebox' 'Starting Tidebox')" compose up -d --wait --wait-timeout 180 app
    run "$(m 'Avvio i lavori in background' 'Starting the background jobs')" compose up -d
    access_after_start "$ACCESS" "$(url_host "$URL")" "$URL" "$PORT"
}

finish() {
    section "${OK}$(m 'Tidebox è pronto' 'Tidebox is ready')${R}"
    say "  $(m 'Apri questo link per creare il tuo account:' 'Open this link to create your account:')"
    say ""
    box "$URL/setup?token=$SETUP_TOKEN"
    if [ "$ACCESS" = tailscale ]; then
        info "$(m 'Si apre dai dispositivi collegati al tuo Tailscale.' 'It opens from the devices on your Tailscale.')"
    elif [ "$ACCESS" = domain ]; then
        info "$(m 'Il link https funziona appena esiste il certificato (vedi sopra).' 'The https link works once the certificate exists (see above).')"
    fi
    say ""
    row "$(m 'I tuoi file' 'Your files')" "$DATA/storage"
    if [ "$ML" = 1 ]; then
        row "$(m 'Ricerca' 'Smart search')" "$(m 'attiva: le foto vengono analizzate in background' 'on: photos are analysed in the background')"
    fi
    row "$(m 'Per gestirlo' 'To manage it')" "cd $DIR && ./tidebox status | logs | update | backup | import | address | stop | start | link"
    say ""
}

main() {
    eval "$(address_lib)"
    detect_terminal
    guess_language
    logo "$(m 'i tuoi file, sul tuo server' 'your files, on your server')"
    setup_language
    section "$(m 'Il tuo server' 'Your server')"
    check_system
    check_docker
    check_hardware
    choose_place
    if [ "$RESUME" != 1 ]; then
        choose_ml
        summary
        write_files
    fi
    start_stack
    # From here on a new run only says how to manage it.
    : >"$DIR/.installed"
    finish
}

main "$@"
