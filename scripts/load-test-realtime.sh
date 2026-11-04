#!/bin/sh
set -eu

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.staging.yml"
ENV_FILE=".env.staging"

usage() {
    cat <<'TXT'
Usage:
  ./scripts/load-test-realtime.sh <tier>

Tiers:
  tier1    50 connections / 200 subscriptions / 20 writes per second / 1 minute
  tier2    250 connections / 2000 subscriptions / 50 writes per second / 3 minutes
  tier3    1000 connections / 10000 subscriptions / 100 writes per second / 3 minutes

Required environment variables:
  MOZIA_APP_ID
  MOZIA_API_KEY
Optional environment variables:
  MOZIA_COLLECTION_ID  # collection id; if omitted a dedicated realtime_load_test collection is created/used
TXT
}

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

app_port() {
    port="$(read_env STAGING_APP_PORT)"
    if [ -z "$port" ]; then
        port=8080
    fi
    printf '%s' "$port"
}

app_base_url() {
    printf 'http://localhost:%s' "$(app_port)"
}

resolve_collection_reference() {
    collection_ref="$1"

    case "$collection_ref" in
        ''|*[!0-9]*)
            printf '%s' "$collection_ref"
            return 0
            ;;
    esac

    db_user="$(read_env POSTGRES_USER)"
    db_name="$(read_env POSTGRES_DB)"

    collection_name="$(
        compose exec -T postgres psql -U "$db_user" -d "$db_name" -Atc \
            "select name from collections where app_id = ${MOZIA_APP_ID} and id = ${collection_ref} limit 1;"
    )"

    [ -n "$collection_name" ] || fail "Could not resolve collection id ${collection_ref} for app ${MOZIA_APP_ID}"

    printf '%s' "$collection_name"
}

ensure_load_test_collection() {
    db_user="$(read_env POSTGRES_USER)"
    db_name="$(read_env POSTGRES_DB)"

    collection_row="$(
        compose exec -T postgres psql -U "$db_user" -d "$db_name" -Atc "
with upserted as (
    insert into collections (app_id, name, schema, created_at, updated_at)
    values (
        ${MOZIA_APP_ID},
        'realtime_load_test',
        jsonb_build_object(
            'strict', false,
            'fields', jsonb_build_array(
                jsonb_build_object('name', 'batch', 'type', 'number', 'required', true),
                jsonb_build_object('name', 'idx', 'type', 'number', 'required', true),
                jsonb_build_object('name', 'ts', 'type', 'number', 'required', true)
            )
        ),
        now(),
        now()
    )
    on conflict (app_id, name) do update
        set schema = excluded.schema,
            updated_at = now()
    returning id, name
)
select id || '|' || name from upserted
union all
select id || '|' || name from collections
where app_id = ${MOZIA_APP_ID} and name = 'realtime_load_test'
limit 1;
"
    )"

    [ -n "$collection_row" ] || fail "Could not create or resolve realtime_load_test collection for app ${MOZIA_APP_ID}"

    printf '%s' "$collection_row"
}

reset_load_test_records() {
    collection_id="$1"
    db_user="$(read_env POSTGRES_USER)"
    db_name="$(read_env POSTGRES_DB)"

    compose exec -T postgres psql -U "$db_user" -d "$db_name" -c \
        "delete from records where app_id = ${MOZIA_APP_ID} and collection_id = ${collection_id};" >/dev/null
}

[ $# -ge 1 ] || {
    usage
    exit 1
}

[ -n "${MOZIA_APP_ID:-}" ] || fail "MOZIA_APP_ID is required"
[ -n "${MOZIA_API_KEY:-}" ] || fail "MOZIA_API_KEY is required"
tier="$1"

case "$tier" in
    tier1)
        connections=50
        subscriptions=200
        writes_per_second=20
        duration=60
        ;;
    tier2)
        connections=250
        subscriptions=2000
        writes_per_second=50
        duration=180
        ;;
    tier3)
        connections=1000
        subscriptions=10000
        writes_per_second=100
        duration=180
        ;;
    *)
        usage
        fail "Unknown tier: $tier"
        ;;
esac

mkdir -p storage/logs
timestamp="$(date '+%Y%m%d-%H%M%S')"
output_file="storage/logs/realtime-load-${tier}-${timestamp}.log"

log "Running realtime load test ${tier}"
printf 'Connections: %s\nSubscriptions: %s\nWrites/sec: %s\nDuration: %s minute(s)\n' \
    "$connections" "$subscriptions" "$writes_per_second" "$((duration / 60))"

base_url="$(app_base_url)"

if [ -n "${MOZIA_COLLECTION_ID:-}" ]; then
    collection_name="$(resolve_collection_reference "$MOZIA_COLLECTION_ID")"
else
    collection_row="$(ensure_load_test_collection)"
    MOZIA_COLLECTION_ID="${collection_row%%|*}"
    collection_name="${collection_row#*|}"
fi

reset_load_test_records "$MOZIA_COLLECTION_ID"

MOZIA_APP_ID="$MOZIA_APP_ID" \
MOZIA_API_KEY="$MOZIA_API_KEY" \
MOZIA_COLLECTION_ID="$MOZIA_COLLECTION_ID" \
MOZIA_COLLECTION_NAME="$collection_name" \
MOZIA_BASE_URL="$base_url" \
php scripts/load-test-realtime.php \
    --connections="$connections" \
    --subscriptions="$subscriptions" \
    --writes-per-second="$writes_per_second" \
    --duration="$duration" \
    --base-url="$base_url" \
    --collection-id="$MOZIA_COLLECTION_ID" \
    --collection-name="$collection_name" | tee "$output_file"

log "Realtime load test output saved to $output_file"
