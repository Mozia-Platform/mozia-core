# shellcheck shell=bash
#
# Release qualification helpers (REL-08B gates), sourced by the gate scripts beside it.
#
# These scripts create and DROP databases, roles and directories. They only ever touch:
#   - databases whose name starts with `mozq_` (and one role, `mozq_limited`);
#   - a PostgreSQL server on the loopback interface;
#   - $MOZQ_WORK, a scratch directory they own.
# They refuse to start unless MOZQ_DISPOSABLE=yes, so nobody points them at a real
# installation by reflex. Synthetic data only; tokens and keys stay in $MOZQ_WORK (0700)
# and are never printed.
#
# Environment:
#   MOZQ_DISPOSABLE=yes   required
#   PGHOST PGPORT PGUSER PGPASSWORD   a superuser on a disposable server (default 127.0.0.1:5432)
#   MOZQ_PG_BIN_DIR       directory with psql/pg_dump/pg_restore (default: the one on PATH)
#   MOZQ_WORK             scratch directory (default: ${TMPDIR:-/tmp}/mozq-<gate>)
#   MOZQ_RESULTS          where the per-gate summary goes (default: <repo>/test-results/qualification)

set -uo pipefail

MOZQ_GATE=${MOZQ_GATE:?set MOZQ_GATE before sourcing lib.sh}
REPO=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
QDIR=$REPO/scripts/qualification

if [ "${MOZQ_DISPOSABLE:-}" != "yes" ]; then
    echo "refusing: these scripts drop databases. Set MOZQ_DISPOSABLE=yes on a disposable server." >&2
    exit 2
fi

export PGHOST=${PGHOST:-127.0.0.1} PGPORT=${PGPORT:-5432} PGUSER=${PGUSER:?set PGUSER} PGPASSWORD=${PGPASSWORD:?set PGPASSWORD}
case "$PGHOST" in
    127.0.0.1 | localhost | ::1) ;;
    *) echo "refusing: PGHOST must be a loopback address, got ${PGHOST}" >&2; exit 2 ;;
esac

PGB=${MOZQ_PG_BIN_DIR:-$(dirname "$(command -v pg_dump || echo /nonexistent/pg_dump)")}
[ -x "$PGB/psql" ] && [ -x "$PGB/pg_dump" ] && [ -x "$PGB/pg_restore" ] \
    || { echo "PostgreSQL client tools not found in ${PGB}; set MOZQ_PG_BIN_DIR" >&2; exit 2; }

"$PGB/psql" -d postgres -qAtc 'select 1' >/dev/null \
    || { echo "cannot connect to PostgreSQL at ${PGHOST}:${PGPORT} as ${PGUSER}" >&2; exit 2; }

W=${MOZQ_WORK:-${TMPDIR:-/tmp}/mozq-${MOZQ_GATE}}
case "$W" in /|"$HOME"|"$REPO"|"$REPO"/*) echo "refusing: unsafe MOZQ_WORK ${W}" >&2; exit 2 ;; esac
RESULTS=${MOZQ_RESULTS:-$REPO/test-results/qualification}
mkdir -p "$RESULTS" "$W" && chmod 700 "$W"

# `artisan serve` only passes LARAVEL_STORAGE_PATH through when variables_order has E.
mkdir -p "$W/ini" && echo 'variables_order = "EGPCS"' > "$W/ini/zz-mozq-env.ini"
export PHP_INI_SCAN_DIR="$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;'):$W/ini"

# ---- database and environment ------------------------------------------------------------

dbname_ok() { case "$1" in mozq_*) return 0 ;; postgres) return 0 ;; *) echo "refusing database name $1" >&2; return 1 ;; esac; }
psqlq() { dbname_ok "$1" && "$PGB/psql" -d "$1" -qAtc "$2"; }
newdb() { dbname_ok "$1" || exit 2; "$PGB/dropdb" --if-exists "$1" 2>/dev/null; "$PGB/createdb" "$1"; }
dropdbs() { for db in "$@"; do dbname_ok "$db" && "$PGB/dropdb" --if-exists "$db" 2>/dev/null; done; }
newstorage() { rm -rf "$1"; mkdir -p "$1"/app/private "$1"/app/public "$1"/framework/cache/data "$1"/framework/sessions "$1"/framework/views "$1"/logs; }
newkey() { php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$1"; chmod 600 "$1"; }

# env_run <db> <storage> <keyfile|''> cmd... -- run cmd in the repository with that environment
env_run() {
    local db=$1 st=$2 key=$3; shift 3
    (cd "${APP_DIR:-$REPO}" && env APP_ENV=local APP_DEBUG=false APP_URL="http://127.0.0.1:${MOZQ_HTTP_PORT:-18766}" \
        APP_KEY="$([ -n "$key" ] && cat "$key")" DB_CONNECTION=pgsql DB_HOST="$PGHOST" DB_PORT="$PGPORT" DB_DATABASE="$db" \
        DB_USERNAME="${DBUSER:-$PGUSER}" DB_PASSWORD="${DBPASS:-$PGPASSWORD}" LARAVEL_STORAGE_PATH="$st" \
        CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION="${QUEUE_CONNECTION:-sync}" \
        BROADCAST_CONNECTION="${BROADCAST_CONNECTION:-null}" FILESYSTEM_DISK=local LOG_CHANNEL=single \
        MOZIA_PG_BIN_DIR="$PGB" "$@")
}

TABLES="users apps app_user app_roles app_users app_keys app_sessions app_plugins collections records record_versions files api_request_logs cloud_hooks migrations"
digest() { for t in $TABLES; do echo "$t $(psqlq "$1" "select count(*)||' '||md5(coalesce(string_agg(x::text,'|' order by x::text),'')) from $t x")"; done; }
files_digest() { (cd "$1/app" && find private public -type f ! -name .gitignore -exec sha256sum {} + 2>/dev/null | sort -k2) || (cd "$1/app" && find private public -type f ! -name .gitignore -exec shasum -a 256 {} + | sort -k2); }
now() { php -r 'echo microtime(true);'; }
# `artisan serve` runs the server as a child `php -S`; stop both, by port.
stop_serve_port() { pkill -f "artisan serve --host=127.0.0.1 --port=$1" 2>/dev/null; pkill -f "php -S 127.0.0.1:$1 " 2>/dev/null; sleep 1; }
port_free() { ! php -r 'exit(@fsockopen("127.0.0.1",(int)$argv[1])?0:1);' "$1" || { echo "refusing: port $1 is already in use" >&2; exit 2; }; }
wait_http() { for _ in $(seq 1 60); do curl -s -o /dev/null -m 2 "$1" && return 0; sleep 0.5; done; return 1; }
wait_port() { for _ in $(seq 1 60); do php -r 'exit(@fsockopen("127.0.0.1",(int)$argv[1])?0:1);' "$1" && return 0; sleep 0.5; done; return 1; }
json_get() { php -r '$v=json_decode(file_get_contents($argv[1]),true); foreach(array_slice($argv,2) as $k){$v=$v[$k]??null;} echo $v===null?"":(is_scalar($v)?$v:json_encode($v));' "$@"; }

# ---- results -------------------------------------------------------------------------------

MOZQ_PASS=0 MOZQ_FAIL=0
: > "$RESULTS/${MOZQ_GATE}.txt"
log() { printf '%s\n' "$*" | tee -a "$RESULTS/${MOZQ_GATE}.txt"; }
section() { log ""; log "## $*"; }
pass() { MOZQ_PASS=$((MOZQ_PASS + 1)); log "PASS  $*"; }
fail() { MOZQ_FAIL=$((MOZQ_FAIL + 1)); log "FAIL  $*"; }
# expect <description> <actual> <expected>
expect() { if [ "$2" = "$3" ]; then pass "$1 ($2)"; else fail "$1: got '$2', expected '$3'"; fi; }
# expect_cmd <description> <expected-exit> cmd...   (output goes to $W/commands.log)
expect_cmd() { local d=$1 want=$2; shift 2; "$@" >> "$W/commands.log" 2>&1; local got=$?; expect "$d: exit" "$got" "$want"; }

finish() {
    log ""
    log "environment: PHP $(php -r 'echo PHP_VERSION;'), PostgreSQL server $(psqlq postgres 'show server_version'), client $("$PGB/pg_dump" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), commit $(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo "${CIRCLE_SHA1:-unknown}")"
    if [ "$MOZQ_FAIL" = 0 ] && [ "$MOZQ_PASS" -gt 0 ]; then
        log "GATE ${MOZQ_GATE}: PASS (${MOZQ_PASS} checks)"; exit 0
    fi
    log "GATE ${MOZQ_GATE}: FAIL (${MOZQ_FAIL} of $((MOZQ_PASS + MOZQ_FAIL)) checks failed)"; exit 1
}
