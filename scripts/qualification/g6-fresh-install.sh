#!/usr/bin/env bash
#
# G6 -- production-shaped fresh installation, from a copy of the tracked tree, following
# docs/operations/INSTALL.md literally and then the `bash quickstart` blocks of
# docs/GETTING_STARTED.md §8-§15 (REL-08 Phase 8).
#
# Substitutions, printed as such: `php artisan serve` stands in for the web server (the
# nginx gateway has its own gate), and `docker exec [-i] mozia-app php artisan` becomes
# `php artisan` in the install directory. The browser part is G12.
#
# MOZQ_DB_ENGINE=pgsql (default) | mysql | mariadb selects the database (see lib.sh). On
# MySQL and MariaDB the install is a fresh one, the only kind Core 1.2.0 supports there.

MOZQ_GATE=G6 MOZQ_ENGINES="pgsql mysql mariadb"
source "$(dirname "$0")/lib.sh"

DB=mozq_install PORT=${MOZQ_HTTP_PORT:-18769}; BASE=http://127.0.0.1:$PORT
I=$W/install
stop() { stop_serve_port $PORT; pkill -f "queue:work --name=mozq-g6" 2>/dev/null; }
trap 'stop; dropdbs $DB; rm -rf "$I" "$W/qs"' EXIT
setenv() { php -r '$f=$argv[1]; $s=file_get_contents($f); foreach (array_slice($argv,2) as $kv) { [$k,$v]=explode("=",$kv,2); $s=preg_match("/^$k=.*$/m",$s)?preg_replace("/^$k=.*$/m","$k=$v",$s):$s."\n$k=$v\n"; } file_put_contents($f,$s);' "$@"; }

rm -rf "$I"; mkdir -p "$I"
(cd "$REPO" && git ls-files -z | tar --null -T - -cf -) | tar -x -C "$I"
log "disposable copy of the tracked tree at $(git -C "$REPO" rev-parse --short HEAD): $(find "$I" -type f | wc -l | tr -d ' ') files"
cd "$I" || exit 2
# The install is configured by its .env, as INSTALL.md says; real environment variables
# would override it (a CI job exports DB_* for its own helpers).
unset LARAVEL_STORAGE_PATH APP_ENV APP_DEBUG APP_KEY APP_URL DB_CONNECTION DB_HOST DB_PORT \
    DB_DATABASE DB_USERNAME DB_PASSWORD CACHE_STORE SESSION_DRIVER QUEUE_CONNECTION BROADCAST_CONNECTION FILESYSTEM_DISK

section "INSTALL §1 Requirements"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then drivers="pdo_pgsql pgsql"; else drivers="pdo_mysql"; fi
missing=""; for e in $drivers mbstring zip intl bcmath pcntl; do php -r 'exit(extension_loaded($argv[1])?0:1);' "$e" || missing="$missing $e"; done
expect "required PHP extensions loaded" "${missing:-none}" "none"
php -r 'exit(extension_loaded("Zend OPcache")?0:1);' || log "NOTE: opcache not loaded in this CLI (a performance setting, not a functional one)"
log "PHP $(php -r 'echo PHP_VERSION;'), composer $(composer --version 2>/dev/null | awk '{print $3}'), node $(node -v), ${DB_LABEL} server $(server_version)"

section "INSTALL §2 Configure"
cp .env.example .env
newdb $DB
setenv .env APP_ENV=production APP_DEBUG=false APP_URL=$BASE DB_CONNECTION="$MOZQ_DB_ENGINE" DB_HOST="$DBHOST" DB_PORT="$DBPORT" DB_DATABASE=$DB DB_USERNAME="$DBADMIN" DB_PASSWORD="$DBADMINPASS"
expect "APP_ENV / APP_DEBUG in .env" "$(grep -E '^APP_(ENV|DEBUG)=' .env | tr '\n' ' ')" "APP_ENV=production APP_DEBUG=false "

section "INSTALL §3 Install"
expect_cmd "composer install --no-dev --optimize-autoloader" 0 composer install --no-dev --optimize-autoloader --no-interaction --no-progress
present=""; for pkg in pestphp/pest mockery/mockery fakerphp/faker laravel/pint laravel/sail laravel/boost; do [ -d "vendor/$pkg" ] && present="$present $pkg"; done
expect "development toolchain absent" "${present:-none}" "none"
expect "Reverb installed" "$([ -d vendor/laravel/reverb ] && php artisan list | grep -q 'reverb:start' && echo yes)" "yes"
expect_cmd "php artisan key:generate" 0 php artisan key:generate --force --no-interaction
expect "APP_KEY written to .env" "$(grep -cE '^APP_KEY=base64:.{40,}' .env)" "1"
expect_cmd "npm ci && npm run build" 0 bash -c 'npm ci --no-audit --no-fund && npm run build'
expect "Dashboard manifest built" "$([ -s public/build/manifest.json ] && echo yes)" "yes"
expect_cmd "php artisan migrate --force" 0 php artisan migrate --force
expect "migrations applied" "$(dbq $DB 'select count(*) from migrations')" "$(ls database/migrations/*.php Modules/*/database/migrations/*.php 2>/dev/null | wc -l | tr -d ' ')"
php artisan db:seed --force >> "$W/commands.log" 2>&1
expect "db:seed creates no account outside local/testing" "$(dbq $DB 'select count(*) from users')" "0"

section "INSTALL §4 First administrator: refusals"
printf '%s\n' 'Sample-Address-Pass-1!' | php artisan mozia:bootstrap-admin --name=S --email=admin@example.com --password-stdin >> "$W/commands.log" 2>&1
expect "sample address refused in production: exit / users" "$([ $? != 0 ] && echo nonzero) $(dbq $DB 'select count(*) from users')" "nonzero 0"

section "INSTALL §5 Serve (SUBSTITUTION: php artisan serve on :$PORT for the web server)"
port_free $PORT; port_free $((PORT + 1))
(php artisan serve --host=127.0.0.1 --port=$PORT --no-reload > "$W/serve.log" 2>&1 &)
(php artisan queue:work --name=mozq-g6 --queue=default > "$W/worker-default.log" 2>&1 &)
(php artisan queue:work --name=mozq-g6 --queue=realtime > "$W/worker-realtime.log" 2>&1 &)
wait_http "$BASE/up"
expect "/up" "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/up")" "200"
expect "workers running" "$(pgrep -f 'queue:work --name=mozq-g6' | wc -l | tr -d ' ')" "2"
expect_cmd "schedule:run" 0 php artisan schedule:run
expect "storage/ and bootstrap/cache/ writable" "$([ -w storage ] && [ -w bootstrap/cache ] && echo yes)" "yes"

section "GETTING_STARTED §8-§15 'bash quickstart' blocks, in order"
log "SUBSTITUTIONS: http://127.0.0.1:8080 -> $BASE; 'docker exec [-i] mozia-app php artisan' -> 'php artisan'"
export BASE QS=$W/qs; rm -rf "$QS"; mkdir -p "$QS"; chmod 700 "$QS"
php -r '
$md = file_get_contents("docs/GETTING_STARTED.md");
preg_match_all("/^## (\d+)\..*?(?=^## |\z)/ms", $md, $sections, PREG_SET_ORDER);
$n = 0;
foreach ($sections as $s) {
    if ((int) $s[1] < 8 || (int) $s[1] > 15) continue;
    preg_match_all("/```bash quickstart\n(.*?)```/s", $s[0], $blocks);
    foreach ($blocks[1] as $b) {
        $b = str_replace(["http://127.0.0.1:8080", "docker exec -i mozia-app php artisan", "docker exec mozia-app php artisan"], [getenv("BASE"), "php artisan", "php artisan"], $b);
        file_put_contents(sprintf("%s/qs-%02d-s%02d.sh", getenv("QS"), ++$n, $s[1]), $b);
    }
}'
expect "quickstart blocks found in §8-§15" "$([ "$(ls "$QS"/qs-*.sh | wc -l)" -ge 10 ] && echo yes)" "yes"
: > "$QS/state.sh"
for b in "$QS"/qs-*.sh; do
    name=$(basename "$b" .sh)
    bash -c "set -e; source '$QS/state.sh'; source '$b' > '$QS/$name.out' 2>&1; { export -p; declare -f; } > '$QS/state.next'"
    rc=$?; [ $rc = 0 ] && mv "$QS/state.next" "$QS/state.sh"
    expect "$name: $(head -1 "$b" | cut -c1-70)" "$rc" "0"
done
# shellcheck disable=SC1091
source "$QS/state.sh" 2>/dev/null
: "${API:=$BASE/api/apps/0}" "${JAR:=/dev/null}" "${REST_KEY:=}" "${CLIENT_KEY:=}" "${SESSION_TOKEN:=}" "${COLLECTION_ID:=0}"

section "Checks beyond the guide"
code() { curl -s -o "$W/last.json" -w '%{http_code}' -H 'Accept: application/json' "$@"; }
php artisan mozia:deployment-check --json 2>/dev/null > "$W/dc.json"
php artisan mozia:deployment-check >/dev/null 2>&1
expect "deployment-check exit" "$?" "0"
expect "critical findings" "$(php -r '$c=json_decode(file_get_contents($argv[1]),true); echo implode(",", array_map(fn($x)=>$x["capability"], array_filter($c, fn($x)=>$x["severity"]==="critical"))) ?: "none";' "$W/dc.json")" "none"
dbrow=$(php -r '$c=json_decode(file_get_contents($argv[1]),true); foreach($c as $x) if($x["capability"]==="database") echo $x["state"]," | ",$x["detail"];' "$W/dc.json")
log "database row: $dbrow"
if [ "$MOZQ_DB_ENGINE" != pgsql ]; then
    # A supported MySQL-family version on a correctly configured session; the per-setting
    # engine lines (isolation, time zone, collation, strict mode) are covered by "critical
    # findings" above, because each of them fails rather than warns.
    expect "database row on ${DB_LABEL} $(server_version)" "$(echo "$dbrow" | cut -d' ' -f1)" "OK"
elif major=$(psqlq postgres 'show server_version_num' | cut -c1-2); [ "$major" = 16 ]; then
    expect "database row on PostgreSQL 16" "$(echo "$dbrow" | grep -Ec '^OK \| Connected \(PostgreSQL 16\.[0-9]+\), the Core 1.0 target major\. This is a runtime compatibility check, not release certification\.')" "1"
else
    expect "database row on PostgreSQL $major (not the target)" "$(echo "$dbrow" | cut -d' ' -f1)" "WARN"
fi
expect "/register for a guest" "$(code "$BASE/register")" "404"
expect "foreign Origin gets no Access-Control-Allow-Credentials" "$(curl -s -D - -o /dev/null -H 'Origin: https://attacker.example' -H 'Accept: application/json' -H "X-Mozia-App-Key: $REST_KEY" "$API/collections/$COLLECTION_ID/records" | grep -ci 'access-control-allow-credentials')" "0"
code -X POST -H "X-Mozia-App-Key: $REST_KEY" -H 'Content-Type: application/json' "$API/collections/$COLLECTION_ID/records" -d '{"data":{"title":"restricted"},"acl":{"read":{"public":false}}}' >/dev/null
seen=$(curl -s -H "X-Mozia-App-Key: $CLIENT_KEY" -H "X-Mozia-Session-Token: $SESSION_TOKEN" -H 'Accept: application/json' "$API/collections/$COLLECTION_ID/records" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo implode(",", array_map(fn($r)=>$r["data"]["title"]??"", $d["data"] ?? []));')
expect "an app user does not see a restricted record" "$(echo "$seen" | grep -c restricted)" "0"
expect "push send (platform header X-Mozia-Api-Key)" "$(code -X POST -H "X-Mozia-Api-Key: $REST_KEY" -H 'Content-Type: application/json' "$API/push/send" -d '{"title":"t","body":"b"}') $(json_get "$W/last.json" code)" "501 PUSH_UNAVAILABLE"
expect "cloud function create, rest_api_key (not allowed to manage functions)" "$(code -X POST -H "X-Mozia-Api-Key: $REST_KEY" -H 'Content-Type: application/json' "$API/functions" -d '{"name":"f","code":"return 1;"}') $(json_get "$W/last.json" code)" "403 FORBIDDEN"
expect "cloud function create, the owner's dashboard session" "$(code -X POST -b "$JAR" -c "$JAR" -H "X-XSRF-TOKEN: $(read_xsrf)" -H "Referer: $BASE/apps" -H 'Content-Type: application/json' "$API/functions" -d '{"name":"f","code":"return 1;"}') $(json_get "$W/last.json" code)" "503 CLOUD_CODE_DISABLED"
expect "payments route absent by default" "$(code -X POST -H "X-Mozia-Api-Key: $REST_KEY" "$API/payments/create-intent")" "404"
printf '%s\n' 'Second-Admin-Pass-2026!' | php artisan mozia:bootstrap-admin --name=Second --email=second@mozq-install.dev --password-stdin >> "$W/commands.log" 2>&1
expect "second bootstrap refused: exit / platform admins" "$([ $? != 0 ] && echo nonzero) $(dbq $DB 'select count(*) from users where is_super_admin')" "nonzero 1"
for _ in $(seq 1 30); do [ "$(dbq $DB 'select count(*) from jobs')" = 0 ] && break; sleep 1; done
expect "jobs drained / failed_jobs" "$(dbq $DB 'select count(*) from jobs') $(dbq $DB 'select count(*) from failed_jobs')" "0 0"
expect "local disk holds the uploaded file" "$([ "$(find storage/app/private -type f ! -name .gitignore | wc -l)" -ge 1 ] && echo yes)" "yes"

section "production-smoke.sh (the existing PROD-02 probe)"
expect_cmd "scripts/production-smoke.sh" 0 env MOZIA_SMOKE_PORT=$((PORT + 1)) ./scripts/production-smoke.sh

stop
finish
