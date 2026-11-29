#!/usr/bin/env bash
#
# Upload gateway acceptance (REL-09B): the image's docker/nginx.conf server block and
# docker/php.ini, served by a disposable nginx + php-fpm on 127.0.0.1, as user processes.
#
# Contract: a file of up to 50 MiB (52,428,800 bytes) is accepted; a larger file is a
# JSON 422 from the application; a body over 64 MiB is a JSON 413 from nginx; no
# credentials is a 401. This qualifies nginx + php-fpm only -- not Apache, not a TLS proxy.
#
# MOZQ_DB_ENGINE=pgsql (default) | mysql | mariadb selects the database (see lib.sh).

MOZQ_GATE=GATEWAY MOZQ_ENGINES="pgsql mysql mariadb"
source "$(dirname "$0")/lib.sh"

DB=mozq_gw PORT=${MOZQ_GW_PORT:-18880} FPM_PORT=${MOZQ_FPM_PORT:-19000}
NGINX=${MOZQ_NGINX:-$(command -v nginx)}
FPM=${MOZQ_PHP_FPM:-$(command -v php-fpm || echo /usr/local/sbin/php-fpm)}
[ -x "$NGINX" ] && [ -x "$FPM" ] || { echo "nginx or php-fpm not found (set MOZQ_NGINX / MOZQ_PHP_FPM)" >&2; exit 2; }
NGINX_ETC=$(dirname "$("$NGINX" -V 2>&1 | grep -o -- '--conf-path=[^ ]*' | cut -d= -f2)")
G=$W/gw; rm -rf "$G"; mkdir -p "$G/tmp" "$G/files"
stop() { [ -f "$G/nginx.pid" ] && kill "$(cat "$G/nginx.pid")" 2>/dev/null; [ -f "$G/fpm.pid" ] && kill "$(cat "$G/fpm.pid")" 2>/dev/null; }
trap 'stop; sleep 1; dropdbs $DB; rm -rf "$G/files" "$G/tmp" "$W/st" "$W/fixture.json" "$W/key"' EXIT
port_free $PORT; port_free $FPM_PORT
newdb $DB; newstorage "$W/st"; newkey "$W/key"
cp "$REPO/docker/php.ini" "$W/ini/99-mozia-docker.ini"

export APP_ENV=local APP_DEBUG=false APP_URL=http://127.0.0.1:$PORT APP_KEY="$(cat "$W/key")" \
    DB_CONNECTION="$MOZQ_DB_ENGINE" DB_HOST="$DBHOST" DB_PORT="$DBPORT" DB_DATABASE=$DB DB_USERNAME="$DBADMIN" DB_PASSWORD="$DBADMINPASS" \
    LARAVEL_STORAGE_PATH="$W/st" CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync BROADCAST_CONNECTION=log \
    FILESYSTEM_DISK=local LOG_CHANNEL=single
(cd "$REPO" && php artisan migrate --force -q)
expect "fixture" "$(cd "$REPO" && FIXTURE_OUT="$W/fixture.json" php artisan tinker --execute "require '$QDIR/fixtures/realtime.php';" 2>&1 | tail -1)" "fixture ok"
APP=$(json_get "$W/fixture.json" app_id); MK=$(json_get "$W/fixture.json" master_key)

cat > "$G/fpm.conf" <<CONF
[global]
pid = $G/fpm.pid
error_log = $G/fpm.log
daemonize = yes
[www]
listen = 127.0.0.1:$FPM_PORT
pm = static
pm.max_children = 2
clear_env = no
CONF
"$FPM" -y "$G/fpm.conf" 2>> "$G/fpm.log"
SERVER=$(sed -e "s#listen 80;#listen 127.0.0.1:$PORT;#" -e "s#root /var/www/html/public;#root $REPO/public;#" \
    -e "s#fastcgi_pass 127.0.0.1:9000;#fastcgi_pass 127.0.0.1:$FPM_PORT;#" "$REPO/docker/nginx.conf")
expect "docker/nginx.conf adapted (listen, root, fastcgi_pass)" "$(echo "$SERVER" | grep -cE "listen 127.0.0.1:$PORT;|root $REPO/public;|fastcgi_pass 127.0.0.1:$FPM_PORT;")" "3"
cat > "$G/nginx.conf" <<CONF
pid $G/nginx.pid;
error_log $G/nginx-error.log;
events {}
http {
  include $NGINX_ETC/mime.types;
  access_log $G/access.log;
  client_body_temp_path $G/tmp/body; fastcgi_temp_path $G/tmp/fcgi; proxy_temp_path $G/tmp/proxy; uwsgi_temp_path $G/tmp/uwsgi; scgi_temp_path $G/tmp/scgi;
  # docker/nginx.conf includes fastcgi_params relative to the nginx prefix.
$SERVER
}
CONF
cp "$NGINX_ETC/fastcgi_params" "$G/fastcgi_params"
expect "nginx -t" "$("$NGINX" -t -p "$G" -c "$G/nginx.conf" 2>&1 | grep -c 'test is successful')" "1"
"$NGINX" -p "$G" -c "$G/nginx.conf" 2>> "$G/nginx-start.log"
wait_http "http://127.0.0.1:$PORT/up"
log "nginx $("$NGINX" -v 2>&1 | cut -d/ -f2), php-fpm $("$FPM" -v | head -1 | cut -d' ' -f2)"
expect "/up through nginx" "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/up")" "200"

mk() { head -c "$2" /dev/zero > "$G/files/$1"; }
mk 2MiB.bin $((2 * 1024 * 1024)); mk 49MiB.bin $((49 * 1024 * 1024)); mk 50MiB-exact.bin 52428800
mk 51MiB.bin $((51 * 1024 * 1024)); mk 60MiB.bin $((60 * 1024 * 1024)); mk 70MiB.bin $((70 * 1024 * 1024))
# up <file> [curl args] -> "<status> <code field>"
up() {
    local f=$1; shift
    local s; s=$(curl -s -o "$G/resp.json" -w '%{http_code}' -H 'Accept: application/json' "$@" \
        -F "file=@$G/files/$f;type=application/octet-stream" "http://127.0.0.1:$PORT/api/apps/$APP/files")
    echo "$s $(json_get "$G/resp.json" code 2>/dev/null)"
}
section "Uploads through nginx + php-fpm"
expect "2 MiB" "$(up 2MiB.bin -H "X-Mozia-App-Key: $MK")" "201 "
expect "49 MiB" "$(up 49MiB.bin -H "X-Mozia-App-Key: $MK")" "201 "
expect "exactly 50 MiB (52,428,800 bytes)" "$(up 50MiB-exact.bin -H "X-Mozia-App-Key: $MK")" "201 "
expect "51 MiB: application refuses" "$(up 51MiB.bin -H "X-Mozia-App-Key: $MK")" "422 VALIDATION_ERROR"
expect "60 MiB: application refuses" "$(up 60MiB.bin -H "X-Mozia-App-Key: $MK")" "422 VALIDATION_ERROR"
expect "70 MiB: gateway refuses as JSON" "$(up 70MiB.bin -H "X-Mozia-App-Key: $MK")" "413 PAYLOAD_TOO_LARGE"
expect "no credentials" "$(up 2MiB.bin)" "401 UNAUTHENTICATED"
if [ "$MOZQ_DB_ENGINE" = pgsql ]; then sizes="select string_agg(size::text, ',' order by size) from files"
else sizes="select group_concat(size order by size separator ',') from files"; fi
expect "stored sizes" "$(dbq $DB "$sizes")" "2097152,51380224,52428800"
expect "objects on disk" "$(find "$W/st/app" -type f ! -name .gitignore | wc -l | tr -d ' ')" "3"

finish
