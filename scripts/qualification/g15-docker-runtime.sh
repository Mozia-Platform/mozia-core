#!/usr/bin/env bash
#
# G15 -- the production Docker image at runtime, with the logging defaults left alone
# (LOG_CHANNEL=stack, LOG_STACK=single: one storage/logs/laravel.log for every process).
#
#   1. Processes: the queue workers and the scheduler run as www-data, like php-fpm's
#      workers; no artisan process runs as root.
#   2. One log: the first line comes from a queue worker (a partition it cannot create), the
#      file is www-data's, and a web request that logs afterwards gets its designed 503
#      (REALTIME_UNAVAILABLE) and its line in the same file, not a 500. Nothing under
#      storage/ or bootstrap/cache is owned by root.
#   3. Partitions through the worker: a new collection gets its partition, records land in it.
#   4. Backup and restore inside the image (pg_dump 16 in the image), as www-data, into a
#      second disposable database and a second container: tables, partitions and rows match.
#
# On MySQL and MariaDB (MOZQ_DB_ENGINE) the image is the same and so are sections 1 and 2;
# the worker's first line comes from a missing table instead of an overlapping partition.
# Section 3 asserts that records are not partitioned (D7). Section 4 uses mariadb-dump from
# the image on MariaDB. On MySQL 8.4 the image has no client (owner decision on Q7): it
# asserts that mozia:backup refuses, then rehearses the sidecar procedure with the database
# container itself (the official mysql image) as the sidecar -- dump there, adopt it with
# --database-dump, restore it there, finish with --database-restored-externally.
#
# It starts its own containers and network (mozq-g15-*) from an image the caller built, and
# removes only those. It refuses to start if any of them already exists. Synthetic data only;
# the env files (APP_KEY, database password) and the app key stay in $W (0700), never printed.
#
# Environment:
#   MOZQ_DISPOSABLE=yes   required
#   MOZQ_IMAGE            the image under test (required)
#   MOZQ_DB_ENGINE        pgsql (default) | mysql | mariadb
#   MOZQ_DB_IMAGE         the database server image (default postgres:16-alpine, mysql:8.4 or
#                         mariadb:11.4 by engine)
#   MOZQ_HTTP_PORT        loopback port for the app (default 18780)
#   MOZQ_WORK, MOZQ_RESULTS   as in lib.sh

set -uo pipefail

if [ "${MOZQ_DISPOSABLE:-}" != "yes" ]; then
    echo "refusing: this gate starts and removes mozq-g15-* containers. Set MOZQ_DISPOSABLE=yes on a disposable machine." >&2
    exit 2
fi
IMAGE=${MOZQ_IMAGE:?set MOZQ_IMAGE to the image under test}
REPO=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
W=${MOZQ_WORK:-${TMPDIR:-/tmp}/mozq-g15}
case "$W" in /|"$HOME"|"$REPO"|"$REPO"/*) echo "refusing: unsafe MOZQ_WORK ${W}" >&2; exit 2 ;; esac
RESULTS=${MOZQ_RESULTS:-$REPO/test-results/qualification}
mkdir -p "$RESULTS" "$W" && chmod 700 "$W"

P=mozq-g15 PORT=${MOZQ_HTTP_PORT:-18780}; NET=$P-net BASE=http://127.0.0.1:$PORT
ENGINE=${MOZQ_DB_ENGINE:-pgsql}
case "$ENGINE" in
    pgsql) DBC=$P-pg DB_IMAGE=${MOZQ_DB_IMAGE:-postgres:16-alpine} DB_PORT=5432 LABEL=PostgreSQL ;;
    # Pinned: the official image is also the sidecar client, and --system-command needs
    # mysql 8.4.3 or newer (8.4.3 release notes). CI pins the same patch.
    mysql) DBC=$P-mysql DB_IMAGE=${MOZQ_DB_IMAGE:-mysql:8.4.13} DB_PORT=3306 LABEL=MySQL DB_CLI=mysql DB_ENV=MYSQL DB_TCP_OPTS="" ;;
    # The MariaDB 11.4 client verifies TLS by default; this loopback check does not use TLS.
    mariadb) DBC=$P-mariadb DB_IMAGE=${MOZQ_DB_IMAGE:-mariadb:11.4} DB_PORT=3306 LABEL=MariaDB DB_CLI=mariadb DB_ENV=MARIADB DB_TCP_OPTS="--skip-ssl" ;;
    *) echo "refusing: MOZQ_DB_ENGINE must be pgsql, mysql or mariadb, got ${ENGINE}" >&2; exit 2 ;;
esac
# Restore-client hardening per engine: the client runs no client command from the dump
# (QA2-DB12-14). Must equal MySqlDumpTool::RESTORE_SAFETY and MariaDbDumpTool::RESTORE_SAFETY;
# SqlDialectBackupToolsTest checks these two lines.
RESTORE_SAFETY_MYSQL="--binary-mode --system-command=OFF"
RESTORE_SAFETY_MARIADB="--binary-mode --sandbox"
for c in $DBC $P-redis $P-app $P-app2; do
    docker container inspect "$c" >/dev/null 2>&1 && { echo "refusing: container $c already exists" >&2; exit 2; }
done
docker network inspect "$NET" >/dev/null 2>&1 && { echo "refusing: network $NET already exists" >&2; exit 2; }
cleanup() { docker rm -f -v $P-app $P-app2 $P-redis $DBC >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1; rm -f "$W"/*.env "$W"/key-header; }
trap cleanup EXIT

MOZQ_PASS=0 MOZQ_FAIL=0
: > "$RESULTS/G15.txt"
log() { printf '%s\n' "$*" | tee -a "$RESULTS/G15.txt"; }
section() { log ""; log "## $*"; }
pass() { MOZQ_PASS=$((MOZQ_PASS + 1)); log "PASS  $*"; }
fail() { MOZQ_FAIL=$((MOZQ_FAIL + 1)); log "FAIL  $*"; }
expect() { if [ "$2" = "$3" ]; then pass "$1 ($2)"; else fail "$1: got '$2', expected '$3'"; fi; }
# On an unexpected exit the command's last 40 lines are printed too, so the gate log shows why.
expect_cmd() {
    local d=$1 want=$2 got; shift 2
    "$@" > "$W/last-command.log" 2>&1; got=$?
    cat "$W/last-command.log" >> "$W/commands.log"
    expect "$d: exit" "$got" "$want"
    [ "$got" = "$want" ] || tail -n 40 "$W/last-command.log" | sed 's/^/    | /'
}

app() { docker exec -u www-data $P-app "$@"; }
app2() { docker exec -u www-data $P-app2 "$@"; }
if [ "$ENGINE" = pgsql ]; then
sql() { docker exec $P-pg psql -U mozia -d "$1" -qAtc "$2"; }
else
# Credentials live in option files (0600) inside the database container, written over stdin
# by the shell's builtin printf: never on a command line, never in a process environment.
# --defaults-extra-file must come first.
APP_CNF=/tmp/mozq-app.cnf ROOT_CNF=/tmp/mozq-root.cnf
# Passwords here are generated hex; anything an option file cannot hold verbatim is refused.
cnf_safe() { case "$1" in *[\"\\]*) echo "refusing: a password with \" or \\ cannot be written to an option file" >&2; exit 2 ;; esac; }
write_cnf() { cnf_safe "$3"; printf '[client]\nuser=%s\npassword="%s"\n' "$2" "$3" | docker exec -i $DBC sh -c "umask 077; cat > $1"; }
sql() { docker exec $DBC $DB_CLI --defaults-extra-file=$APP_CNF -N -B -e "$2" "$1"; }
rootsql() { docker exec $DBC $DB_CLI --defaults-extra-file=$ROOT_CNF -N -B -e "$1"; }
# A TCP login works only once the entrypoint's initialisation (networking off) is over.
db_ready() { docker exec $DBC $DB_CLI --defaults-extra-file=$APP_CNF -h 127.0.0.1 $DB_TCP_OPTS -N -B -e 'select 1' mozq_app >/dev/null 2>&1 && echo up; }
fi
# HOME=/tmp: PsySH keeps its config under HOME, and www-data's may not exist in the image.
tinker() { docker exec -u www-data -e HOME=/tmp $P-app php artisan tinker --execute "$1" 2>> "$W/commands.log" | tail -1; }
logged() { app sh -c 'f=storage/logs/laravel.log; if [ -f "$f" ]; then grep -c -F -- "$1" "$f" || true; else echo 0; fi' sh "$1"; }
# "<user> <command line>" for every process in a container
procs() { docker exec "$1" sh -c 'for p in /proc/[0-9]*; do c=$(tr "\0" " " < "$p/cmdline" 2>/dev/null); [ -n "$c" ] && echo "$(stat -c %U "$p") $c"; done'; }
users_of() { printf '%s\n' "$1" | grep -F -- "$2" | awk '{print $1}' | sort -u | tr '\n' ' ' | sed 's/ $//'; }
wait_for() { for _ in $(seq 1 "$1"); do [ "$(eval "$2")" = "$3" ] && return 0; sleep 1; done; return 1; }

section "0. Containers"
PW=$(openssl rand -hex 16)
if [ "$ENGINE" = pgsql ]; then
printf 'POSTGRES_DB=mozq_app\nPOSTGRES_USER=mozia\nPOSTGRES_PASSWORD=%s\n' "$PW" > "$W/pg.env"
else
RPW=$(openssl rand -hex 16)
printf '%s_DATABASE=mozq_app\n%s_USER=mozia\n%s_PASSWORD=%s\n%s_ROOT_PASSWORD=%s\n' "$DB_ENV" "$DB_ENV" "$DB_ENV" "$PW" "$DB_ENV" "$RPW" > "$W/db.env"
fi
cat > "$W/app.env" <<EOF
APP_NAME=Mozia
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=$BASE
DB_CONNECTION=$ENGINE
DB_HOST=$DBC
DB_PORT=$DB_PORT
DB_DATABASE=mozq_app
DB_USERNAME=mozia
DB_PASSWORD=$PW
REDIS_CLIENT=phpredis
REDIS_HOST=$P-redis
REDIS_PORT=6379
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
FILESYSTEM_DISK=local
BROADCAST_CONNECTION=null
MAIL_MAILER=log
EOF
# The restore target: another database, and its own Redis databases so its workers never
# take the first container's jobs. Same APP_KEY, as a restore requires.
sed -e 's/^DB_DATABASE=.*/DB_DATABASE=mozq_restore/' "$W/app.env" > "$W/app2.env"
printf 'REDIS_DB=2\nREDIS_CACHE_DB=3\n' >> "$W/app2.env"
chmod 600 "$W"/*.env
docker network create "$NET" >/dev/null
if [ "$ENGINE" = pgsql ]; then
docker run -d --name $P-pg --network "$NET" --tmpfs /var/lib/postgresql/data:rw,size=1g --env-file "$W/pg.env" $DB_IMAGE >/dev/null
docker run -d --name $P-redis --network "$NET" redis:7-alpine >/dev/null
wait_for 60 "docker exec $P-pg pg_isready -U mozia -d mozq_app >/dev/null 2>&1 && echo up" up || { fail "PostgreSQL did not start"; }
else
# Vendor defaults, no server flags: Core's connection options alone must be enough. No
# tmpfs: InnoDB's default O_DIRECT and native AIO are not reliable on it. The anonymous data
# volume goes with the container (docker rm -v in cleanup).
docker run -d --name $DBC --network "$NET" --env-file "$W/db.env" "$DB_IMAGE" >/dev/null
write_cnf $APP_CNF mozia "$PW"; write_cnf $ROOT_CNF root "$RPW"
docker run -d --name $P-redis --network "$NET" redis:7-alpine >/dev/null
wait_for 120 db_ready up || { fail "$LABEL did not start"; }
fi
# MySQL: the sidecar procedure shares a directory between the official client and the app.
APP_MOUNT=()
if [ "$ENGINE" = mysql ]; then
    SHARE=$W/share; mkdir -p "$SHARE" && chmod 755 "$SHARE"; APP_MOUNT=(-v "$SHARE:/backups")
fi
docker run -d --name $P-app --network "$NET" -p 127.0.0.1:$PORT:80 ${APP_MOUNT[@]+"${APP_MOUNT[@]}"} --env-file "$W/app.env" "$IMAGE" >/dev/null
wait_for 90 "curl -s -o /dev/null -w '%{http_code}' $BASE/up" 200 || fail "$BASE/up did not answer 200"
if [ "$ENGINE" = pgsql ]; then
log "image $IMAGE; PostgreSQL $(sql mozq_app 'show server_version'); PHP $(app php -r 'echo PHP_VERSION;'); pg_dump in the image: $(app pg_dump --version | grep -Eo '[0-9]+\.[0-9]+' | head -1)"
else
log "image $IMAGE; $LABEL $(sql mozq_app 'select version()') ($DB_IMAGE); PHP $(app php -r 'echo PHP_VERSION;'); mariadb-dump in the image: $(app mariadb-dump --version 2>&1 | grep -Eo '[0-9]+\.[0-9]+\.[0-9]+-MariaDB' | head -1)"
fi
log "log file before any request: $(app sh -c 'ls -l storage/logs/laravel.log 2>/dev/null || echo absent')"
expect_cmd "migrate as www-data" 0 app php artisan migrate --force

section "0b. Database drivers and clients in the image (every engine)"
expect "PDO drivers" "$(app php -r 'echo implode(" ", array_values(array_intersect(["pgsql", "mysql"], PDO::getAvailableDrivers())));')" "pgsql mysql"
expect_cmd "mariadb-dump --version" 0 app mariadb-dump --version
expect "a MariaDB binary under the name mysqldump" "$(app sh -c 'command -v mysqldump || echo absent')" "absent"

if [ "$ENGINE" != pgsql ]; then
section "0c. Restore client hardening ($LABEL)"
# The restore client mozia:restore (or the sidecar) uses, with its hardening flags, must run
# SQL, and must not act on a client command in its input: a \u to another database is sent to
# the server as text (refused there, and --force goes on), so the current database stays.
rootsql "create database mozq_pre; grant all on mozq_pre.* to 'mozia'@'%'" >/dev/null
if [ "$ENGINE" = mysql ]; then
    # The sidecar: the official image, its options in a read-only option file. Named *.env
    # so this gate's cleanup removes it.
    ( umask 077; printf '[client]\nhost=%s\nuser=mozia\npassword="%s"\n' "$DBC" "$PW" > "$W/sidecar-client.env" )
    sidecar() { docker run --rm -i --network "$NET" --user "$(id -u):$(id -g)" -v "$W/sidecar-client.env:/etc/mozia-client.cnf:ro" -v "$SHARE:/backups" "$DB_IMAGE" "$@"; }
    # shellcheck disable=SC2086 # the flag list splits into its words
    hardened() { sidecar mysql --defaults-extra-file=/etc/mozia-client.cnf $RESTORE_SAFETY_MYSQL --default-character-set=utf8mb4 --batch --skip-column-names "$@" mozq_app; }
else
    # The image's own client, the one mozia:restore runs on MariaDB.
    printf '[client]\nhost=%s\nuser=mozia\npassword="%s"\nskip-ssl\n' "$DBC" "$PW" | docker exec -i $P-app sh -c 'umask 077; cat > /tmp/mozq-pre.cnf'
    # shellcheck disable=SC2086 # the flag list splits into its words
    hardened() { docker exec -i $P-app mariadb --defaults-extra-file=/tmp/mozq-pre.cnf $RESTORE_SAFETY_MARIADB --default-character-set=utf8mb4 --batch --skip-column-names "$@" mozq_app; }
fi
expect "the restore client accepts its hardening flags (SELECT 1)" "$(printf 'SELECT 1;\n' | hardened 2>> "$W/commands.log")" "1"
expect "a \\u in the input does not switch the database" "$(printf '\\u mozq_pre\n;\nSELECT DATABASE();\n' | hardened --force 2>> "$W/commands.log" | tail -1)" "mozq_app"
fi

section "1. Processes"
ps1=$(procs $P-app)
expect "queue worker (default) user" "$(users_of "$ps1" 'artisan queue:work --queue=default')" "www-data"
expect "queue worker (realtime) user" "$(users_of "$ps1" 'artisan queue:work --queue=realtime')" "www-data"
expect "scheduler user" "$(users_of "$ps1" 'schedule:run')" "www-data"
expect "php-fpm pool workers user" "$(users_of "$ps1" 'php-fpm: pool')" "www-data"
expect "artisan processes running as root" "$(printf '%s\n' "$ps1" | awk '$1 == "root"' | grep -c artisan)" "0"

section "2. One log, written first by a worker"
sql mozq_app "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-g15.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('G15','g15',1,now(),now()); insert into collections(app_id,name,created_at,updated_at) values(1,'blocked',now(),now()),(1,'posts',now(),now());" >/dev/null
if [ "$ENGINE" = pgsql ]; then
# Another partition already covers collection 1, so the worker's CREATE fails and it logs.
sql mozq_app "create table mozq_overlap_1 partition of records for values in (1)" >/dev/null
WORKER_LINE='Failed to create partition records_collection_1' WORKER_WHAT='the failed partition'
WORKER_JOB='event(new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(1))); echo "queued";'
else
# No partitions here (D7). The analytics table is renamed away and the analytics listener
# is queued directly, as Laravel queues a listener (CallQueuedListener): its INSERT fails in
# the worker, which logs the exception. Not through the event: the listener is registered
# on the abstract MoziaEvent, and Laravel fires listeners for an event's class and
# interfaces only (F2 b0ee651c). Not a queued closure: one written in tinker's eval'd code
# failed in the worker without reaching the table (F2 rc2), most likely because its source
# cannot be read back from eval'd code.
sql mozq_app "rename table analytics to mozq_analytics_away" >/dev/null
WORKER_LINE='Base table or view not found' WORKER_WHAT='the missing table'
WORKER_JOB='dispatch(new \Illuminate\Events\CallQueuedListener(\App\Listeners\TrackEventAnalytics::class, "handle", [new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(1))])); echo "queued";'
fi
expect "no log file before the worker's line" "$(app sh -c 'test -e storage/logs/laravel.log && echo present || echo absent')" "absent"
QUEUED=$(tinker "$WORKER_JOB" 2>&1)
wait_for 60 "logged '$WORKER_LINE' | awk '{print (\$1 > 0) ? \"yes\" : \"no\"}'" yes || true
expect "the worker logged $WORKER_WHAT" "$(logged "$WORKER_LINE" | awk '{print ($1 > 0) ? "yes" : "no"}')" "yes"
if [ "$(logged "$WORKER_LINE" | awk '{print ($1 > 0) ? "yes" : "no"}')" != yes ]; then
    # Why: did the event queue, and what did the workers say?
    printf '%s\n' "$QUEUED" | tail -n 20 | sed 's/^/    tinker | /'
    docker logs --tail 40 $P-app 2>&1 | sed 's/^/    app | /'
    app sh -c 'tail -n 20 storage/logs/laravel.log 2>/dev/null' | cut -c1-300 | sed 's/^/    laravel.log | /'
fi
[ "$ENGINE" = pgsql ] || sql mozq_app "rename table mozq_analytics_away to analytics" >/dev/null
expect "laravel.log owner" "$(app stat -c '%U:%G' storage/logs/laravel.log 2>/dev/null)" "www-data:www-data"
RAW=$(tinker 'echo \Modules\Apps\app\Models\AppKey::issue(\Modules\Apps\app\Models\App::findOrFail(1), \App\Enums\AppKeyType::MasterKey)->rawKey;')
printf 'X-Mozia-App-Key: %s\n' "$RAW" > "$W/key-header"; chmod 600 "$W/key-header"; unset RAW
code=$(curl -s -o "$W/subscribe.json" -w '%{http_code}' -X POST -H @"$W/key-header" -H 'Content-Type: application/json' -H 'Accept: application/json' --data '{"collection":"posts"}' "$BASE/api/apps/1/realtime/subscribe")
expect "web request that logs, after the worker created the file: status" "$code" "503"
expect "its designed error code" "$(grep -o '"code":"[A-Z_]*"' "$W/subscribe.json" | head -1)" '"code":"REALTIME_UNAVAILABLE"'
expect "its line is in the same laravel.log" "$(logged 'Realtime subscription refused: no transport')" "1"
expect "files under storage/ and bootstrap/cache owned by root" "$(docker exec $P-app find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"

if [ "$ENGINE" = pgsql ]; then
section "3. Partitions through the worker"
tinker 'event(new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(2))); echo "queued";' >/dev/null
wait_for 60 "sql mozq_app \"select count(*) from pg_class where relname = 'records_collection_2'\"" 1 || true
expect "records_collection_2 created by the worker" "$(sql mozq_app "select count(*) from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'records'::regclass and c.relname = 'records_collection_2'")" "1"
sql mozq_app "insert into records(app_id,collection_id,data,created_at,updated_at) select 1,2,jsonb_build_object('n',g),now(),now() from generate_series(1,25) g" >/dev/null
expect "collection 2 records in its partition" "$(sql mozq_app 'select count(*) from records_collection_2')" "25"
else
section "3. No partitions on $LABEL (D7), with the same worker event"
expect "partitioning reported as unsupported" "$(tinker 'echo app(\App\Support\Database\PartitionManager::class)->isSupported() ? "yes" : "no";')" "no"
tinker 'event(new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(2))); echo "queued";' >/dev/null
sql mozq_app "insert into records(app_id,collection_id,data,created_at,updated_at) values $(for g in $(seq 1 25); do printf "%s(1,2,json_object('n',%s),now(),now())" "$([ "$g" = 1 ] || echo ,)" "$g"; done)" >/dev/null
expect "collection 2 records stored" "$(sql mozq_app 'select count(*) from records where collection_id = 2')" "25"
expect "tables named records_collection_*" "$(sql mozq_app "select count(*) from information_schema.tables where table_schema = database() and table_name like 'records\\_collection\\_%'")" "0"
fi

section "4. Backup and restore inside the image"
if [ "$ENGINE" = mysql ]; then
# Owner decision on Q7: the image carries no MySQL client, so in the image the command must
# refuse, name the sidecar route, and write nothing.
app php artisan down >/dev/null 2>&1
app php artisan mozia:backup /tmp/mozq-refused > "$W/refused.log" 2>&1
expect "mozia:backup in the image without a MySQL client: exit / names --database-dump / backup directories" \
    "$([ $? != 0 ] && echo refused) $(grep -c -- '--database-dump' "$W/refused.log") $(app sh -c 'ls -d /tmp/mozq-refused/mozia-backup-* 2>/dev/null | wc -l' | tr -d ' ')" "refused 1 0"
app php artisan up >/dev/null 2>&1
# The documented sidecar procedure (BACKUP_RESTORE.md): the official image, `docker run --rm`,
# the client options in a read-only option file (sidecar(), section 0c), the dump into a
# directory the app container also mounts.
sidecar_dump() { sidecar mysqldump --defaults-extra-file=/etc/mozia-client.cnf --single-transaction --routines --triggers --hex-blob \
    --default-character-set=utf8mb4 --no-tablespaces --skip-add-drop-table --set-gtid-purged=OFF --result-file="/backups/$1" mozq_app; }
# A dump made before the window began does not hold the window's token (written by `down`):
# refused, and nothing is written.
expect_cmd "sidecar dump before maintenance mode" 0 sidecar_dump early.sql
sleep 2
app php artisan down >/dev/null 2>&1
app php artisan mozia:backup /tmp/mozq-early --database-dump=/backups/early.sql > "$W/early.log" 2>&1
expect "--database-dump of a dump from before the window: exit / reason / backup directories" \
    "$([ $? != 0 ] && echo refused) $(grep -c 'was not made inside this maintenance window' "$W/early.log") $(app sh -c 'ls -d /tmp/mozq-early/mozia-backup-* 2>/dev/null | wc -l' | tr -d ' ')" "refused 1 0"
expect_cmd "sidecar dump during maintenance mode" 0 sidecar_dump mozia-db.sql
expect_cmd "mozia:backup --database-dump (sidecar dump, maintenance mode)" 0 app php artisan mozia:backup /tmp/mozq-backup --database-dump=/backups/mozia-db.sql
app php artisan up >/dev/null 2>&1
B=$(app sh -c 'ls -d /tmp/mozq-backup/mozia-backup-* | head -1')
expect_cmd "mozia:backup-verify" 0 app php artisan mozia:backup-verify "$B"
expect "manifest records the external dump and the rows it holds" "$(app php -r '$m=json_decode(file_get_contents($argv[1]."/manifest.json"),true); echo $m["database"]["dump"]," ",$m["database"]["client"]," ",$m["database"]["tables"]["records"] ?? "none";' "$B")" "external mysqldump $(sql mozq_app 'select count(*) from records')"
rootsql "create database mozq_restore character set utf8mb4 collate utf8mb4_0900_bin; grant all on mozq_restore.* to 'mozia'@'%'" >/dev/null
# The documented sidecar restore, into the empty database (the dump has no USE and no DROP).
# The same client settings as mozia:restore: utf8mb4 (also SET NAMES, for a server that
# ignores the handshake), and Laravel's strict SQL mode. The init command must equal
# App\Support\Backup\Tools\MySqlFamilyDumpTool::RESTORE_INIT_COMMAND (built from
# RESTORE_SQL_MODE); SqlDialectBackupToolsTest checks this line against it. These are the
# settings the dump inspection lexed the dump under, never NO_BACKSLASH_ESCAPES (QA2-DB12-12).
# $RESTORE_SAFETY_MYSQL (MySqlDumpTool::RESTORE_SAFETY): the client runs no client command
# from the dump, no \u and no \! (QA2-DB12-14).
# shellcheck disable=SC2086 # the flag list splits into its words
app cat "$B/database.dump" | sidecar mysql --defaults-extra-file=/etc/mozia-client.cnf $RESTORE_SAFETY_MYSQL --default-character-set=utf8mb4 \
    "--init-command=SET NAMES utf8mb4, SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'" \
    mozq_restore 2>> "$W/commands.log"
expect "sidecar restore of database.dump" "$?" "0"
docker run -d --name $P-app2 --network "$NET" --env-file "$W/app2.env" "$IMAGE" >/dev/null
wait_for 60 "docker exec $P-app2 sh -c 'wget -q -O /dev/null http://127.0.0.1/up && echo up'" up || true
app tar -C /tmp -cf - mozq-backup | docker exec -i -u www-data $P-app2 tar -C /tmp -xf -
expect_cmd "mozia:restore --database-restored-externally (files and verification)" 0 app2 php artisan mozia:restore "$B" --yes --database-restored-externally
for t in users apps app_keys collections records; do
    expect "$t rows match" "$(sql mozq_restore "select count(*) from $t" 2>/dev/null)" "$(sql mozq_app "select count(*) from $t")"
done
expect "files under storage/ and bootstrap/cache owned by root, restore target" "$(docker exec $P-app2 find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"
else
app php artisan down >/dev/null 2>&1
expect_cmd "mozia:backup as www-data (maintenance mode)" 0 app php artisan mozia:backup /tmp/mozq-backup
app php artisan up >/dev/null 2>&1
B=$(app sh -c 'ls -d /tmp/mozq-backup/mozia-backup-* | head -1')
expect_cmd "mozia:backup-verify" 0 app php artisan mozia:backup-verify "$B"
if [ "$ENGINE" = pgsql ]; then
sql mozq_app "create database mozq_restore" >/dev/null
COMPARED="users apps app_keys collections records records_collection_2 records_default"
else
rootsql "create database mozq_restore character set utf8mb4 collate utf8mb4_nopad_bin; grant all on mozq_restore.* to 'mozia'@'%'" >/dev/null
COMPARED="users apps app_keys collections records"
fi
docker run -d --name $P-app2 --network "$NET" --env-file "$W/app2.env" "$IMAGE" >/dev/null
wait_for 60 "docker exec $P-app2 sh -c 'wget -q -O /dev/null http://127.0.0.1/up && echo up'" up || true
app tar -C /tmp -cf - mozq-backup | docker exec -i -u www-data $P-app2 tar -C /tmp -xf -
expect_cmd "mozia:restore as www-data into an empty database" 0 app2 php artisan mozia:restore "$B" --yes
for t in $COMPARED; do
    expect "$t rows match" "$(sql mozq_restore "select count(*) from $t" 2>/dev/null)" "$(sql mozq_app "select count(*) from $t")"
done
[ "$ENGINE" = pgsql ] && expect "partitions of records match" "$(sql mozq_restore "select count(*) from pg_inherits where inhparent = 'records'::regclass")" "$(sql mozq_app "select count(*) from pg_inherits where inhparent = 'records'::regclass")"
expect "files under storage/ and bootstrap/cache owned by root, restore target" "$(docker exec $P-app2 find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"
fi
expect "files under storage/ and bootstrap/cache owned by root, source" "$(docker exec $P-app find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"

log ""
log "environment: image $IMAGE, database $LABEL ($DB_IMAGE), commit $(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo "${CIRCLE_SHA1:-unknown}")"
if [ "$MOZQ_FAIL" = 0 ] && [ "$MOZQ_PASS" -gt 0 ]; then log "GATE G15: PASS (${MOZQ_PASS} checks)"; exit 0; fi
log "GATE G15: FAIL (${MOZQ_FAIL} of $((MOZQ_PASS + MOZQ_FAIL)) checks failed)"; exit 1
