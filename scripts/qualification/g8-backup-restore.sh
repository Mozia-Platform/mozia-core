#!/usr/bin/env bash
#
# G8 -- backup and restore with the PostgreSQL client tools given in MOZQ_PG_BIN_DIR
# (REL-08 Phases 3 and 4, on disposable databases).
#
#   A. Rehearsal: synthetic installation -> backup (maintenance mode) -> manifest and
#      SHA-256 -> mutate the source -> restore into an empty target -> per-table digests,
#      file digests, APP_KEY-encrypted data, HTTP isolation, deployment-check.
#   B. Failure modes: every bad backup, key or target is refused or rolled back, and never
#      reported as success; an interrupted restore leaves nothing and can be re-run.
#
# Backups are written under $MOZQ_WORK only and deleted on exit; never upload them.

MOZQ_GATE=G8
source "$(dirname "$0")/lib.sh"

BIG=${MOZQ_RESTORE_RECORDS:-600000}
case "$BIG" in '' | *[!0-9]*) echo "MOZQ_RESTORE_RECORDS must be a number" >&2; exit 2 ;; esac
PORT=${MOZQ_HTTP_PORT:-18766}; BASE=http://127.0.0.1:$PORT
SRC=mozq_src DST=mozq_dst FAILDB=mozq_fail BIGDB=mozq_big MISS=mozq_miss MANUAL=mozq_manual
LIMITED_PW=$(php -r 'echo bin2hex(random_bytes(12));')
cleanup() {
    stop_serve_port $PORT
    dropdbs $SRC $DST $FAILDB $BIGDB $MISS $MANUAL
    psqlq postgres "drop role if exists mozq_limited" >/dev/null 2>&1
    rm -rf "$W"/src "$W"/dst "$W"/bk "$W"/fail "$W"/fixture.json "$W"/key-*
}
trap cleanup EXIT

newdb $SRC; newdb $DST; newstorage "$W/src"; newstorage "$W/dst"; rm -rf "$W/bk"; mkdir -p "$W/bk"; chmod 700 "$W/bk"
newkey "$W/key-src"; newkey "$W/key-other"
log "pg_dump $("$PGB/pg_dump" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), pg_restore $("$PGB/pg_restore" --version | grep -Eo '[0-9]+\.[0-9]+' | head -1), server $(psqlq postgres 'show server_version')"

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
expect "no APP_KEY, DB password or plugin secret in manifest/SHA256SUMS" "$(grep -a -c -E "$(cut -c8-30 "$W/key-src")|${PGPASSWORD}|plugin-secret" "$B/manifest.json" "$B/SHA256SUMS" | awk -F: '{s+=$NF} END{print s+0}')" "0"
expect "APP_KEY fingerprint recorded, not the key" "$(json_get "$B/manifest.json" app_key fingerprint | grep -Eq '^sha256:[0-9a-f]{16,}$' && echo yes)" "yes"
expect_cmd "mozia:backup-verify" 0 env_run $SRC "$W/src" "$W/key-src" php artisan mozia:backup-verify "$B"

section "A3. Mutate the source after the backup"
env_run $SRC "$W/src" "$W/key-src" php artisan tinker --execute '
$r = \Modules\Records\app\Models\Record::query()->first(); $r->data = ["label" => "MUTATED"]; $r->save();
$f = \Modules\Files\app\Models\File::query()->first(); \Illuminate\Support\Facades\Storage::disk("local")->delete($f->path); $f->forceDelete();
\App\Models\AppPlugin::query()->first()->update(["config" => ["changed" => true]]);' >/dev/null 2>&1
expect "source mutated" "$(psqlq $SRC "select count(*) from records where data->>'label'='MUTATED'")" "1"

section "A4. Restore into a separate empty target"
expect_cmd "restore" 0 env_run $DST "$W/dst" "$W/key-src" php artisan mozia:restore "$B" --yes
digest $DST > "$W/digest-restored.txt"; files_digest "$W/dst" > "$W/files-restored.txt"
expect "per-table digests identical ($(wc -l < "$W/digest-at-backup.txt" | tr -d ' ') tables)" "$(diff -q "$W/digest-at-backup.txt" "$W/digest-restored.txt" >/dev/null && echo identical)" "identical"
expect "uploaded files identical ($(wc -l < "$W/files-restored.txt" | tr -d ' ') objects)" "$(diff -q "$W/files-at-backup.txt" "$W/files-restored.txt" >/dev/null && [ -s "$W/files-restored.txt" ] && echo identical)" "identical"
expect "post-backup mutation absent from the target" "$(psqlq $DST "select count(*) from records where data->>'label'='MUTATED'")" "0"
expect "records foreign keys on the target" "$(psqlq $DST "select count(*) from pg_constraint where conrelid='records'::regclass and contype='f'")" "3"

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
expect "encryption state and critical findings" "$crit" "OK 0"

# ===== B. Failure modes =================================================================

T=$W/fail; rm -rf "$T"; mkdir -p "$T"
state() { echo "tables=$(psqlq "$1" "select count(*) from pg_tables where schemaname='public'") files=$(find "$2/app" -type f ! -name .gitignore 2>/dev/null | wc -l | tr -d ' ')"; }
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
D=$(copy truncated); head -c 30000 "$B/database.dump" > "$D/database.dump"; resum "$D"; refused "truncated database archive, checksum recomputed" "$D" "$W/key-src"
D=$(copy objmismatch); retar "$D" 'printf tampered >> "$(find "$D/x" -name "*.bin" | head -1)"'; refused "uploaded file altered (archive consistent with manifest)" "$D" "$W/key-src"
D=$(copy objmissing); retar "$D" 'rm "$(find "$D/x" -name "*.bin" | head -1)"'; refused "uploaded file missing from the archive" "$D" "$W/key-src"
: > "$T/nokey"; refused "APP_KEY missing" "$B" "$T/nokey"
refused "APP_KEY mismatched (fingerprint)" "$B" "$W/key-other"
D=$(copy schema); manifest_set "$D" '$m["migrations"][]="2099_01_01_000000_from_a_future_version";'; refused "incompatible schema (backup newer than the code)" "$D" "$W/key-src"
D=$(copy incomplete); manifest_set "$D" '$m["complete"]=false; $m["incomplete_reason"]="synthetic";'; refused "backup marked incomplete" "$D" "$W/key-src"

newdb $FAILDB; newstorage "$T/st-nonempty"
env_run $FAILDB "$T/st-nonempty" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
before=$(psqlq $FAILDB "select count(*) from migrations")
env_run $FAILDB "$T/st-nonempty" "$W/key-src" php artisan mozia:restore "$B" --yes >> "$W/commands.log" 2>&1
expect "target database not empty: exit / migrations rows unchanged" "$? $(psqlq $FAILDB "select count(*) from migrations")" "1 $before"

newdb $FAILDB; newstorage "$T/st-files"; echo keep > "$T/st-files/app/private/existing.txt"
env_run $FAILDB "$T/st-files" "$W/key-src" php artisan mozia:restore "$B" --yes >> "$W/commands.log" 2>&1
expect "target storage not empty: exit / existing file / tables" "$? $(cat "$T/st-files/app/private/existing.txt") $(psqlq $FAILDB "select count(*) from pg_tables where schemaname='public'")" "1 keep 0"

newdb $FAILDB
psqlq postgres "drop role if exists mozq_limited; create role mozq_limited login password '$LIMITED_PW'" >/dev/null 2>&1
psqlq $FAILDB "revoke create on schema public from public; grant usage on schema public to mozq_limited; grant connect on database $FAILDB to mozq_limited" >/dev/null
DBUSER=mozq_limited DBPASS=$LIMITED_PW refused "role without CREATE on schema public" "$B" "$W/key-src" $FAILDB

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

section "B3. Source object missing on disk, and a manual pg_restore with the wrong key"
newdb $MISS; newstorage "$T/st-miss"
env_run $MISS "$T/st-miss" "$W/key-src" php artisan migrate --force >/dev/null 2>&1
psqlq $MISS "insert into users(name,email,password,created_at,updated_at) values('o','o@mozq-miss.test','x',now(),now()); insert into apps(name,slug,owner_id,created_at,updated_at) values('M','m',1,now(),now()); insert into files(app_id,filename,path,mime_type,size,disk,created_at,updated_at) values(1,'gone.bin','apps/1/gone.bin','x',1,'local',now(),now());" >/dev/null
expect_cmd "backup with a missing object reports failure" 1 env_run $MISS "$T/st-miss" "$W/key-src" php artisan mozia:backup "$T/missbk" --online
refused "restore of the incomplete backup" "$(ls -d "$T"/missbk/mozia-backup-*)" "$W/key-src"
newdb $MANUAL; newstorage "$T/st-manual"
"$PGB/pg_restore" --no-owner --no-privileges --single-transaction -d $MANUAL "$B/database.dump"
expect "manual pg_restore + wrong key: encryption state" "$(env_run $MANUAL "$T/st-manual" "$W/key-other" php artisan mozia:deployment-check --json 2>/dev/null | php -r '$c=json_decode(stream_get_contents(STDIN),true); echo array_column($c,"state","capability")["encryption"]??"?";')" "FAIL"
expect_cmd "manual pg_restore + wrong key: deployment-check" 1 env_run $MANUAL "$T/st-manual" "$W/key-other" php artisan mozia:deployment-check

finish
