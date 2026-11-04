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

require_command() {
    command -v "$1" >/dev/null 2>&1 || fail "Required command not found: $1"
}

ensure_env_file() {
    if [ ! -f "$ENV_FILE" ]; then
        cp .env.staging.example "$ENV_FILE"
        log "Created $ENV_FILE from .env.staging.example"
    fi
}

ensure_app_key() {
    if grep -Eq '^APP_KEY=$' "$ENV_FILE"; then
        require_command openssl
        app_key="base64:$(openssl rand -base64 32 | tr -d '\n')"
        tmp_file="$(mktemp)"
        sed "s|^APP_KEY=$|APP_KEY=$app_key|" "$ENV_FILE" > "$tmp_file"
        mv "$tmp_file" "$ENV_FILE"
        log "Generated APP_KEY in $ENV_FILE"
    fi
}

wait_for_service() {
    service_name="$1"
    timeout_seconds="${2:-180}"
    waited=0

    while [ "$waited" -lt "$timeout_seconds" ]; do
        container_id="$(compose ps -q "$service_name" 2>/dev/null || true)"
        if [ -n "$container_id" ]; then
            status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$container_id" 2>/dev/null || true)"
            if [ "$status" = "healthy" ] || [ "$status" = "running" ]; then
                log "$service_name is $status"
                return 0
            fi
        fi

        sleep 2
        waited=$((waited + 2))
    done

    fail "Timed out waiting for service: $service_name"
}

ensure_env_file
ensure_app_key

log "Building and starting staging dependencies"
compose up -d postgres redis s3 mailpit

wait_for_service postgres
wait_for_service redis
wait_for_service s3
wait_for_service mailpit

log "Starting app, workers, and scheduler"
compose up -d --build app worker-default worker-realtime scheduler

wait_for_service app
wait_for_service worker-default
wait_for_service worker-realtime
wait_for_service scheduler

# After the app is up, not before: this runs inside that container. The `mc` bootstrap
# image went the same way as the MinIO server image, so the bucket is created through the
# application's own S3 configuration -- which also proves the credentials and endpoint
# before anything else uses them.
log "Ensuring object storage bucket exists"
compose exec -T app php artisan mozia:ensure-bucket --no-interaction >/dev/null

log "Running database migrations"
compose exec -T app php artisan migrate --force --no-interaction

log "Staging stack is ready"
printf '\n'
printf 'App URL:        http://localhost:%s\n' "$(awk -F= '/^STAGING_APP_PORT=/{print $2}' "$ENV_FILE" | tail -n 1)"
printf 'Mailpit UI:     http://localhost:%s\n' "$(awk -F= '/^STAGING_MAILPIT_WEB_PORT=/{print $2}' "$ENV_FILE" | tail -n 1)"
printf 'MinIO Console:  http://localhost:%s\n' "$(awk -F= '/^STAGING_MINIO_CONSOLE_PORT=/{print $2}' "$ENV_FILE" | tail -n 1)"
printf '\n'
printf 'Next:\n'
printf '  ./scripts/staging-smoke.sh\n'
