#!/usr/bin/env bash
#
# G11 -- queue workers, scheduler and retention safety, on a disposable database.
#
#   1. Record writes over HTTP with QUEUE_CONNECTION=database and NO worker: every write
#      commits and is readable; the queued side effects wait in `jobs`.
#   2. Two workers drain `jobs`; version history gets one row per write; nothing fails;
#      `queue:restart` stops both workers gracefully.
#   3. Scheduler: nothing scheduled by default; the retention tasks only appear with
#      MOZIA_RETENTION_SCHEDULE=true; `schedule:run` succeeds.
#   4. Retention: no policy deletes nothing; a dry run with a policy reports and deletes
#      nothing; a real run deletes only the expired operational rows and never touches
#      records or version history.
#
# MOZQ_DB_ENGINE=pgsql (default) | mysql | mariadb selects the database (see lib.sh).

MOZQ_GATE=G11 MOZQ_ENGINES="pgsql mysql mariadb"
source "$(dirname "$0")/lib.sh"

DB=mozq_queue PORT=${MOZQ_HTTP_PORT:-18767}; BASE=http://127.0.0.1:$PORT
export MOZQ_HTTP_PORT=$PORT QUEUE_CONNECTION=database BROADCAST_CONNECTION=log
stop() { stop_serve_port $PORT; pkill -f "queue:work database --name=mozq-g11" 2>/dev/null; }
trap 'stop; dropdbs $DB; rm -rf "$W"/st "$W"/fixture.json "$W"/key' EXIT
newdb $DB; newstorage "$W/st"; newkey "$W/key"
run() { env_run $DB "$W/st" "$W/key" "$@"; }
workers() { pgrep -f "queue:work database --name=mozq-g11" | wc -l | tr -d ' '; }
count() { dbq $DB "select count(*) from $1"; }
# The few statements that differ by engine. MariaDB has no ->> operator.
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
    LABEL="data->>'label'" WEEK_AGO="now() - interval '7 days'"
    old_logs() { echo "select $APP,'GET','api/x',200,3,now()-make_interval(days=>g)+interval '12 hours' from generate_series(1,20) g"; }
else
    # Form B (contract 4.12): JSON-function text is utf8mb4_bin, the client session the server
    # default collation, so a comparison with a literal needs the binary form.
    LABEL="CAST(json_unquote(json_extract(data, '\$.label')) AS BINARY)" WEEK_AGO="now() - interval 7 day"
    old_logs() { local g sep="values "; for g in $(seq 1 20); do printf "%s(%s,'GET','api/x',200,3,now() - interval %s day + interval 12 hour)" "$sep" "$APP" "$g"; sep=","; done; }
fi

section "1. Writes commit with no worker running"
expect_cmd "migrate" 0 run php artisan migrate --force
expect "fixture" "$(run env FIXTURE_OUT="$W/fixture.json" php artisan tinker --execute "require '$QDIR/fixtures/realtime.php';" 2>&1 | tail -1)" "fixture ok"
APP=$(json_get "$W/fixture.json" app_id); NOTES=$(json_get "$W/fixture.json" notes); MK=$(json_get "$W/fixture.json" master_key)
port_free $PORT
(run php artisan serve --host=127.0.0.1 --port=$PORT --no-reload > "$W/serve.log" 2>&1 &)
wait_http "$BASE/up"
api() { curl -s -o "$W/last.json" -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-Mozia-App-Key: $MK" "$@"; }
codes="" ids=""
for i in $(seq 1 20); do
    c=$(api -X POST -d "{\"data\":{\"label\":\"q$i\"}}" "$BASE/api/apps/$APP/collections/$NOTES/records"); codes="$codes$c "
    ids="$ids $(json_get "$W/last.json" data id)"
done
for id in $ids; do codes="$codes$(api -X PATCH -d '{"data":{"label":"updated"}}' "$BASE/api/apps/$APP/collections/$NOTES/records/$id") "; done
for id in $(echo $ids | cut -d' ' -f1-5); do codes="$codes$(api -X DELETE "$BASE/api/apps/$APP/collections/$NOTES/records/$id") "; done
expect "45 writes answered 2xx" "$(echo $codes | tr ' ' '\n' | grep -c '^2')" "45"
expect "committed records (15 live, 5 soft-deleted) readable before any worker ran" "$(dbq $DB "select count(*) from records where collection_id=$NOTES and $LABEL='updated' and deleted_at is null")" "15"
pending=$(count jobs)
expect "side effects waiting in jobs" "$([ "$pending" -gt 0 ] && echo yes)" "yes"
log "jobs pending with no worker: $pending; record_versions: $(count record_versions)"

section "2. Two workers drain the queue and stop gracefully"
for _ in 1 2; do (run php artisan queue:work database --name=mozq-g11 --queue=default,realtime --sleep=1 --tries=1 --max-time=300 >> "$W/worker.log" 2>&1 &); done
sleep 2; expect "workers running" "$(workers)" "2"
for _ in $(seq 1 90); do [ "$(count jobs)" = 0 ] && break; sleep 1; done
expect "jobs drained" "$(count jobs)" "0"
expect "version history: one row per write" "$(dbq $DB "select count(*) from record_versions where collection_id=$NOTES")" "45"
expect "failed_jobs" "$(count failed_jobs)" "0"
run php artisan queue:restart >/dev/null 2>&1
for _ in $(seq 1 30); do [ "$(workers)" = 0 ] && break; sleep 1; done
expect "workers stopped after queue:restart" "$(workers)" "0"
stop

section "3. Scheduler"
expect "schedule:list by default" "$(run php artisan schedule:list 2>&1 | grep -c 'mozia:prune\|auth:clear-resets\|queue:prune-failed\|sanctum:prune-expired')" "0"
expect "schedule:list with MOZIA_RETENTION_SCHEDULE=true lists mozia:prune and auth:clear-resets" \
    "$(run env MOZIA_RETENTION_SCHEDULE=true php artisan schedule:list 2>&1 | grep -cE 'mozia:prune --force|auth:clear-resets')" "2"
expect_cmd "schedule:run" 0 run php artisan schedule:run

section "4. Retention"
dbq $DB "insert into api_request_logs(app_id,method,endpoint,status_code,duration_ms,created_at) $(old_logs)" >/dev/null
logs0=$(count api_request_logs); rec0=$(count records); ver0=$(count record_versions)
expect "no policy configured: nothing to do" "$(run php artisan mozia:prune --force 2>&1 | grep -c 'Nothing to do: no selected category has a retention policy.')" "1"
expect "no policy: api_request_logs unchanged" "$(count api_request_logs)" "$logs0"
expect "dry run with a 7-day policy says nothing was deleted" "$(run env MOZIA_RETENTION_API_REQUEST_LOGS_DAYS=7 php artisan mozia:prune --dry-run 2>&1 | grep -c 'Dry run: nothing was deleted.')" "1"
expect "dry run: api_request_logs unchanged" "$(count api_request_logs)" "$logs0"
old=$(dbq $DB "select count(*) from api_request_logs where created_at < $WEEK_AGO")
expect_cmd "real run with a 7-day policy" 0 run env MOZIA_RETENTION_API_REQUEST_LOGS_DAYS=7 php artisan mozia:prune --force --category=api_request_logs
expect "only logs older than 7 days deleted" "$(count api_request_logs)" "$((logs0 - old))"
expect "records untouched by pruning" "$(count records)" "$rec0"
expect "version history untouched by pruning" "$(count record_versions)" "$ver0"

finish
