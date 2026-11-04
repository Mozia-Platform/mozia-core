#!/bin/sh
set -eu

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.staging.yml"
ENV_FILE=".env.staging"

log() {
    printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"
}

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

compose() {
    docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" "$@"
}

read_env() {
    key="$1"
    awk -F= -v key="$key" '$1 == key { print $2 }' "$ENV_FILE" | tail -n 1
}

assert_container_healthy() {
    service_name="$1"
    container_id="$(compose ps -q "$service_name" 2>/dev/null || true)"
    [ -n "$container_id" ] || fail "Service is not running: $service_name"

    status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$container_id" 2>/dev/null || true)"
    [ "$status" = "healthy" ] || [ "$status" = "running" ] || fail "Service unhealthy: $service_name ($status)"
    printf '  - %s: %s\n' "$service_name" "$status"
}

APP_PORT="$(read_env STAGING_APP_PORT)"
MAILPIT_PORT="$(read_env STAGING_MAILPIT_WEB_PORT)"

[ -f "$ENV_FILE" ] || fail "Missing $ENV_FILE. Run ./scripts/staging-up.sh first."

log "Checking container health"
assert_container_healthy postgres
assert_container_healthy redis
assert_container_healthy s3
assert_container_healthy mailpit
assert_container_healthy app
assert_container_healthy worker-default
assert_container_healthy worker-realtime
assert_container_healthy scheduler

log "Checking HTTP health endpoints"
curl -fsS "http://localhost:${APP_PORT}/healthz" >/dev/null
curl -fsS "http://localhost:${APP_PORT}/up" >/dev/null
curl -fsS "http://localhost:${MAILPIT_PORT}/api/v1/info" >/dev/null
printf '  - app /healthz and /up reachable\n'
printf '  - Mailpit API reachable\n'

log "Checking migrations status"
compose exec -T app php artisan migrate:status --no-interaction >/dev/null
printf '  - migrate:status succeeded\n'

log "Checking default cache and object storage round-trip"
compose exec -T app php <<'PHP' || fail "Cache and object storage round-trip failed"
<?php
require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

$cacheKey = 'staging-smoke:'.bin2hex(random_bytes(4));
Cache::put($cacheKey, 'ok', 60);
if (Cache::get($cacheKey) !== 'ok') {
    fwrite(STDERR, "Cache round-trip failed\n");
    exit(1);
}
Cache::forget($cacheKey);

$disk = config('filesystems.default');
$path = 'staging-smoke/'.bin2hex(random_bytes(4)).'.txt';
Storage::disk($disk)->put($path, 'ok');

if (! Storage::disk($disk)->exists($path)) {
    fwrite(STDERR, "Object storage write failed\n");
    exit(1);
}

Storage::disk($disk)->delete($path);

echo "cache+storage ok\n";
PHP

log "Checking queue backlogs are inspectable"
compose exec -T redis redis-cli LLEN queues:default >/dev/null
compose exec -T redis redis-cli LLEN "queues:$(read_env REALTIME_QUEUE)" >/dev/null
printf '  - Redis queue lengths are readable\n'

log "Smoke check complete"
printf '\nPASS: local staging stack is booted and operational.\n'
