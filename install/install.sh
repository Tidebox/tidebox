#!/bin/sh
# Tidebox installer: one command, Docker underneath.
#
#   curl -fsSL https://tidebox.dev/install.sh | sh
#
# What it does (Enter always keeps the proposal):
#   1. asks the language (Italian or English; the system one is proposed);
#   2. checks the machine: system, Docker (offers to install it on Linux),
#      Docker Compose, processor, memory, disks, free ports;
#   3. asks where to keep the files and on which port to answer;
#   4. offers the optional ML service (search photos by content, similar
#      shots), with a recommendation from the hardware it found;
#   5. writes a folder with docker-compose.yml, a private .env (random
#      APP_KEY, database password, setup code and ML token, mode 600) and
#      the "tidebox" helper (start, stop, status, logs, update, backup,
#      import, link);
#   6. downloads the ML model when chosen (sha256 checked), starts
#      PostgreSQL, migrates, takes a first backup, starts everything and
#      waits until it answers;
#   7. prints the link that creates the owner account in the browser.
#
# Nothing is overwritten: when the folder already holds an installation it
# only refreshes the ./tidebox helper and says how to manage it; when an
# earlier run stopped half way (no .installed marker) it resumes with the
# same choices and secrets. Settings for automation (all optional):
#   TIDEBOX_DIR       install folder     (~/tidebox, /opt/tidebox as root)
#   TIDEBOX_DATA      files and database (<install folder>/data)
#   TIDEBOX_PORT      HTTP port          (first free from 8080)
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
RELEASE="0.3.0"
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
    case "$(uname -m)" in
        x86_64|amd64) ;;
        *) fail "$(m "Processore $(uname -m): per ora l'immagine esiste solo per x86-64." \
                     "$(uname -m) processor: for now the image exists for x86-64 only.")" ;;
    esac
    if [ "$(id -u)" != 0 ] && command -v sudo >/dev/null 2>&1; then
        SUDO=sudo
    fi
    row "$(m 'Sistema' 'System')" "$(system_name), $(uname -m)"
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

    row "Docker" "$($DOCKER version --format '{{.Server.Version}}' 2>/dev/null), Compose $($DOCKER compose version --short 2>/dev/null)"
}

# Processor, threads, AVX2 and memory, as Docker sees them (on a Mac that
# is the Docker Desktop VM, which is what the containers get).
check_hardware() {
    if [ "$OS" = Darwin ]; then
        CPU=$(sysctl -n machdep.cpu.brand_string 2>/dev/null)
        sysctl -n machdep.cpu.leaf7_features 2>/dev/null | grep -qi avx2 && AVX2=1 || AVX2=0
    else
        CPU=$(sed -n 's/^model name[[:space:]]*: //p' /proc/cpuinfo 2>/dev/null | head -n 1)
        grep -qw avx2 /proc/cpuinfo 2>/dev/null && AVX2=1 || AVX2=0
    fi
    CPU=$(printf '%s' "${CPU:-$(uname -m)}" | sed 's/([RTMrtm]*)//g; s/ CPU//; s/ @.*//; s/  */ /g')
    THREADS=$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)
    MEM_MB=$(( $($DOCKER info --format '{{.MemTotal}}' 2>/dev/null || echo 0) / 1048576 ))
    FREE_MB=
    if [ -r /proc/meminfo ]; then
        FREE_MB=$(awk '/^MemAvailable:/ {print int($2 / 1024)}' /proc/meminfo)
    fi
    if [ "$AVX2" = 1 ]; then avx=", AVX2"; else avx=", $(m 'senza AVX2' 'no AVX2')"; fi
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

host_address() {
    a=
    if command -v ip >/dev/null 2>&1; then
        a=$(ip route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") {print $(i+1); exit}}')
    fi
    [ -z "$a" ] && [ "$OS" = Darwin ] && a=$(ipconfig getifaddr en0 2>/dev/null)
    [ -z "$a" ] && a=$(hostname -I 2>/dev/null | awk '{print $1}')
    printf '%s' "${a:-localhost}"
}

# The names the browser may use for this server: its address, its host
# name (also .local, mDNS), localhost.
trusted_hosts() {
    name=$(hostname 2>/dev/null | cut -d. -f1)
    printf '%s' "$ADDRESS"
    [ -n "$name" ] && printf ',%s,%s.local' "$name" "$name"
    printf ',localhost,127.0.0.1'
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
    URL="http://$ADDRESS:$PORT"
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
}

# The optional ML service: what it does, what it needs, what this machine
# has, a recommendation, a question whose default follows it.
choose_ml() {
    section "$(m 'Ricerca intelligente nelle foto' 'Smart photo search') ${D}($(m 'facoltativa' 'optional'))${R}"
    info "$(m 'Cerca le foto per quello che mostrano («spiaggia», «cane») e trova gli scatti simili.' \
              'Find photos by what they show ("beach", "dog") and spot similar shots.')"
    info "$(m 'Gira tutto sul tuo server: nessuna foto esce di casa.' 'It all runs on your server: no photo leaves home.')"
    say ""
    row "$(m 'Serve' 'Needs')" "$(m '~1 GB di RAM, ~630 MB di modello, CPU con AVX2' '~1 GB of RAM, ~630 MB model, a CPU with AVX2')"
    row "$(m 'Questo server' 'This server')" "$THREADS thread, $(gb "$MEM_MB") GB RAM$( [ "$AVX2" = 1 ] && printf ', AVX2' || m ', senza AVX2' ', no AVX2')"
    say ""

    # Threads the service may use, and a rough speed: about 0.27 s of one
    # core per photo with AVX2 (measured on a Ryzen 5 5500U), three times
    # that without.
    ML_THREADS=$((THREADS / 2))
    [ "$ML_THREADS" -lt 1 ] && ML_THREADS=1
    [ "$ML_THREADS" -gt 4 ] && ML_THREADS=4
    if [ "$AVX2" = 1 ]; then factor=27; else factor=81; fi
    minutes=$(( 10000 * factor / ML_THREADS / 100 / 60 ))
    disk_mb=$(( $(free_kb "$DATA") / 1024 ))

    if [ "$AVX2" != 1 ]; then
        level=no
        why=$(m "il processore non ha AVX2: l'analisi sarebbe molto lenta." 'the processor has no AVX2: analysis would be very slow.')
    elif [ "$MEM_MB" -lt 3500 ]; then
        level=no
        why=$(m "con $(gb "$MEM_MB") GB di RAM Tidebox e la ricerca starebbero stretti (ne servono almeno 4)." \
                "with $(gb "$MEM_MB") GB of RAM Tidebox and the search would be cramped (4 at least).")
    elif [ "$disk_mb" -lt 3072 ]; then
        level=no
        why=$(m 'poco spazio libero sul disco dei file.' 'little free space on the files disk.')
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
    if [ "$level" != no ]; then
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
    cat >>"$tmp" <<'HELPER' || return 1
# Manage this Tidebox (written by install.sh; running the installer again
# refreshes it).
cd "$(dirname "$0")" || exit 1
lang=${TIDEBOX_LANG:-$lang_default}
m() { if [ "$lang" = it ]; then printf '%s' "$1"; else printf '%s' "$2"; fi; }
env_get() { sed -n "s/^$1=//p" .env | head -n 1; }
# env_set NAME value: replace the line, or add it; .env stays private.
env_set() {
    if grep -q "^$1=" .env; then
        tmp=$(mktemp ./.env.XXXXXX) || exit 1
        awk -v k="$1" -v v="$2" 'index($0, k "=") == 1 { print k "=" v; next } { print }' .env >"$tmp" &&
            chmod 600 "$tmp" && mv "$tmp" .env
    else
        printf '%s=%s\n' "$1" "$2" >>.env
    fi
}
sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi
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
                env_set COMPOSE_PROFILES ml
                env_set TIDEBOX_ML_URL http://ml:8091
                [ -n "$(env_get TIDEBOX_ML_TOKEN)" ] || env_set TIDEBOX_ML_TOKEN "$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
                $DOCKER compose pull --quiet ml 2>/dev/null || true
                $DOCKER compose up -d --wait --wait-timeout 180 ml &&
                    $DOCKER compose up -d &&
                    echo "$(m 'Ricerca intelligente attiva: le foto vengono analizzate in background.' 'Smart search is on: photos are analysed in the background.')" ;;
            off)
                env_set COMPOSE_PROFILES ''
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
    *)
        echo "usage: ./tidebox start | stop | status | logs [service] | update | backup | import <folder> [options] | ml on|off | link"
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
    SETUP_TOKEN=$(random_hex 16)
    if [ "$ML" = 1 ]; then
        profiles=ml; ml_url=http://ml:8091
    else
        profiles=; ml_url=
    fi
    old_umask=$(umask)
    umask 077
    cat >"$DIR/.env" <<ENV
# Tidebox, installed $(date +%F) by install.sh. Private: never share or
# commit this file. After a change: ./tidebox start

# --- Stack (read by docker compose) -------------------------------------------
COMPOSE_PROJECT_NAME=$PROJECT
# "ml" starts the ML service too (models in \$TIDEBOX_DATA_DIR/ml-models).
COMPOSE_PROFILES=$profiles
TIDEBOX_IMAGE=$IMAGE
TIDEBOX_ML_IMAGE=$ML_IMAGE
TIDEBOX_DATA_DIR=$DATA
TIDEBOX_HTTP_PORT=$PORT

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
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=log

# Names this server answers to (others get "400 Bad Request"): add yours,
# comma separated, e.g. a domain or a Tailscale name, then ./tidebox start
TIDEBOX_TRUSTED_HOSTS=$(trusted_hosts)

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

    cat >"$DIR/docker-compose.yml" <<'YAML'
# Tidebox, written by install.sh. Settings and secrets are in .env next to
# this file; manage it with ./tidebox (start, stop, status, logs, update).
#
#   app        the web app (nginx + php-fpm), port TIDEBOX_HTTP_PORT
#   worker     background jobs: thumbnails, previews, large copies
#   scheduler  periodic tasks: trash, change log, media scan, backups
#   postgres   the database
#   ml         optional (COMPOSE_PROFILES=ml): search photos by content
# Data: ${TIDEBOX_DATA_DIR}/storage (files), ${TIDEBOX_DATA_DIR}/postgres,
# ${TIDEBOX_DATA_DIR}/ml-models.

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
      - "${TIDEBOX_HTTP_PORT:-8080}:8080"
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

    write_helper || fail "$(m "Non posso scrivere $DIR/tidebox." "Cannot write $DIR/tidebox.")"
    done_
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
}

finish() {
    section "${OK}$(m 'Tidebox è pronto' 'Tidebox is ready')${R}"
    say "  $(m 'Apri questo link per creare il tuo account:' 'Open this link to create your account:')"
    say ""
    box "$URL/setup?token=$SETUP_TOKEN"
    say ""
    row "$(m 'I tuoi file' 'Your files')" "$DATA/storage"
    if [ "$ML" = 1 ]; then
        row "$(m 'Ricerca' 'Smart search')" "$(m 'attiva: le foto vengono analizzate in background' 'on: photos are analysed in the background')"
    fi
    row "$(m 'Per gestirlo' 'To manage it')" "cd $DIR && ./tidebox status | logs | update | backup | import | stop | start | link"
    say ""
}

main() {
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
