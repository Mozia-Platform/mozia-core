# shellcheck shell=bash
#
# Release qualification helpers (REL-08B gates), sourced by the gate scripts beside it.
#
# These scripts create and DROP databases, roles and directories. They only ever touch:
#   - databases whose name starts with `mozq_` (and one role, `mozq_limited`);
#   - a PostgreSQL, MySQL or MariaDB server on the loopback interface;
#   - $MOZQ_WORK, a scratch directory they own.
# They refuse to start unless MOZQ_DISPOSABLE=yes, so nobody points them at a real
# installation by reflex. Synthetic data only; tokens and keys stay in $MOZQ_WORK (0700)
# and are never printed.
#
# Environment:
#   MOZQ_DISPOSABLE=yes   required
#   MOZQ_DB_ENGINE        pgsql (default) | mysql | mariadb; a gate runs only on the engines
#                         it lists in MOZQ_ENGINES before sourcing this file (default: pgsql)
#   PGHOST PGPORT PGUSER PGPASSWORD   pgsql: a superuser on a disposable server (default 127.0.0.1:5432)
#   MOZQ_PG_BIN_DIR       pgsql: directory with psql/pg_dump/pg_restore (default: the one on PATH)
#   MOZQ_DB_HOST MOZQ_DB_PORT MOZQ_DB_USER MOZQ_DB_PASSWORD
#                         mysql/mariadb: an account that may create and drop mozq_* databases
#                         (default 127.0.0.1:3306). SQL goes through PHP's PDO, so these gates
#                         need no MySQL or MariaDB client binaries.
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

export MOZQ_DB_ENGINE=${MOZQ_DB_ENGINE:-pgsql}
case " ${MOZQ_ENGINES:-pgsql} " in
    *" $MOZQ_DB_ENGINE "*) ;;
    *) echo "refusing: gate ${MOZQ_GATE} supports MOZQ_DB_ENGINE=${MOZQ_ENGINES:-pgsql}, got ${MOZQ_DB_ENGINE}" >&2; exit 2 ;;
esac

if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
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
DB_LABEL=PostgreSQL DBHOST=$PGHOST DBPORT=$PGPORT DBADMIN=$PGUSER DBADMINPASS=$PGPASSWORD MAINT_DB=postgres
else
export MOZQ_DB_HOST=${MOZQ_DB_HOST:-127.0.0.1} MOZQ_DB_PORT=${MOZQ_DB_PORT:-3306} \
    MOZQ_DB_USER=${MOZQ_DB_USER:?set MOZQ_DB_USER} MOZQ_DB_PASSWORD=${MOZQ_DB_PASSWORD:?set MOZQ_DB_PASSWORD}
case "$MOZQ_DB_HOST" in
    127.0.0.1 | localhost | ::1) ;;
    *) echo "refusing: MOZQ_DB_HOST must be a loopback address, got ${MOZQ_DB_HOST}" >&2; exit 2 ;;
esac
php -r 'exit(extension_loaded("pdo_mysql")?0:1);' \
    || { echo "PHP extension pdo_mysql is not loaded" >&2; exit 2; }
# The server collation Core requires (contract 4.7): binary and NO PAD.
case "$MOZQ_DB_ENGINE" in
    mysql) DB_LABEL=MySQL DB_COLLATION=utf8mb4_0900_bin ;;
    mariadb) DB_LABEL=MariaDB DB_COLLATION=utf8mb4_nopad_bin ;;
esac
DBHOST=$MOZQ_DB_HOST DBPORT=$MOZQ_DB_PORT DBADMIN=$MOZQ_DB_USER DBADMINPASS=$MOZQ_DB_PASSWORD MAINT_DB=""
fi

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

# PDO DSN for <db> on the engine under test; an empty <db> names no database (MySQL family).
pdo_dsn() {
    case "$MOZQ_DB_ENGINE" in
        pgsql) printf 'pgsql:host=%s;port=%s;dbname=%s' "$DBHOST" "$DBPORT" "${1:-$MAINT_DB}" ;;
        *) printf 'mysql:host=%s;port=%s;charset=utf8mb4%s' "$DBHOST" "$DBPORT" "${1:+;dbname=$1}" ;;
    esac
}
# wait_db [seconds] -- until the server accepts a PDO login as the admin account
wait_db() {
    local dsn; dsn=$(pdo_dsn "$MAINT_DB")
    for _ in $(seq 1 "${1:-60}"); do
        MOZQ_DSN="$dsn" MOZQ_U="$DBADMIN" MOZQ_P="$DBADMINPASS" php -r '
            try { new PDO(getenv("MOZQ_DSN"), getenv("MOZQ_U"), getenv("MOZQ_P")); } catch (Throwable $e) { exit(1); }' 2>/dev/null && return 0
        sleep 1
    done
    return 1
}
# myq <db> <sql> -- MySQL family, through PDO, printed like `psql -qAt`: one line per row,
# columns joined by |, NULL as empty, every result set of a multi-statement string. The
# session runs in UTC, as Core's own connection does (contract 4.7).
myq() {
    { [ "$1" = "$MAINT_DB" ] || dbname_ok "$1"; } || return 1
    MOZQ_DSN="$(pdo_dsn "$1")" MOZQ_U="$DBADMIN" MOZQ_P="$DBADMINPASS" MOZQ_SQL="$2" php -r '
        try {
            $pdo = new PDO(getenv("MOZQ_DSN"), getenv("MOZQ_U"), getenv("MOZQ_P"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec("SET time_zone = \x27+00:00\x27");
            $st = $pdo->query(getenv("MOZQ_SQL"));
            do {
                if ($st->columnCount() > 0) {
                    foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) {
                        echo implode("|", array_map(fn ($v) => $v === null ? "" : (string) $v, $row)), "\n";
                    }
                }
            } while ($st->nextRowset());
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage()."\n");
            exit(1);
        }'
}
# dbq <db> <sql> -- the engine under test; on pgsql exactly psqlq
dbq() { if [ "$MOZQ_DB_ENGINE" = pgsql ]; then psqlq "$@"; else myq "$@"; fi; }
server_version() {
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then psqlq postgres 'show server_version'; else myq "" 'select version()'; fi
}
# MySQL-family names are also quoted with backticks, so they are restricted further.
myname_ok() { dbname_ok "$1" && case "$1" in *[!a-z0-9_]*) echo "refusing database name $1" >&2; return 1 ;; esac; }
newdb() {
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
        dbname_ok "$1" || exit 2; "$PGB/dropdb" --if-exists "$1" 2>/dev/null; "$PGB/createdb" "$1"
    else
        myname_ok "$1" || exit 2
        myq "" "drop database if exists \`$1\`; create database \`$1\` character set utf8mb4 collate $DB_COLLATION"
    fi
}
dropdbs() {
    for db in "$@"; do
        if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
            dbname_ok "$db" && "$PGB/dropdb" --if-exists "$db" 2>/dev/null
        else
            myname_ok "$db" && myq "" "drop database if exists \`$db\`" 2>/dev/null
        fi
    done
}
if [ "$MOZQ_DB_ENGINE" != pgsql ]; then
    # A MySQL-family container accepts TCP logins only once its initialisation is complete.
    wait_db "${MOZQ_DB_WAIT:-30}" \
        || { echo "cannot connect to ${DB_LABEL} at ${DBHOST}:${DBPORT} as ${DBADMIN}" >&2; exit 2; }
fi
newstorage() { rm -rf "$1"; mkdir -p "$1"/app/private "$1"/app/public "$1"/framework/cache/data "$1"/framework/sessions "$1"/framework/views "$1"/logs; }
newkey() { php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$1"; chmod 600 "$1"; }

# env_run <db> <storage> <keyfile|''> cmd... -- run cmd in the repository with that environment
env_run() {
    local db=$1 st=$2 key=$3; shift 3
    # Client tool directories for the backup commands: the one this engine uses, when known.
    local tools=()
    [ -n "${PGB:-}" ] && tools+=(MOZIA_PG_BIN_DIR="$PGB")
    [ -n "${MOZQ_MYSQL_BIN_DIR:-}" ] && tools+=(MOZIA_MYSQL_BIN_DIR="$MOZQ_MYSQL_BIN_DIR")
    [ -n "${MOZQ_MARIADB_BIN_DIR:-}" ] && tools+=(MOZIA_MARIADB_BIN_DIR="$MOZQ_MARIADB_BIN_DIR")
    (cd "${APP_DIR:-$REPO}" && env APP_ENV=local APP_DEBUG=false APP_URL="http://127.0.0.1:${MOZQ_HTTP_PORT:-18766}" \
        APP_KEY="$([ -n "$key" ] && cat "$key")" DB_CONNECTION="$MOZQ_DB_ENGINE" DB_HOST="$DBHOST" DB_PORT="$DBPORT" DB_DATABASE="$db" \
        DB_USERNAME="${DBUSER:-$DBADMIN}" DB_PASSWORD="${DBPASS:-$DBADMINPASS}" LARAVEL_STORAGE_PATH="$st" \
        CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION="${QUEUE_CONNECTION:-sync}" \
        BROADCAST_CONNECTION="${BROADCAST_CONNECTION:-null}" FILESYSTEM_DISK=local LOG_CHANNEL=single \
        ${tools[@]+"${tools[@]}"} "$@")
}

TABLES="users apps app_user app_roles app_users app_keys app_sessions app_plugins collections records record_versions files api_request_logs cloud_hooks migrations"
# Per table: rows and a digest of their content. pgsql: md5 over the rows' text. MySQL family:
# CHECKSUM TABLE, comparable between two tables created by the same dump on the same server
# (G8 compares a source and its restore).
digest() {
    local t
    for t in $TABLES; do
        if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
            echo "$t $(psqlq "$1" "select count(*)||' '||md5(coalesce(string_agg(x::text,'|' order by x::text),'')) from $t x")"
        else
            echo "$t $(myq "$1" "select count(*) from \`$t\`") $(myq "$1" "checksum table \`$t\`" | cut -d'|' -f2)"
        fi
    done
}
# numbers_sql <n> -- MySQL family: a derived table `g` with column `n` = 1..<n> (at most
# 1,000,000), from cross-joined digit tables: no generate_series, no recursion limit. Only as
# many digit tables as <n> needs, so 5 rows read 10 and 100,000 rows read 100,000.
numbers_sql() {
    [ "$1" -ge 1 ] && [ "$1" -le 1000000 ] || { echo "numbers_sql: 1 to 1000000, got $1" >&2; return 1; }
    local d="(select 0 d union all select 1 union all select 2 union all select 3 union all select 4 union all select 5 union all select 6 union all select 7 union all select 8 union all select 9)"
    local from="" expr="" i=0 scale=1
    while :; do
        from="${from:+$from cross join }$d t$i"
        expr="${expr:+$expr + }$scale*t$i.d"
        i=$((i + 1)) scale=$((scale * 10))
        [ "$scale" -ge "$1" ] && break
    done
    printf '(select %s + 1 as n from %s having n <= %s) g' "$expr" "$from" "$1"
}
# tables_in <db> -- base tables in that database
tables_in() {
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then psqlq "$1" "select count(*) from pg_tables where schemaname='public'"
    else myq "$1" "select count(*) from information_schema.tables where table_schema = database()"; fi
}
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
# expect_cmd <description> <expected-exit> cmd...   (output goes to $W/commands.log; on an
# unexpected exit its last 40 lines are also printed, so the gate log shows why)
expect_cmd() {
    local d=$1 want=$2 got; shift 2
    "$@" > "$W/last-command.log" 2>&1; got=$?
    cat "$W/last-command.log" >> "$W/commands.log"
    expect "$d: exit" "$got" "$want"
    [ "$got" = "$want" ] || tail -n 40 "$W/last-command.log" | sed 's/^/    | /'
}

finish() {
    log ""
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
        log "environment: PHP $(php -r 'echo PHP_VERSION;'), PostgreSQL server $(psqlq postgres 'show server_version'), client $("$PGB/pg_dump" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), commit $(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo "${CIRCLE_SHA1:-unknown}")"
    else
        log "environment: PHP $(php -r 'echo PHP_VERSION;'), ${DB_LABEL} server $(server_version), client PDO pdo_mysql, commit $(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo "${CIRCLE_SHA1:-unknown}")"
    fi
    if [ "$MOZQ_FAIL" = 0 ] && [ "$MOZQ_PASS" -gt 0 ]; then
        log "GATE ${MOZQ_GATE}: PASS (${MOZQ_PASS} checks)"; exit 0
    fi
    log "GATE ${MOZQ_GATE}: FAIL (${MOZQ_FAIL} of $((MOZQ_PASS + MOZQ_FAIL)) checks failed)"; exit 1
}
