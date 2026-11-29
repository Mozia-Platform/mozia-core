#!/usr/bin/env bash
#
# G8 -- backup and restore with the engine's client tools (REL-08 Phases 3 and 4, on
# disposable databases): pg_dump/pg_restore from MOZQ_PG_BIN_DIR, mariadb-dump/mariadb from
# MOZQ_MARIADB_BIN_DIR or PATH, Oracle mysqldump/mysql from MOZQ_MYSQL_BIN_DIR or PATH.
#
#   A. Rehearsal: synthetic installation -> backup (maintenance mode) -> manifest and
#      SHA-256 -> mutate the source -> restore into an empty target -> per-table digests,
#      file digests, APP_KEY-encrypted data, HTTP isolation, deployment-check.
#   B. Failure modes: every bad backup, key or target is refused or rolled back, and never
#      reported as success; an interrupted restore leaves nothing and can be re-run.
#
# Backups are written under $MOZQ_WORK only and deleted on exit; never upload them.
#
# MOZQ_DB_ENGINE=pgsql (default) | mysql | mariadb (see lib.sh). On MySQL and MariaDB the
# same rehearsal runs with these differences, each asserted rather than skipped:
#   - backups run in maintenance mode only (mozia:backup refuses --online there);
#   - per-table digests are row counts plus CHECKSUM TABLE;
#   - a restore cannot roll back the dump's DDL, so B2 asserts that an interrupted restore
#     leaves a target mozia:restore refuses, and that a re-run into a recreated empty
#     database restores everything;
#   - the restricted account (B1) lacks privileges on the target database instead of CREATE
#     on schema public.

MOZQ_GATE=G8 MOZQ_ENGINES="pgsql mysql mariadb"
source "$(dirname "$0")/lib.sh"

BIG=${MOZQ_RESTORE_RECORDS:-600000}
case "$BIG" in '' | *[!0-9]*) echo "MOZQ_RESTORE_RECORDS must be a number" >&2; exit 2 ;; esac
if [ "$MOZQ_DB_ENGINE" != pgsql ] && [ "$BIG" -gt 1000000 ]; then echo "MOZQ_RESTORE_RECORDS is at most 1000000 on MySQL and MariaDB" >&2; exit 2; fi
PORT=${MOZQ_HTTP_PORT:-18766}; BASE=http://127.0.0.1:$PORT
SRC=mozq_src DST=mozq_dst FAILDB=mozq_fail BIGDB=mozq_big MISS=mozq_miss MANUAL=mozq_manual
LIMITED_PW=$(php -r 'echo bin2hex(random_bytes(12));')
cleanup() {
    stop_serve_port $PORT
    dropdbs $SRC $DST $FAILDB $BIGDB $MISS $MANUAL
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then psqlq postgres "drop role if exists mozq_limited" >/dev/null 2>&1
    else myq "" "drop user if exists 'mozq_limited'@'%'" >/dev/null 2>&1; fi
    rm -rf "$W"/src "$W"/dst "$W"/bk "$W"/fail "$W"/fixture.json "$W"/key-* "$W"/client.cnf
}
trap cleanup EXIT

newdb $SRC; newdb $DST; newstorage "$W/src"; newstorage "$W/dst"; rm -rf "$W/bk"; mkdir -p "$W/bk"; chmod 700 "$W/bk"
newkey "$W/key-src"; newkey "$W/key-other"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
log "pg_dump $("$PGB/pg_dump" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), pg_restore $("$PGB/pg_restore" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), server $(psqlq postgres 'show server_version')"
LABEL="data->>'label'"
else
# The gate's own client, for the preflight (A0) and the manual restore in B3: the engine's
# client, with the admin account in an option file (0600), never on a command line.
# Restore-client hardening per engine: the client runs no client command from its input
# (QA2-DB12-14). Must equal MySqlDumpTool::RESTORE_SAFETY and MariaDbDumpTool::RESTORE_SAFETY;
# SqlDialectBackupToolsTest checks these two lines.
RESTORE_SAFETY_MYSQL="--binary-mode --system-command=OFF"
RESTORE_SAFETY_MARIADB="--binary-mode --sandbox"
case "$MOZQ_DB_ENGINE" in
    mysql) CLIENT="${MOZQ_MYSQL_BIN_DIR:+$MOZQ_MYSQL_BIN_DIR/}mysql" TLS="" SAFETY=$RESTORE_SAFETY_MYSQL ;;
    mariadb) CLIENT="${MOZQ_MARIADB_BIN_DIR:+$MOZQ_MARIADB_BIN_DIR/}mariadb" TLS="skip-ssl" SAFETY=$RESTORE_SAFETY_MARIADB ;;
esac
case "$DBADMINPASS" in *[\"\\]*) echo "refusing: a MOZQ_DB_PASSWORD with \" or \\ cannot be written to an option file" >&2; exit 2 ;; esac
( umask 077; printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\n%s\n' "$DBHOST" "$DBPORT" "$DBADMIN" "$DBADMINPASS" "$TLS" > "$W/client.cnf" )
log "${DB_LABEL} server $(server_version); gate client $("$CLIENT" --version 2>&1 | head -1); mozia:backup chooses its own client (recorded in the manifest)"
# Form B (contract 4.12): JSON-function text is utf8mb4_bin, the client session the server
# default collation, so a comparison with a literal needs the binary form.
LABEL="CAST(json_unquote(json_extract(data, '\$.label')) AS BINARY)"
# shellcheck disable=SC2086 # the flag list splits into its words
hardened() { "$CLIENT" --defaults-extra-file="$W/client.cnf" $SAFETY --default-character-set=utf8mb4 --batch --skip-column-names "$@" $SRC; }
section "A0. Restore client hardening (${DB_LABEL})"
# The client mozia:restore runs, with its hardening flags, must run SQL, and must not act on a
# client command in its input: a \u to another database is sent to the server as text
# (refused there, and --force goes on), so the current database stays.
expect "the restore client accepts its hardening flags (SELECT 1)" "$(printf 'SELECT 1;\n' | hardened 2>> "$W/commands.log")" "1"
expect "a \\u in the input does not switch the database" "$(printf '\\u %s\n;\nSELECT DATABASE();\n' "$DST" | hardened --force 2>> "$W/commands.log" | tail -1)" "$SRC"
fi
fk_count() {
    if [ "$MOZQ_DB_ENGINE" = pgsql ]; then psqlq "$1" "select count(*) from pg_constraint where conrelid='records'::regclass and contype='f'"
    else myq "$1" "select count(*) from information_schema.table_constraints where constraint_schema = database() and table_name = 'records' and constraint_type = 'FOREIGN KEY'"; fi
}

# ===== A. Rehearsal =====================================================================

section "A1. Source installation: migrate, first administrator, synthetic fixture"
expect_cmd "migrate" 0 env_run $SRC "$W/src" "$W/key-src" php artisan migrate --force
printf '%s\n' 'Synthetic-Admin-Pass-2026!' | env_run $SRC "$W/src" "$W/key-src" php artisan mozia:bootstrap-admin --name=Admin --email=admin@mozq-rehearsal.test --password-stdin >> "$W/commands.log" 2>&1
expect "bootstrap-admin exit" "$?" "0"
expect "fixture" "$(env_run $SRC "$W/src" "$W/key-src" env FIXTURE_OUT="$W/fixture.json" php artisan tinker --execute "require '$QDIR/fixtures/rehearsal.php';" 2>&1 | tail -1)" "fixture ok"

section "A2. Backup"
expect_cmd "backup outside maintenance mode refused" 1 env_run $SRC "$W/src" "$W/key-src" php artisan mozia:backup "$W/bk"
env_run $SRC "$W/src" "$W/key-src" php artisan down >/dev/null
digest $SRC > "$W/digest-at-backup.txt"; files_digest "$W/src" > "$W/files-at-backup.txt"
expect_cmd "backup in maintenance mode" 0 env_run $SRC "$W/src" "$W/key-src" php artisan mozia:backup "$W/bk"
env_run $SRC "$W/src" "$W/key-src" php artisan up >/dev/null
B=$(ls -d "$W"/bk/mozia-backup-* | head -1)
log "backup artifacts: $(cd "$B" && ls | tr '\n' ' ')"
expect "manifest present" "$([ -s "$B/manifest.json" ] && echo yes)" "yes"
expect "SHA256SUMS verifies" "$(cd "$B" && (sha256sum -c SHA256SUMS 2>/dev/null || shasum -a 256 -c SHA256SUMS) >/dev/null && echo ok)" "ok"
expect "no APP_KEY, DB password or plugin secret in manifest/SHA256SUMS" "$(grep -a -c -E "$(cut -c8-30 "$W/key-src")|${DBADMINPASS}|plugin-secret" "$B/manifest.json" "$B/SHA256SUMS" | awk -F: '{s+=$NF} END{print s+0}')" "0"
expect "APP_KEY fingerprint recorded, not the key" "$(json_get "$B/manifest.json" app_key fingerprint | grep -Eq '^sha256:[0-9a-f]{16,}$' && echo yes)" "yes"
expect_cmd "mozia:backup-verify" 0 env_run $SRC "$W/src" "$W/key-src" php artisan mozia:backup-verify "$B"

section "A3. Mutate the source after the backup"
env_run $SRC "$W/src" "$W/key-src" php artisan tinker --execute '
$r = \Modules\Records\app\Models\Record::query()->first(); $r->data = ["label" => "MUTATED"]; $r->save();
$f = \Modules\Files\app\Models\File::query()->first(); \Illuminate\Support\Facades\Storage::disk("local")->delete($f->path); $f->forceDelete();
\App\Models\AppPlugin::query()->first()->update(["config" => ["changed" => true]]);' >/dev/null 2>&1
expect "source mutated" "$(dbq $SRC "select count(*) from records where $LABEL='MUTATED'")" "1"

section "A4. Restore into a separate empty target"
expect_cmd "restore" 0 env_run $DST "$W/dst" "$W/key-src" php artisan mozia:restore "$B" --yes
digest $DST > "$W/digest-restored.txt"; files_digest "$W/dst" > "$W/files-restored.txt"
expect "per-table digests identical ($(wc -l < "$W/digest-at-backup.txt" | tr -d ' ') tables)" "$(diff -q "$W/digest-at-backup.txt" "$W/digest-restored.txt" >/dev/null && echo identical)" "identical"
expect "uploaded files identical ($(wc -l < "$W/files-restored.txt" | tr -d ' ') objects)" "$(diff -q "$W/files-at-backup.txt" "$W/files-restored.txt" >/dev/null && [ -s "$W/files-restored.txt" ] && echo identical)" "identical"
expect "post-backup mutation absent from the target" "$(dbq $DST "select count(*) from records where $LABEL='MUTATED'")" "0"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
expect "records foreign keys on the target" "$(fk_count $DST)" "3"
else
expect "records foreign keys on the target, as on the source" "$(fk_count $DST)" "$(fk_count $SRC)"
expect "engine and client recorded in the manifest" "$(json_get "$B/manifest.json" database engine) $(json_get "$B/manifest.json" database client | grep -c dump)" "$MOZQ_DB_ENGINE 1"
fi

section "A5. Encrypted data with the original key"
enc=$(env_run $DST "$W/dst" "$W/key-src" php artisan tinker --execute '
$p = \App\Models\AppPlugin::query()->orderBy("id")->get()->map(fn ($p) => $p->config["synthetic_secret"] ?? null)->all();
$u = \App\Models\User::query()->where("is_super_admin", true)->first();
echo ($p === ["plugin-secret-alpha", "plugin-secret-beta"] ? "yes" : "NO"), " ",
     (decrypt($u->two_factor_secret) === "SYNTHETIC2FASECRETXYZ" ? "yes" : "NO"), " ",
     (\Illuminate\Support\Facades\Hash::check("Synthetic-Admin-Pass-2026!", $u->password) ? "yes" : "NO");' 2>&1 | tail -1)
expect "plugin secrets / 2FA secret / admin password after restore" "$enc" "yes yes yes"

section "A6. Isolation and authorization over HTTP on the restored target"
port_free $PORT
(env_run $DST "$W/dst" "$W/key-src" php artisan serve --host=127.0.0.1 --port=$PORT --no-reload > "$W/serve.log" 2>&1 &)
wait_http "$BASE/up"
F=$W/fixture.json
labels() { curl -s -H "Accept: application/json" "$@" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $l=array_map(fn($r)=>$r["data"]["label"]??"?", $d["data"]??[]); sort($l); echo isset($d["data"]) ? implode(",",$l) : "ERROR";'; }
code() { curl -s -o /dev/null -w '%{http_code}' -H "Accept: application/json" "$@"; }
A=$(json_get "$F" alpha app_id); C=$(json_get "$F" alpha collection_id); B2=$(json_get "$F" beta app_id); C2=$(json_get "$F" beta collection_id)
expect "alpha ann reads" "$(labels -H "X-Mozia-Session-Token: $(json_get "$F" alpha tokens ann)" "$BASE/api/apps/$A/collections/$C/records")" "ann-only,public"
expect "alpha bob reads" "$(labels -H "X-Mozia-Session-Token: $(json_get "$F" alpha tokens bob)" "$BASE/api/apps/$A/collections/$C/records")" "bob-only,public"
expect "alpha master key reads all five" "$(labels -H "X-Mozia-App-Key: $(json_get "$F" alpha master_key)" "$BASE/api/apps/$A/collections/$C/records")" "ann-only,bob-only,public,reader-role,restricted"
expect "alpha session on the beta app" "$(code -H "X-Mozia-Session-Token: $(json_get "$F" alpha tokens ann)" "$BASE/api/apps/$B2/collections/$C2/records")" "401"
expect "alpha master key on the beta app" "$(code -H "X-Mozia-App-Key: $(json_get "$F" alpha master_key)" "$BASE/api/apps/$B2/collections/$C2/records")" "403"
expect "no credentials" "$(code "$BASE/api/apps/$A/collections/$C/records")" "401"
stop_serve_port $PORT

section "A7. deployment-check on the restored target"
crit=$(env_run $DST "$W/dst" "$W/key-src" php artisan mozia:deployment-check --json 2>/dev/null | php -r '$c=json_decode(stream_get_contents(STDIN),true); $e=array_column($c,"state","capability"); echo ($e["encryption"]??"?")," ",count(array_filter($c, fn($x)=>$x["severity"]==="critical"));')
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
expect "encryption state and critical findings" "$crit" "OK 0"
else
# The restore adds no critical finding: the target reports what the source reports (on a
# build without every security path in SQL, both report that line; DB-3).
criticals() { env_run "$1" "$2" "$W/key-src" php artisan mozia:deployment-check --json 2>/dev/null | php -r '$c=json_decode(stream_get_contents(STDIN),true); echo implode(",", array_column(array_filter($c, fn($x)=>$x["severity"]==="critical"), "capability")) ?: "none";'; }
expect "encryption state on the target" "${crit%% *}" "OK"
expect "critical findings on the target, as on the source" "$(criticals $DST "$W/dst")" "$(criticals $SRC "$W/src")"
fi

# ===== B. Failure modes =================================================================

T=$W/fail; rm -rf "$T"; mkdir -p "$T"
state() { echo "tables=$(tables_in "$1") files=$(find "$2/app" -type f ! -name .gitignore 2>/dev/null | wc -l | tr -d ' ')"; }
# refused <name> <backupdir> <keyfile> [db] -- restore into a fresh empty target; must exit 1 and leave it empty
refused() {
    local name=$1 dir=$2 key=$3 db=${4:-$FAILDB} st=$T/st-$RANDOM
    [ "$db" = "$FAILDB" ] && newdb $FAILDB; newstorage "$st"
    env_run "$db" "$st" "$key" php artisan mozia:restore "$dir" --yes >> "$W/commands.log" 2>&1
    expect "$name: exit / target left empty" "$? $(state "$db" "$st")" "1 tables=0 files=0"
}
copy() { rm -rf "$T/$1"; cp -R "$B" "$T/$1"; echo "$T/$1"; }
resum() { php -r '$d=$argv[1]; $m=json_decode(file_get_contents("$d/manifest.json"),true); foreach($m["artifacts"] as $n=>&$a){$a=["bytes"=>filesize("$d/$n"),"sha256"=>hash_file("sha256","$d/$n")];} file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));' "$1"; }
manifest_set() { php -r '$d=$argv[1]; $m=json_decode(file_get_contents("$d/manifest.json"),true); '"$2"' file_put_contents("$d/manifest.json", json_encode($m, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));' "$1"; }
retar() { mkdir "$1/x" && tar -xzf "$1/files-local.tar.gz" -C "$1/x" && eval "$2" && tar -czf "$1/files-local.tar.gz" -C "$1/x" . && rm -rf "$1/x" && resum "$1"; }

section "B1. Bad backups, keys and targets"
refused "missing backup directory" "$T/does-not-exist" "$W/key-src"
D=$(copy partial); rm "$D/files-local.tar.gz"; refused "partial backup (files archive missing)" "$D" "$W/key-src"
D=$(copy nomanifest); rm "$D/manifest.json"; refused "missing manifest" "$D" "$W/key-src"
D=$(copy corrupt); printf '\xff' | dd of="$D/database.dump" bs=1 seek=4000 count=1 conv=notrunc 2>/dev/null; refused "corrupted database archive (checksum)" "$D" "$W/key-src"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then cut_at=30000; else cut_at=$(( $(wc -c < "$B/database.dump") / 2 )); fi
D=$(copy truncated); head -c $cut_at "$B/database.dump" > "$D/database.dump"; resum "$D"; refused "truncated database archive, checksum recomputed" "$D" "$W/key-src"
D=$(copy objmismatch); retar "$D" 'printf tampered >> "$(find "$D/x" -name "*.bin" | head -1)"'; refused "uploaded file altered (archive consistent with manifest)" "$D" "$W/key-src"
D=$(copy objmissing); retar "$D" 'rm "$(find "$D/x" -name "*.bin" | head -1)"'; refused "uploaded file missing from the archive" "$D" "$W/key-src"
: > "$T/nokey"; refused "APP_KEY missing" "$B" "$T/nokey"
refused "APP_KEY mismatched (fingerprint)" "$B" "$W/key-other"
D=$(copy schema); manifest_set "$D" '$m["migrations"][]="2099_01_01_000000_from_a_future_version";'; refused "incompatible schema (backup newer than the code)" "$D" "$W/key-src"
D=$(copy incomplete); manifest_set "$D" '$m["complete"]=false; $m["incomplete_reason"]="synthetic";'; refused "backup marked incomplete" "$D" "$W/key-src"

newdb $FAILDB; newstorage "$T/st-nonempty"
env_run $FAILDB "$T/st-nonempty" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
before=$(dbq $FAILDB "select count(*) from migrations")
env_run $FAILDB "$T/st-nonempty" "$W/key-src" php artisan mozia:restore "$B" --yes >> "$W/commands.log" 2>&1
expect "target database not empty: exit / migrations rows unchanged" "$? $(dbq $FAILDB "select count(*) from migrations")" "1 $before"

newdb $FAILDB; newstorage "$T/st-files"; echo keep > "$T/st-files/app/private/existing.txt"
env_run $FAILDB "$T/st-files" "$W/key-src" php artisan mozia:restore "$B" --yes >> "$W/commands.log" 2>&1
expect "target storage not empty: exit / existing file / tables" "$? $(cat "$T/st-files/app/private/existing.txt") $(tables_in $FAILDB)" "1 keep 0"

newdb $FAILDB
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
psqlq postgres "drop role if exists mozq_limited; create role mozq_limited login password '$LIMITED_PW'" >/dev/null 2>&1
psqlq $FAILDB "revoke create on schema public from public; grant usage on schema public to mozq_limited; grant connect on database $FAILDB to mozq_limited" >/dev/null
DBUSER=mozq_limited DBPASS=$LIMITED_PW refused "role without CREATE on schema public" "$B" "$W/key-src" $FAILDB
else
myq "" "drop user if exists 'mozq_limited'@'%'; create user 'mozq_limited'@'%' identified by '$LIMITED_PW'; grant select on \`$FAILDB\`.* to 'mozq_limited'@'%'" >/dev/null
DBUSER=mozq_limited DBPASS=$LIMITED_PW refused "account with SELECT only on the target database" "$B" "$W/key-src" $FAILDB
fi

if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
section "B2. Interrupted restore (kill -9 during pg_restore) and re-run, ${BIG} records"
newdb $BIGDB; newstorage "$T/st-big"
env_run $BIGDB "$T/st-big" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
psqlq $BIGDB "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-big.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('Big','big',1,now(),now()); insert into collections(app_id,name,created_at,updated_at) values(1,'bulk',now(),now()); insert into records(app_id,collection_id,data,created_at,updated_at) select 1,1,jsonb_build_object('n',g,'pad',repeat('x',400)),now(),now() from generate_series(1,$BIG) g;" >/dev/null
expect_cmd "online backup of the large source" 0 env_run $BIGDB "$T/st-big" "$W/key-src" php artisan mozia:backup "$T/bigbk" --online
BB=$(ls -d "$T"/bigbk/mozia-backup-*)
newdb $FAILDB; newstorage "$T/st-int"
(env_run $FAILDB "$T/st-int" "$W/key-src" php artisan mozia:restore "$BB" --yes > "$T/interrupted.log" 2>&1 &)
for _ in $(seq 1 150); do pgrep -f "pg_restore.*$(basename "$BB")" >/dev/null && break; sleep 0.2; done
sleep 1; seen=$(pgrep -f "pg_restore.*$(basename "$BB")" >/dev/null && echo running || echo "not running")
pkill -9 -f "mozia:restore $BB"; pkill -9 -f "pg_restore.*$(basename "$BB")"; sleep 2
expect "pg_restore was running when killed" "$seen" "running"
expect "after the kill: nothing committed" "$(state $FAILDB "$T/st-int")" "tables=0 files=0"
expect_cmd "re-run after the interruption" 0 env_run $FAILDB "$T/st-int" "$W/key-src" php artisan mozia:restore "$BB" --yes
expect "re-run restored every record" "$(psqlq $FAILDB 'select count(*) from records')" "$BIG"

else
section "B2. Interrupted restore (kill -9 during the client) and re-run, ${BIG} records"
newdb $BIGDB; newstorage "$T/st-big"
env_run $BIGDB "$T/st-big" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
# Numbers 1..BIG from six cross-joined digit tables: no generate_series, no recursion limit.
digits="(select 0 d union all select 1 union all select 2 union all select 3 union all select 4 union all select 5 union all select 6 union all select 7 union all select 8 union all select 9)"
myq $BIGDB "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-big.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('Big','big',1,now(),now()); insert into collections(app_id,name,created_at,updated_at) values(1,'bulk',now(),now()); insert into records(app_id,collection_id,data,created_at,updated_at) select 1,1,json_object('n',g.n,'pad',repeat('x',400)),now(),now() from (select a.d + 10*b.d + 100*c.d + 1000*e.d + 10000*f.d + 100000*h.d + 1 as n from $digits a cross join $digits b cross join $digits c cross join $digits e cross join $digits f cross join $digits h) g where g.n <= $BIG;" >/dev/null
env_run $BIGDB "$T/st-big" "$W/key-src" php artisan down >/dev/null
expect_cmd "backup of the large source (maintenance mode)" 0 env_run $BIGDB "$T/st-big" "$W/key-src" php artisan mozia:backup "$T/bigbk"
env_run $BIGDB "$T/st-big" "$W/key-src" php artisan up >/dev/null
BB=$(ls -d "$T"/bigbk/mozia-backup-*)
newdb $FAILDB; newstorage "$T/st-int"
(env_run $FAILDB "$T/st-int" "$W/key-src" php artisan mozia:restore "$BB" --yes > "$T/interrupted.log" 2>&1 &)
# The restore client's command line ends "--init-command=SET NAMES ... <database>" (N-22-1).
client_running() { pgrep -f -- "--init-command=SET NAMES utf8mb4.* $FAILDB\$" >/dev/null; }
for _ in $(seq 1 150); do client_running && break; sleep 0.2; done
sleep 1; seen=$(client_running && echo running || echo "not running")
pkill -9 -f "mozia:restore $BB"; pkill -9 -f -- "--init-command=SET NAMES utf8mb4.* $FAILDB\$"; sleep 2
expect "the client was running when killed" "$seen" "running"
partial=$(tables_in $FAILDB)
log "after the kill: ${partial} table(s) in the target (the dump's DDL commits as it goes)"
if [ "$partial" -gt 0 ]; then
    env_run $FAILDB "$T/st-int" "$W/key-src" php artisan mozia:restore "$BB" --yes >> "$W/commands.log" 2>&1
    expect "re-run into the partly restored target: refused / tables unchanged" "$? $(tables_in $FAILDB)" "1 $partial"
else
    log "NOTE: the kill came before the first CREATE TABLE; nothing to refuse"
fi
newdb $FAILDB; newstorage "$T/st-int2"
expect_cmd "re-run into a recreated empty database" 0 env_run $FAILDB "$T/st-int2" "$W/key-src" php artisan mozia:restore "$BB" --yes
expect "re-run restored every record" "$(myq $FAILDB 'select count(*) from records')" "$BIG"
fi

section "B3. Source object missing on disk, and a manual pg_restore with the wrong key"
newdb $MISS; newstorage "$T/st-miss"
env_run $MISS "$T/st-miss" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
dbq $MISS "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-miss.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('M','m',1,now(),now()); insert into files(app_id,filename,path,mime_type,size,disk,created_at,updated_at) values(1,'gone.bin','apps/1/gone.bin','x',1,'local',now(),now());" >/dev/null
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
expect_cmd "backup with a missing object reports failure" 1 env_run $MISS "$T/st-miss" "$W/key-src" php artisan mozia:backup "$T/missbk" --online
else
expect_cmd "online backup refused on ${DB_LABEL}" 1 env_run $MISS "$T/st-miss" "$W/key-src" php artisan mozia:backup "$T/missbk" --online
env_run $MISS "$T/st-miss" "$W/key-src" php artisan down >/dev/null
expect_cmd "backup with a missing object reports failure" 1 env_run $MISS "$T/st-miss" "$W/key-src" php artisan mozia:backup "$T/missbk"
env_run $MISS "$T/st-miss" "$W/key-src" php artisan up >/dev/null
fi
refused "restore of the incomplete backup" "$(ls -d "$T"/missbk/mozia-backup-*)" "$W/key-src"
newdb $MANUAL; newstorage "$T/st-manual"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then
"$PGB/pg_restore" --no-owner --no-privileges --single-transaction -d $MANUAL "$B/database.dump"
else
# shellcheck disable=SC2086 # the flag list splits into its words
"$CLIENT" --defaults-extra-file="$W/client.cnf" $SAFETY --default-character-set=utf8mb4 $MANUAL < "$B/database.dump"
fi
expect "manual pg_restore + wrong key: encryption state" "$(env_run $MANUAL "$T/st-manual" "$W/key-other" php artisan mozia:deployment-check --json 2>/dev/null | php -r '$c=json_decode(stream_get_contents(STDIN),true); echo array_column($c,"state","capability")["encryption"]??"?";')" "FAIL"
expect_cmd "manual pg_restore + wrong key: deployment-check" 1 env_run $MANUAL "$T/st-manual" "$W/key-other" php artisan mozia:deployment-check

finish
