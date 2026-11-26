#!/usr/bin/env bash
#
# G14 -- per-collection partitions of `records`, through the application's PartitionManager,
# on a disposable PostgreSQL 16 database.
#
#   1. Creation: a collection gets records_collection_<id>, its records land there and not in
#      records_default; a second call answers "exists".
#   2. Diagnostics: a collection whose rows already sit in records_default is skipped and
#      logged, rows kept; a failing CREATE (another partition already covers the id) answers
#      "failed" and is logged; mozia:deployment-check counts the collections left without a
#      partition.
#   3. Lock timeout: while another session holds a lock on `records`, creation gives up after
#      lock_timeout with "failed", and a record read queued behind the waiting DDL is held no
#      longer than that. Once the lock is gone, creation succeeds.
#   4. Scan cost: creation beside MOZQ_PART_ROWS rows in records_default (it has to scan them
#      to prove none belongs to the new partition) finishes, and its duration is recorded.

MOZQ_GATE=G14
source "$(dirname "$0")/lib.sh"

DB=mozq_partitions ROWS=${MOZQ_PART_ROWS:-500000}
trap 'psqlq postgres "select pg_terminate_backend(pid) from pg_stat_activity where datname = '"'"'$DB'"'"' and pid <> pg_backend_pid()" >/dev/null 2>&1; dropdbs $DB; rm -rf "$W"/st "$W"/key "$W"/c4.txt' EXIT
newdb $DB; newstorage "$W/st"; newkey "$W/key"
LOGF=$W/st/logs/laravel.log
run() { env_run $DB "$W/st" "$W/key" "$@"; }
# create <collection id>: "<result> <seconds>", timed around the call itself (not PHP's boot)
create() {
    run php artisan tinker --execute "\$s = microtime(true); \$r = app(\App\Support\Database\PartitionManager::class)->createPartition(\Modules\Collections\app\Models\Collection::findOrFail($1)); printf('%s %.2f', \$r, microtime(true) - \$s);" 2>> "$W/commands.log" | tail -1
}
result() { printf '%s' "${1%% *}"; }
seconds() { printf '%s' "${1##* }"; }
attached() { psqlq $DB "select count(*) from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'records'::regclass and c.relname = 'records_collection_$1'"; }
logged() { if [ -f "$LOGF" ]; then grep -c -F -- "$1" "$LOGF" || true; else echo 0; fi; }
insert_records() { psqlq $DB "insert into records(app_id,collection_id,data,created_at,updated_at) select 1,$1,jsonb_build_object('n',g,'pad',repeat('x',200)),now(),now() from generate_series(1,$2) g" >/dev/null; }
partitions_check() {
    run php artisan mozia:deployment-check --json 2>/dev/null | php -r '
        $raw = stream_get_contents(STDIN); $end = strpos($raw, "\n]");
        $checks = json_decode($end === false ? $raw : substr($raw, 0, $end + 2), true) ?: [];
        $p = array_column($checks, null, "capability")["partitions"] ?? null;
        echo $p === null ? "missing" : $p["state"]."|".$p["detail"];'
}

section "1. Creation"
expect_cmd "migrate" 0 run php artisan migrate --force
psqlq $DB "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-part.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('Part','part',1,now(),now()); insert into collections(app_id,name,created_at,updated_at) select 1,'c'||g,now(),now() from generate_series(1,6) g;" >/dev/null
expect "6 collections, no partitions yet" "$(psqlq $DB "select count(*) from collections")/$(psqlq $DB "select count(*) from pg_inherits where inhparent = 'records'::regclass and inhrelid <> 'records_default'::regclass")" "6/0"
r=$(create 1)
expect "collection 1" "$(result "$r")" "created"
expect "records_collection_1 attached to records" "$(attached 1)" "1"
insert_records 1 3
expect "collection 1 records in its partition" "$(psqlq $DB "select count(*) from records_collection_1")" "3"
expect "collection 1 records in records_default" "$(psqlq $DB "select count(*) from records_default where collection_id = 1")" "0"
expect "collection 1 again" "$(result "$(create 1)")" "exists"

section "2. Diagnostics"
insert_records 2 10
expect "collection 2 with rows in records_default" "$(result "$(create 2)")" "skipped"
expect "no partition for collection 2" "$(attached 2)" "0"
expect "collection 2 rows kept" "$(psqlq $DB "select count(*) from records where collection_id = 2")" "10"
expect "skip logged" "$(logged 'already in records_default')" "1"
psqlq $DB "create table mozq_overlap_3 partition of records for values in (3)" >/dev/null
expect "collection 3 when another partition covers its id" "$(result "$(create 3)")" "failed"
expect "failure logged" "$(logged 'Failed to create partition records_collection_3')" "1"
expect "the database is usable after the failure" "$(psqlq $DB "select count(*) from collections")" "6"
psqlq $DB "drop table mozq_overlap_3" >/dev/null
check=$(partitions_check)
expect "deployment-check partitions state" "${check%%|*}" "WARN"
expect "deployment-check counts the 5 collections without a partition" "$(printf '%s' "$check" | grep -c '5 collection(s)')" "1"

section "3. Lock timeout"
("$PGB/psql" -d $DB -qAtc "begin; lock table records in access share mode; select pg_sleep(12); commit;" > /dev/null 2>&1 &)
for _ in $(seq 1 50); do
    [ "$(psqlq $DB "select count(*) from pg_stat_activity where datname = '$DB' and query like '%pg_sleep(12)%' and state = 'active' and pid <> pg_backend_pid()")" = 1 ] && break; sleep 0.1
done
(create 4 > "$W/c4.txt" &)
waiting=0
for _ in $(seq 1 100); do
    waiting=$(psqlq $DB "select count(*) from pg_stat_activity where datname = '$DB' and wait_event_type = 'Lock' and query ilike 'create table%records_collection_4%'")
    [ "$waiting" = 1 ] && break; sleep 0.1
done
expect "the CREATE for collection 4 waits on the lock" "$waiting" "1"
t0=$(now)
"$PGB/psql" -d $DB -qAtc "set statement_timeout = '20s'; select count(*) from records where collection_id = 1" > /dev/null 2>> "$W/commands.log"
held=$(php -r 'printf("%.2f", $argv[2] - $argv[1]);' "$t0" "$(now)")
for _ in $(seq 1 100); do [ -s "$W/c4.txt" ] && break; sleep 0.2; done
r=$(cat "$W/c4.txt" 2>/dev/null)
expect "collection 4 while records is locked" "$(result "$r")" "failed"
expect "lock timeout logged" "$(logged 'lock timeout')" "1"
log "INFO  creation gave up after $(seconds "$r") s (lock_timeout 3s); a record read queued behind it waited ${held} s"
expect "a queued record read waited at most 4 s" "$(php -r 'echo $argv[1] <= 4.0 ? "yes" : "no";' "$held")" "yes"
for _ in $(seq 1 150); do
    [ "$(psqlq $DB "select count(*) from pg_stat_activity where datname = '$DB' and query like '%pg_sleep(12)%' and pid <> pg_backend_pid()")" = 0 ] && break; sleep 0.1
done
expect "collection 4 once the lock is released" "$(result "$(create 4)")" "created"

section "4. Scan cost beside ${ROWS} rows in records_default"
insert_records 6 "$ROWS"
psqlq $DB "analyze records" >/dev/null
r=$(create 5)
expect "collection 5 beside ${ROWS} default rows" "$(result "$r")" "created"
log "INFO  creation beside ${ROWS} rows in records_default took $(seconds "$r") s (statement_timeout 15s); record writes wait for it"
expect "collection 6 rows still in records_default" "$(psqlq $DB "select count(*) from records_default where collection_id = 6")" "$ROWS"

finish
