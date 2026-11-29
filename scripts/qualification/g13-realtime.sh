#!/usr/bin/env bash
#
# G13 -- realtime (Beta: best effort, at most once) with two live clients (REL-09/09B).
#
#   A. Reverb running: two clients, authorized and unauthorized subscriptions, record ACL,
#      field hiding, revocation between deliveries (g13-realtime-acceptance.cjs).
#   B. No transport (BROADCAST_CONNECTION=log): subscribe answers 503, writes succeed,
#      nothing is queued for realtime.
#   C. Transport configured, Reverb down: writes succeed, the realtime jobs drop the event
#      and log, nothing reaches failed_jobs.
#   D. The realtime queue itself refuses jobs: writes still succeed, a warning is logged.
#
# Rolled-back writes and the single queue hop are pinned by RealtimeQueueSafetyTest in the
# backend suite (G4), not re-run here.
#
# MOZQ_DB_ENGINE=pgsql (default) | mysql | mariadb selects the database (see lib.sh).

MOZQ_GATE=G13 MOZQ_ENGINES="pgsql mysql mariadb"
source "$(dirname "$0")/lib.sh"

DB=mozq_rt HTTP=${MOZQ_HTTP_PORT:-18768} WS=${MOZQ_WS_PORT:-18081}
BASE=http://127.0.0.1:$HTTP
[ -d "$REPO/node_modules/pusher-js" ] || { echo "pusher-js missing: run npm ci first" >&2; exit 2; }
newdb $DB; newstorage "$W/st"; newkey "$W/key"
export MOZQ_HTTP_PORT=$HTTP QUEUE_CONNECTION=database
RT_ENV=(REVERB_APP_ID=mozq REVERB_APP_KEY=mozqkey "REVERB_APP_SECRET=$(php -r 'echo bin2hex(random_bytes(24));')" REVERB_HOST=127.0.0.1
    REVERB_PORT=$WS REVERB_SCHEME=http REVERB_SERVER_HOST=127.0.0.1 REVERB_SERVER_PORT=$WS REVERB_SCALING_ENABLED=false
    REDIS_HOST=127.0.0.1 REDIS_PORT=${MOZQ_DEAD_REDIS_PORT:-6390})
run() { env_run $DB "$W/st" "$W/key" env "${RT_ENV[@]}" "$@"; }
stop_serve() { stop_serve_port $HTTP; }
stop_worker() { pkill -f "queue:work database --name=mozq-g13" 2>/dev/null; sleep 1; }
stop_all() { stop_serve; stop_worker; pkill -f "reverb:start --host=127.0.0.1 --port=$WS" 2>/dev/null; }
trap 'stop_all; dropdbs $DB; rm -rf "$W"/st "$W"/fixture.json "$W"/last.json "$W"/key "$W"/revoke.php' EXIT
serve() { stop_serve; (run "$@" php artisan serve --host=127.0.0.1 --port=$HTTP --no-reload >> "$W/serve.log" 2>&1 &); wait_http "$BASE/up"; }
worker() { stop_worker; (run "$@" php artisan queue:work database --name=mozq-g13 --queue=realtime --sleep=1 --tries=1 >> "$W/worker.log" 2>&1 &); }
rt_jobs() { dbq $DB "select count(*) from jobs where queue='realtime'"; }
rt_state() { run "$@" php artisan mozia:deployment-check --json 2>/dev/null | php -r '$c=json_decode(stream_get_contents(STDIN),true); echo array_column($c,"state","capability")["realtime"]??"?";'; }
logcount() { cat "$W"/st/logs/*.log 2>/dev/null | grep -c "$1"; }
port_free $HTTP; port_free $WS
touch "$W/t0"

log "laravel/reverb $(cd "$REPO" && php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("laravel/reverb");'), pusher-js $(node -p "require('$REPO/node_modules/pusher-js/package.json').version"), node $(node -v)"
expect_cmd "migrate" 0 run php artisan migrate --force
expect "fixture" "$(run env FIXTURE_OUT="$W/fixture.json" php artisan tinker --execute "require '$QDIR/fixtures/realtime.php';" 2>&1 | tail -1)" "fixture ok"
F=$W/fixture.json; APP=$(json_get "$F" app_id); NOTES=$(json_get "$F" notes); MK=$(json_get "$F" master_key); BOB=$(json_get "$F" tokens bob)

section "A. Reverb running, two clients"
(run BROADCAST_CONNECTION=reverb php artisan reverb:start --host=127.0.0.1 --port=$WS >> "$W/reverb.log" 2>&1 &)
wait_port $WS
serve BROADCAST_CONNECTION=reverb; worker BROADCAST_CONNECTION=reverb
expect "deployment-check realtime" "$(rt_state BROADCAST_CONNECTION=reverb)" "OK"
ANN_HASH=$(cd "$REPO" && php -r 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo Modules\Apps\app\Models\AppSession::hashToken($argv[1]);' "$(json_get "$F" tokens ann)")
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
BASE=$BASE WS_PORT=$WS REVERB_KEY=mozqkey PUSHER_JS="$REPO/node_modules/pusher-js" EVENTS_OUT="$W/events.json" \
    REVOKE_CMD="$PGB/psql -d $DB -qAtc \"delete from app_sessions where token_hash='$ANN_HASH'\"" \
    node "$QDIR/g13-realtime-acceptance.cjs" "$F" | tee -a "$RESULTS/G13.txt"
else
# The revocation, through PDO with the gate's connection settings (exported by lib.sh); the
# DSN and the token hash reach it through the environment, so nothing is quoted into a shell.
cat > "$W/revoke.php" <<'PHP'
<?php
$pdo = new PDO(getenv('MOZQ_REVOKE_DSN'), getenv('MOZQ_DB_USER'), getenv('MOZQ_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->prepare('delete from app_sessions where token_hash = ?')->execute([getenv('MOZQ_REVOKE_HASH')]);
PHP
BASE=$BASE WS_PORT=$WS REVERB_KEY=mozqkey PUSHER_JS="$REPO/node_modules/pusher-js" EVENTS_OUT="$W/events.json" \
    MOZQ_REVOKE_DSN="$(pdo_dsn $DB)" MOZQ_REVOKE_HASH="$ANN_HASH" REVOKE_CMD="php \"$W/revoke.php\"" \
    node "$QDIR/g13-realtime-acceptance.cjs" "$F" | tee -a "$RESULTS/G13.txt"
fi
expect "two-client acceptance (19 checks) exit" "${PIPESTATUS[0]}" "0"
for _ in $(seq 1 30); do [ "$(rt_jobs)" = 0 ] && break; sleep 1; done
expect "realtime queue drained" "$(rt_jobs)" "0"
expect "failed_jobs" "$(dbq $DB 'select count(*) from failed_jobs')" "0"

code() { curl -s -o "$W/last.json" -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' "$@"; }
crud() {
    local c u d id
    c=$(code -X POST -H "X-Mozia-App-Key: $MK" -d "{\"data\":{\"label\":\"$1\"}}" "$BASE/api/apps/$APP/collections/$NOTES/records")
    id=$(json_get "$W/last.json" data id)
    u=$(code -X PATCH -H "X-Mozia-App-Key: $MK" -d "{\"data\":{\"label\":\"$1-u\"}}" "$BASE/api/apps/$APP/collections/$NOTES/records/$id")
    d=$(code -X DELETE -H "X-Mozia-App-Key: $MK" "$BASE/api/apps/$APP/collections/$NOTES/records/$id")
    echo "$c $u $d"
}

section "B. No transport (BROADCAST_CONNECTION=log)"
stop_worker; serve BROADCAST_CONNECTION=log
expect "subscribe answers" "$(code -X POST -H "X-Mozia-Session-Token: $BOB" -H 'X-Connection-Id: b1' -d '{"collection":"notes"}' "$BASE/api/apps/$APP/realtime/subscribe") $(json_get "$W/last.json" code)" "503 REALTIME_UNAVAILABLE"
expect "create/update/delete" "$(crud no-transport)" "201 200 200"
expect "realtime jobs queued" "$(rt_jobs)" "0"
expect "deployment-check realtime" "$(rt_state BROADCAST_CONNECTION=log)" "UNAVAILABLE"

section "C. Transport configured, Reverb down"
pkill -f "reverb:start --host=127.0.0.1 --port=$WS"; sleep 1
serve BROADCAST_CONNECTION=reverb; worker BROADCAST_CONNECTION=reverb
expect "subscribe still answers" "$(code -X POST -H "X-Mozia-Session-Token: $BOB" -H 'X-Connection-Id: b2' -d '{"collection":"notes"}' "$BASE/api/apps/$APP/realtime/subscribe")" "201"
w0=$(logcount 'Realtime transport unreachable')
expect "create/update/delete" "$(crud reverb-down)" "201 200 200"
for _ in $(seq 1 45); do [ "$(rt_jobs)" = 0 ] && break; sleep 1; done
expect "realtime queue drained" "$(rt_jobs)" "0"
expect "failed_jobs" "$(dbq $DB 'select count(*) from failed_jobs')" "0"
expect "'transport unreachable' logged" "$([ "$(logcount 'Realtime transport unreachable')" -gt "$w0" ] && echo yes)" "yes"

section "D. Realtime queue refuses the job (Redis unreachable)"
stop_worker; serve BROADCAST_CONNECTION=reverb REALTIME_QUEUE_CONNECTION=redis
n0=$(logcount 'Realtime event not queued')
expect "create/update/delete" "$(crud queue-down)" "201 200 200"
expect "'event not queued' warnings, one per write" "$(( $(logcount 'Realtime event not queued') - n0 ))" "3"
expect "failed_jobs" "$(dbq $DB 'select count(*) from failed_jobs')" "0"

section "Isolation"
expect "files written under the repository's storage/" "$(find "$REPO/storage" -type f -newer "$W/t0" ! -name laravel.log 2>/dev/null | wc -l | tr -d ' ')" "0"

finish
