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
# It starts its own containers and network (mozq-g15-*) from an image the caller built, and
# removes only those. It refuses to start if any of them already exists. Synthetic data only;
# the env files (APP_KEY, database password) and the app key stay in $W (0700), never printed.
#
# Environment:
#   MOZQ_DISPOSABLE=yes   required
#   MOZQ_IMAGE            the image under test (required)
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
for c in $P-pg $P-redis $P-app $P-app2; do
    docker container inspect "$c" >/dev/null 2>&1 && { echo "refusing: container $c already exists" >&2; exit 2; }
done
docker network inspect "$NET" >/dev/null 2>&1 && { echo "refusing: network $NET already exists" >&2; exit 2; }
cleanup() { docker rm -f $P-app $P-app2 $P-redis $P-pg >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1; rm -f "$W"/*.env "$W"/key-header; }
trap cleanup EXIT

MOZQ_PASS=0 MOZQ_FAIL=0
: > "$RESULTS/G15.txt"
log() { printf '%s\n' "$*" | tee -a "$RESULTS/G15.txt"; }
section() { log ""; log "## $*"; }
pass() { MOZQ_PASS=$((MOZQ_PASS + 1)); log "PASS  $*"; }
fail() { MOZQ_FAIL=$((MOZQ_FAIL + 1)); log "FAIL  $*"; }
expect() { if [ "$2" = "$3" ]; then pass "$1 ($2)"; else fail "$1: got '$2', expected '$3'"; fi; }
expect_cmd() { local d=$1 want=$2; shift 2; "$@" >> "$W/commands.log" 2>&1; local got=$?; expect "$d: exit" "$got" "$want"; }

app() { docker exec -u www-data $P-app "$@"; }
app2() { docker exec -u www-data $P-app2 "$@"; }
sql() { docker exec $P-pg psql -U mozia -d "$1" -qAtc "$2"; }
# HOME=/tmp: PsySH keeps its config under HOME, and www-data's may not exist in the image.
tinker() { docker exec -u www-data -e HOME=/tmp $P-app php artisan tinker --execute "$1" 2>> "$W/commands.log" | tail -1; }
logged() { app sh -c 'f=storage/logs/laravel.log; if [ -f "$f" ]; then grep -c -F -- "$1" "$f" || true; else echo 0; fi' sh "$1"; }
# "<user> <command line>" for every process in a container
procs() { docker exec "$1" sh -c 'for p in /proc/[0-9]*; do c=$(tr "\0" " " < "$p/cmdline" 2>/dev/null); [ -n "$c" ] && echo "$(stat -c %U "$p") $c"; done'; }
users_of() { printf '%s\n' "$1" | grep -F -- "$2" | awk '{print $1}' | sort -u | tr '\n' ' ' | sed 's/ $//'; }
wait_for() { for _ in $(seq 1 "$1"); do [ "$(eval "$2")" = "$3" ] && return 0; sleep 1; done; return 1; }

section "0. Containers"
PW=$(openssl rand -hex 16)
printf 'POSTGRES_DB=mozq_app\nPOSTGRES_USER=mozia\nPOSTGRES_PASSWORD=%s\n' "$PW" > "$W/pg.env"
cat > "$W/app.env" <<EOF
APP_NAME=Mozia
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=$BASE
DB_CONNECTION=pgsql
DB_HOST=$P-pg
DB_PORT=5432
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
docker run -d --name $P-pg --network "$NET" --tmpfs /var/lib/postgresql/data:rw,size=1g --env-file "$W/pg.env" postgres:16-alpine >/dev/null
docker run -d --name $P-redis --network "$NET" redis:7-alpine >/dev/null
wait_for 60 "docker exec $P-pg pg_isready -U mozia -d mozq_app >/dev/null 2>&1 && echo up" up || { fail "PostgreSQL did not start"; }
docker run -d --name $P-app --network "$NET" -p 127.0.0.1:$PORT:80 --env-file "$W/app.env" "$IMAGE" >/dev/null
wait_for 90 "curl -s -o /dev/null -w '%{http_code}' $BASE/up" 200 || fail "$BASE/up did not answer 200"
log "image $IMAGE; PostgreSQL $(sql mozq_app 'show server_version'); PHP $(app php -r 'echo PHP_VERSION;'); pg_dump in the image: $(app pg_dump --version | grep -Eo '[0-9]+\.[0-9]+' | head -1)"
log "log file before any request: $(app sh -c 'ls -l storage/logs/laravel.log 2>/dev/null || echo absent')"
expect_cmd "migrate as www-data" 0 app php artisan migrate --force

section "1. Processes"
ps1=$(procs $P-app)
expect "queue worker (default) user" "$(users_of "$ps1" 'artisan queue:work --queue=default')" "www-data"
expect "queue worker (realtime) user" "$(users_of "$ps1" 'artisan queue:work --queue=realtime')" "www-data"
expect "scheduler user" "$(users_of "$ps1" 'schedule:run')" "www-data"
expect "php-fpm pool workers user" "$(users_of "$ps1" 'php-fpm: pool')" "www-data"
expect "artisan processes running as root" "$(printf '%s\n' "$ps1" | awk '$1 == "root"' | grep -c artisan)" "0"

section "2. One log, written first by a worker"
sql mozq_app "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-g15.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('G15','g15',1,now(),now()); insert into collections(app_id,name,created_at,updated_at) values(1,'blocked',now(),now()),(1,'posts',now(),now());" >/dev/null
# Another partition already covers collection 1, so the worker's CREATE fails and it logs.
sql mozq_app "create table mozq_overlap_1 partition of records for values in (1)" >/dev/null
expect "no log file before the worker's line" "$(app sh -c 'test -e storage/logs/laravel.log && echo present || echo absent')" "absent"
tinker 'event(new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(1))); echo "queued";' >/dev/null
wait_for 60 "logged 'Failed to create partition records_collection_1' | awk '{print (\$1 > 0) ? \"yes\" : \"no\"}'" yes || true
expect "the worker logged the failed partition" "$(logged 'Failed to create partition records_collection_1' | awk '{print ($1 > 0) ? "yes" : "no"}')" "yes"
expect "laravel.log owner" "$(app stat -c '%U:%G' storage/logs/laravel.log 2>/dev/null)" "www-data:www-data"
RAW=$(tinker 'echo \Modules\Apps\app\Models\AppKey::issue(\Modules\Apps\app\Models\App::findOrFail(1), \App\Enums\AppKeyType::MasterKey)->rawKey;')
printf 'X-Mozia-App-Key: %s\n' "$RAW" > "$W/key-header"; chmod 600 "$W/key-header"; unset RAW
code=$(curl -s -o "$W/subscribe.json" -w '%{http_code}' -X POST -H @"$W/key-header" -H 'Content-Type: application/json' -H 'Accept: application/json' --data '{"collection":"posts"}' "$BASE/api/apps/1/realtime/subscribe")
expect "web request that logs, after the worker created the file: status" "$code" "503"
expect "its designed error code" "$(grep -o '"code":"[A-Z_]*"' "$W/subscribe.json" | head -1)" '"code":"REALTIME_UNAVAILABLE"'
expect "its line is in the same laravel.log" "$(logged 'Realtime subscription refused: no transport')" "1"
expect "files under storage/ and bootstrap/cache owned by root" "$(docker exec $P-app find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"

section "3. Partitions through the worker"
tinker 'event(new \App\Events\CollectionCreated(\Modules\Apps\app\Models\App::findOrFail(1), \Modules\Collections\app\Models\Collection::findOrFail(2))); echo "queued";' >/dev/null
wait_for 60 "sql mozq_app \"select count(*) from pg_class where relname = 'records_collection_2'\"" 1 || true
expect "records_collection_2 created by the worker" "$(sql mozq_app "select count(*) from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'records'::regclass and c.relname = 'records_collection_2'")" "1"
sql mozq_app "insert into records(app_id,collection_id,data,created_at,updated_at) select 1,2,jsonb_build_object('n',g),now(),now() from generate_series(1,25) g" >/dev/null
expect "collection 2 records in its partition" "$(sql mozq_app 'select count(*) from records_collection_2')" "25"

section "4. Backup and restore inside the image"
app php artisan down >/dev/null 2>&1
expect_cmd "mozia:backup as www-data (maintenance mode)" 0 app php artisan mozia:backup /tmp/mozq-backup
app php artisan up >/dev/null 2>&1
B=$(app sh -c 'ls -d /tmp/mozq-backup/mozia-backup-* | head -1')
expect_cmd "mozia:backup-verify" 0 app php artisan mozia:backup-verify "$B"
sql mozq_app "create database mozq_restore" >/dev/null
docker run -d --name $P-app2 --network "$NET" --env-file "$W/app2.env" "$IMAGE" >/dev/null
wait_for 60 "docker exec $P-app2 sh -c 'wget -q -O /dev/null http://127.0.0.1/up && echo up'" up || true
app tar -C /tmp -cf - mozq-backup | docker exec -i -u www-data $P-app2 tar -C /tmp -xf -
expect_cmd "mozia:restore as www-data into an empty database" 0 app2 php artisan mozia:restore "$B" --yes
for t in users apps app_keys collections records records_collection_2 records_default; do
    expect "$t rows match" "$(sql mozq_restore "select count(*) from $t" 2>/dev/null)" "$(sql mozq_app "select count(*) from $t")"
done
expect "partitions of records match" "$(sql mozq_restore "select count(*) from pg_inherits where inhparent = 'records'::regclass")" "$(sql mozq_app "select count(*) from pg_inherits where inhparent = 'records'::regclass")"
expect "files under storage/ and bootstrap/cache owned by root, restore target" "$(docker exec $P-app2 find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"
expect "files under storage/ and bootstrap/cache owned by root, source" "$(docker exec $P-app find /var/www/html/storage /var/www/html/bootstrap/cache -user root | wc -l | tr -d ' ')" "0"

log ""
log "environment: image $IMAGE, commit $(git -C "$REPO" rev-parse HEAD 2>/dev/null || echo "${CIRCLE_SHA1:-unknown}")"
if [ "$MOZQ_FAIL" = 0 ] && [ "$MOZQ_PASS" -gt 0 ]; then log "GATE G15: PASS (${MOZQ_PASS} checks)"; exit 0; fi
log "GATE G15: FAIL (${MOZQ_FAIL} of $((MOZQ_PASS + MOZQ_FAIL)) checks failed)"; exit 1
