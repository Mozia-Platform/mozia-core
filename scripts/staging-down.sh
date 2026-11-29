#!/bin/sh
set -eu

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.staging.yml"
ENV_FILE=".env.staging"

with_volumes="false"

if [ "${1:-}" = "--volumes" ]; then
    with_volumes="true"
fi

compose() {
    docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" "$@"
}

# The MySQL-family services sit behind compose profiles (mysql, mariadb, mariadb1011);
# enabling them all here stops whichever one staging-up.sh started.
export COMPOSE_PROFILES="${COMPOSE_PROFILES:+$COMPOSE_PROFILES,}mysql,mariadb,mariadb1011"

printf '[%s] Stopping local staging stack\n' "$(date '+%H:%M:%S')"

if [ "$with_volumes" = "true" ]; then
    printf '[%s] Removing containers, networks, and named volumes\n' "$(date '+%H:%M:%S')"
    compose down --remove-orphans --volumes
else
    compose down --remove-orphans
fi

printf '[%s] Done\n' "$(date '+%H:%M:%S')"
