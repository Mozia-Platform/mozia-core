#!/usr/bin/env bash
#
# G7 -- REL-07A foreign-key upgrade, rehearsed on disposable databases (REL-08 Phase 5).
#
#   1. Migrate, roll back REL-07A and every later migration: the pre-upgrade schema.
#   2. Synthetic data: 2 apps, 3 collections, MOZQ_FK_RECORDS records (default 600,000).
#   3. Backup, then upgrade (timed): 3 foreign keys, cross-app and missing-collection
#      inserts refused, collection deletion removes its records and keeps version history.
#   4. Restore the pre-upgrade backup elsewhere, plant orphans the old schema allowed, and
#      show the upgrade refuses and changes nothing.
#
# The timing is the lock time on THIS machine; it says nothing about production hardware.

MOZQ_GATE=G7 MOZQ_ENGINES=pgsql
source "$(dirname "$0")/lib.sh"

ROWS=${MOZQ_FK_RECORDS:-600000}
case "$ROWS" in '' | *[!0-9]*) echo "MOZQ_FK_RECORDS must be a number" >&2; exit 2 ;; esac
DB=mozq_fk DB2=mozq_fk2
trap 'dropdbs $DB $DB2; rm -rf "$W"/st "$W"/st2 "$W"/bk' EXIT
newkey "$W/key"; newdb $DB; newstorage "$W/st"
fks() { psqlq "$1" "select count(*) from pg_constraint where conrelid='records'::regclass and contype='f'"; }
fk_err() { psqlq $DB "$1" 2>&1 | grep -o 'violates foreign key constraint "[a-z_]*"' | head -1; }

section "1. Pre-REL-07A schema"
env_run $DB "$W/st" "$W/key" php artisan migrate --force >/dev/null 2>&1
# Roll back REL-07A and every migration after it (they all ran in one batch), so the
# schema is the one an installation had before REL-07A, whatever later releases added.
REL07A=2026_11_09_000001_restore_records_foreign_keys_after_partitioning
steps=$(psqlq $DB "select count(*) from migrations where migration >= '$REL07A'")
rolled=$(env_run $DB "$W/st" "$W/key" php artisan migrate:rollback --step="$steps" --force 2>&1 | grep -o '2026_11_09_000001[a-z_]*' | head -1)
expect "rolled back the REL-07A migration" "$rolled" "2026_11_09_000001_restore_records_foreign_keys_after_partitioning"
expect "records foreign keys before the upgrade" "$(fks $DB)" "0"

section "2. Synthetic data"
psqlq $DB "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-fk.test','x',now(),now());
insert into apps(name,slug,owner_id,created_at,updated_at) values('A','fk-a',1,now(),now()),('B','fk-b',1,now(),now());
insert into collections(app_id,name,created_at,updated_at) values(1,'big',now(),now()),(1,'doomed',now(),now()),(2,'theirs',now(),now());
insert into records(app_id,collection_id,data,created_at,updated_at) select 1,1,jsonb_build_object('n',g,'pad',repeat('x',300)),now(),now() from generate_series(1,$ROWS) g;
insert into records(app_id,collection_id,data,created_at,updated_at) select 1,2,jsonb_build_object('n',g),now(),now() from generate_series(1,5) g;
insert into records(app_id,collection_id,data,created_at,updated_at) select 2,3,jsonb_build_object('n',g),now(),now() from generate_series(1,5) g;
insert into record_versions(record_id,collection_id,app_id,data,operation,created_at) select id,collection_id,app_id,data,'created',now() from records where collection_id in (2,3);" >/dev/null
TOTAL=$((ROWS + 10))
expect "records loaded" "$(psqlq $DB 'select count(*) from records')" "$TOTAL"
log "records size: $(psqlq $DB "select pg_size_pretty(sum(pg_total_relation_size(inhrelid))) from pg_inherits where inhparent='records'::regclass")"

section "3. Backup before the upgrade, then upgrade"
expect_cmd "mozia:backup --online before the upgrade" 0 env_run $DB "$W/st" "$W/key" php artisan mozia:backup "$W/bk" --online
t0=$(now)
env_run $DB "$W/st" "$W/key" php artisan migrate --force > "$W/upgrade.log" 2>&1; rc=$?
t1=$(now)
expect "upgrade migrate exit" "$rc" "0"
log "upgrade wall time: $(php -r "echo round($t1-$t0,2);") s for ${TOTAL} records (this runner; not a production estimate)"
expect "records foreign keys after the upgrade" "$(fks $DB)" "3"
expect "cross-app insert (app 1 into app 2's collection) refused" "$([ -n "$(fk_err "insert into records(app_id,collection_id,data,created_at,updated_at) values(1,3,'{}',now(),now())")" ] && echo refused)" "refused"
expect "missing-collection insert refused" "$([ -n "$(fk_err "insert into records(app_id,collection_id,data,created_at,updated_at) values(1,999,'{}',now(),now())")" ] && echo refused)" "refused"
env_run $DB "$W/st" "$W/key" php artisan tinker --execute 'app(\Modules\Collections\app\Services\CollectionService::class)->delete(\Modules\Collections\app\Models\Collection::query()->where("name","doomed")->firstOrFail());' >/dev/null 2>&1
expect "records of the deleted collection" "$(psqlq $DB 'select count(*) from records where collection_id=2')" "0"
expect "other records untouched" "$(psqlq $DB 'select count(*) from records')" "$((TOTAL - 5))"
expect "version history of the deleted collection kept" "$(psqlq $DB 'select count(*) from record_versions where collection_id=2')" "5"

section "4. Orphans: the pre-upgrade backup, restored, with rows the old schema allowed"
newdb $DB2; newstorage "$W/st2"
expect_cmd "restore of the pre-upgrade backup" 0 env_run $DB2 "$W/st2" "$W/key" php artisan mozia:restore "$(ls -d "$W"/bk/mozia-backup-*)" --yes
psqlq $DB2 "delete from collections where name='doomed'"
expect "orphaned records planted" "$(psqlq $DB2 'select count(*) from records r where not exists (select 1 from collections c where c.id=r.collection_id and c.app_id=r.app_id)')" "5"
before=$(psqlq $DB2 "select count(*)||' '||md5(string_agg(id::text||collection_id::text, ',' order by id)) from records")
out=$(env_run $DB2 "$W/st2" "$W/key" php artisan migrate --force 2>&1); rc=$?
expect "upgrade refused over orphans: exit non-zero" "$([ "$rc" != 0 ] && echo nonzero || echo 0)" "nonzero"
expect "refusal names REL-07A" "$(echo "$out" | grep -q 'REL-07A: refusing' && echo yes)" "yes"
expect "records unchanged by the refused upgrade" "$(psqlq $DB2 "select count(*)||' '||md5(string_agg(id::text||collection_id::text, ',' order by id)) from records")" "$before"
expect "no foreign keys added" "$(fks $DB2)" "0"
expect "mozia:records-orphans reports them" "$(env_run $DB2 "$W/st2" "$W/key" php artisan mozia:records-orphans 2>&1 | grep -cE '^5 record\(s\) whose')" "1"

finish
