#!/usr/bin/env bash
#
# G7m -- the MySQL/MariaDB counterpart of G7: the P8 composite collection key migration
# (Stage 2 DB-10, 2026_12_01_000001), rehearsed on disposable databases.
#
#   1. Migrate, roll back the P8 migration and every later one: the schema before it, where
#      records keep only the single-column foreign keys.
#   2. Synthetic data: 2 apps, 3 collections, MOZQ_FK_RECORDS records (default 100,000).
#   3. Upgrade (timed): the composite key records_collection_id_app_id_foreign is present;
#      a record naming another app's collection is refused (the single-column keys alone
#      allowed it); deleting a collection removes its records and keeps version history.
#   4. A second database with cross-app records the old schema allowed: the upgrade refuses,
#      names P8, changes nothing, and mozia:records-orphans lists the rows.
#
# MySQL-family DDL commits as it goes, so the migration checks before each step; a refusal
# leaves the schema as it was. The timing is the lock time on THIS machine only.

MOZQ_GATE=G7m MOZQ_ENGINES="mysql mariadb"
source "$(dirname "$0")/lib.sh"

ROWS=${MOZQ_FK_RECORDS:-100000}
case "$ROWS" in '' | *[!0-9]*) echo "MOZQ_FK_RECORDS must be a number" >&2; exit 2 ;; esac
DB=mozq_fk DB2=mozq_fk2 KEY=records_collection_id_app_id_foreign
P8=2026_12_01_000001_mysql_family_records_composite_foreign_key
trap 'dropdbs $DB $DB2; rm -rf "$W"/st "$W"/st2' EXIT
newkey "$W/key"; newdb $DB; newstorage "$W/st"
composite() { myq "$1" "select count(*) from information_schema.table_constraints where constraint_schema = database() and table_name = 'records' and constraint_type = 'FOREIGN KEY' and constraint_name = '$KEY'"; }
fk_refused() { myq "$1" "$2" 2>&1 | grep -c 'foreign key constraint fails'; }
# Refused by the named constraint: MySQL and MariaDB print "CONSTRAINT `<name>` FOREIGN KEY".
fk_refused_by() { myq "$1" "$2" 2>&1 | grep -cF "CONSTRAINT \`$3\`"; }
# pre_p8 <db> <storage>: migrate, then roll back P8 and every migration after it
pre_p8() {
    env_run "$1" "$2" "$W/key" php artisan migrate --force >/dev/null 2>&1
    local steps; steps=$(myq "$1" "select count(*) from migrations where migration >= '$P8'")
    env_run "$1" "$2" "$W/key" php artisan migrate:rollback --step="$steps" --force 2>&1 | grep -o "$P8" | head -1
}
fixture() {
    myq "$1" "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-fk.test','x',now(),now());
insert into apps(name,slug,owner_id,created_at,updated_at) values('A','fk-a',1,now(),now()),('B','fk-b',1,now(),now());
insert into collections(app_id,name,created_at,updated_at) values(1,'big',now(),now()),(1,'doomed',now(),now()),(2,'theirs',now(),now());" >/dev/null
}

section "1. Schema before P8"
expect "rolled back the P8 migration" "$(pre_p8 $DB "$W/st")" "$P8"
expect "composite key before the upgrade" "$(composite $DB)" "0"

section "2. Synthetic data"
fixture $DB
myq $DB "insert into records(app_id,collection_id,data,created_at,updated_at) select 1,1,json_object('n',g.n,'pad',repeat('x',300)),now(),now() from $(numbers_sql "$ROWS");
insert into records(app_id,collection_id,data,created_at,updated_at) select 1,2,json_object('n',g.n),now(),now() from $(numbers_sql 5);
insert into records(app_id,collection_id,data,created_at,updated_at) select 2,3,json_object('n',g.n),now(),now() from $(numbers_sql 5);
insert into record_versions(record_id,collection_id,app_id,data,operation,created_at) select id,collection_id,app_id,data,'created',now() from records where collection_id in (2,3);" >/dev/null
TOTAL=$((ROWS + 10))
expect "records loaded" "$(myq $DB 'select count(*) from records')" "$TOTAL"
log "records size: $(myq $DB "select concat(round((data_length + index_length) / 1048576, 1), ' MiB') from information_schema.tables where table_schema = database() and table_name = 'records'")"

section "3. Upgrade"
t0=$(now)
env_run $DB "$W/st" "$W/key" php artisan migrate --force > "$W/upgrade.log" 2>&1; rc=$?
t1=$(now)
expect "upgrade migrate exit" "$rc" "0"
log "upgrade wall time: $(php -r "echo round($t1-$t0,2);") s for ${TOTAL} records (this runner; InnoDB copies the table to add a key; not a production estimate)"
expect "composite key after the upgrade" "$(composite $DB)" "1"
expect "cross-app insert (app 1 into app 2's collection) refused by $KEY" "$(fk_refused_by $DB "insert into records(app_id,collection_id,data,created_at,updated_at) values(1,3,'{}',now(),now())" "$KEY")" "1"
expect "missing-collection insert refused" "$(fk_refused $DB "insert into records(app_id,collection_id,data,created_at,updated_at) values(1,999,'{}',now(),now())")" "1"
env_run $DB "$W/st" "$W/key" php artisan tinker --execute 'app(\Modules\Collections\app\Services\CollectionService::class)->delete(\Modules\Collections\app\Models\Collection::query()->where("name","doomed")->firstOrFail());' >/dev/null 2>&1
expect "records of the deleted collection" "$(myq $DB 'select count(*) from records where collection_id=2')" "0"
expect "other records untouched" "$(myq $DB 'select count(*) from records')" "$((TOTAL - 5))"
expect "version history of the deleted collection kept" "$(myq $DB 'select count(*) from record_versions where collection_id=2')" "5"

section "4. Rows the old schema allowed: the upgrade refuses and changes nothing"
newdb $DB2; newstorage "$W/st2"
expect "rolled back the P8 migration (second database)" "$(pre_p8 $DB2 "$W/st2")" "$P8"
fixture $DB2
# Collection 2 belongs to app 1; these five records claim app 2. Only the composite key
# forbids that.
myq $DB2 "insert into records(app_id,collection_id,data,created_at,updated_at) select 2,2,json_object('n',g.n),now(),now() from $(numbers_sql 5);
insert into records(app_id,collection_id,data,created_at,updated_at) select 1,1,json_object('n',g.n),now(),now() from $(numbers_sql 20);" >/dev/null
expect "cross-app records planted" "$(myq $DB2 'select count(*) from records r where not exists (select 1 from collections c where c.id = r.collection_id and c.app_id = r.app_id)')" "5"
digest_records() { myq "$1" "select count(*) from records"; myq "$1" "checksum table records" | cut -d'|' -f2; }
before=$(digest_records $DB2 | tr '\n' ' ')
out=$(env_run $DB2 "$W/st2" "$W/key" php artisan migrate --force 2>&1); rc=$?
expect "upgrade refused over cross-app records: exit non-zero" "$([ "$rc" != 0 ] && echo nonzero || echo 0)" "nonzero"
expect "refusal names P8" "$(echo "$out" | grep -q 'P8: refusing' && echo yes)" "yes"
expect "records unchanged by the refused upgrade" "$(digest_records $DB2 | tr '\n' ' ')" "$before"
expect "no composite key added" "$(composite $DB2)" "0"
# The migration refuses before its first DDL: no unique key on collections, and not recorded.
expect "no unique key (id, app_id) on collections" "$(myq $DB2 "select count(*) from information_schema.statistics where table_schema = database() and table_name = 'collections' and index_name = 'collections_id_app_id_unique'")" "0"
expect "the P8 migration is not recorded as run" "$(myq $DB2 "select count(*) from migrations where migration = '$P8'")" "0"
expect "mozia:records-orphans reports them" "$(env_run $DB2 "$W/st2" "$W/key" php artisan mozia:records-orphans 2>&1 | grep -cE '^5 record\(s\) whose')" "1"

finish
