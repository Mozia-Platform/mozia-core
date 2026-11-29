#!/usr/bin/env bash
#
# QA-01 — disposable integration environment.
#
# Brings up a Laravel application process, a queue worker and a real WebSocket server
# against real PostgreSQL, Redis and MinIO, runs the integration suite against them over
# HTTP, and tears everything down again. Every step has a timeout, every failure dumps
# redacted diagnostics, and the destructive steps refuse to run against anything that has
# not declared itself an integration database.
#
# Usage:
#   scripts/integration.sh up        # start backing services via docker compose (optional)
#   scripts/integration.sh down      # stop them
#   scripts/integration.sh run       # prepare, start processes, run the suite, stop
#   scripts/integration.sh e2e [proj] # build assets, then run the Playwright suite
#   scripts/integration.sh diagnose  # dump redacted logs from the last run
#
# In GitHub Actions the backing services come from the job's `services:` block, so CI
# calls `run` without ever calling `up`.

set -Eeuo pipefail

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.integration.yml"
ENV_FILE=".env.integration"
RUN_DIR="storage/integration"
PID_DIR="$RUN_DIR/pids"

# Timeouts, in seconds. Nothing in this script waits forever.
READY_TIMEOUT="${MOZIA_INTEGRATION_READY_TIMEOUT:-90}"
SUITE_TIMEOUT="${MOZIA_INTEGRATION_SUITE_TIMEOUT:-900}"

# Pinned exactly. QA-03 browser tests run against this version and the browser build it
# ships with; it is installed at run time rather than pinned in package.json.
PLAYWRIGHT_VERSION="${PLAYWRIGHT_VERSION:-1.49.1}"

log()  { printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

# ---------------------------------------------------------------------------
# Secret redaction
# ---------------------------------------------------------------------------
# Diagnostics are uploaded as CI artifacts, so anything printed here is published.
# Values are redacted by key name, which catches them wherever they appear -- in a log
# line, a stack frame, a query, or an echoed environment.
redact() {
    sed -E \
        -e 's/(APP_KEY|DB_PASSWORD|REDIS_PASSWORD|AWS_SECRET_ACCESS_KEY|AWS_ACCESS_KEY_ID|REVERB_APP_SECRET|REVERB_APP_KEY|STRIPE_[A-Z_]*|MOZIA_CLOUD_TOKEN|.*_SECRET|.*_TOKEN|.*PASSWORD.*)([=:"'"'"' ]+)[^[:space:]"'"'"',}]+/\1\2***REDACTED***/g' \
        -e 's/(mz_[a-z]+_)[A-Za-z0-9]{6,}/\1***REDACTED***/g' \
        -e 's/(Bearer |Basic )[A-Za-z0-9._~+\/=-]{8,}/\1***REDACTED***/g'
}

# ---------------------------------------------------------------------------
# Safety: never point destructive steps at a database that is not disposable
# ---------------------------------------------------------------------------
assert_disposable_target() {
    local marker db
    marker="$(env_value MOZIA_INTEGRATION)"
    db="$(env_value DB_DATABASE)"

    [ "$marker" = "true" ] \
        || fail "$ENV_FILE does not set MOZIA_INTEGRATION=true. This suite truncates its database; it will not run against an environment that has not declared itself disposable."

    case "$db" in
        *integration*|*test*) : ;;
        *) fail "DB_DATABASE='$db' does not look like an integration database (expected a name containing 'integration' or 'test'). Refusing to migrate or truncate it." ;;
    esac
}

env_value() {
    grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"'"'"'' || true
}

# The database service for DB_CONNECTION: postgres (the default, no profile), or the MySQL
# family's service, which is also its compose profile. INTEGRATION_DB_SERVICE=mariadb1011
# picks MariaDB 10.11 instead of 11.4.
db_service() {
    case "$(env_value DB_CONNECTION)" in
        ''|pgsql) echo postgres ;;
        mysql)    echo mysql ;;
        mariadb)
            local s; s="$(env_value INTEGRATION_DB_SERVICE)"
            case "${s:-mariadb}" in
                mariadb|mariadb1011) echo "${s:-mariadb}" ;;
                *) fail "INTEGRATION_DB_SERVICE='$s' is not mariadb or mariadb1011" ;;
            esac ;;
        *)        fail "DB_CONNECTION='$(env_value DB_CONNECTION)' is not pgsql, mysql or mariadb" ;;
    esac
}

compose() {
    local service; service="$(db_service)"
    if [ "$service" = postgres ]; then
        docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" "$@"
    else
        docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" --profile "$service" "$@"
    fi
}

ensure_env_file() {
    if [ ! -f "$ENV_FILE" ]; then
        cp .env.integration.example "$ENV_FILE"
        log "Created $ENV_FILE from .env.integration.example"
    fi
    if grep -Eq '^APP_KEY=$' "$ENV_FILE"; then
        local key tmp
        key="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
        tmp="$(mktemp)"
        sed "s|^APP_KEY=$|APP_KEY=$key|" "$ENV_FILE" > "$tmp"
        mv "$tmp" "$ENV_FILE"
        log "Generated APP_KEY"
    fi
}

artisan() { php artisan --env=integration "$@"; }

# Wait for a condition, printing nothing until it either succeeds or runs out of time.
wait_for() {
    local label="$1"; shift
    local deadline=$(( SECONDS + READY_TIMEOUT ))
    until "$@" >/dev/null 2>&1; do
        if [ "$SECONDS" -ge "$deadline" ]; then
            printf 'TIMEOUT: %s did not become ready within %ss\n' "$label" "$READY_TIMEOUT" >&2
            printf 'Last attempt said:\n' >&2
            "$@" 2>&1 | redact | tail -n 20 >&2 || true
            return 1
        fi
        sleep 1
    done
    log "ready: $label"
}

# ---------------------------------------------------------------------------
# Commands
# ---------------------------------------------------------------------------
cmd_up() {
    command -v docker >/dev/null 2>&1 || fail "docker is required for 'up'. In CI the services come from the workflow instead; on a machine without Docker, point $ENV_FILE at services you already run."
    ensure_env_file
    log "Starting backing services"
    if [ "$(db_service)" = postgres ]; then
        compose up -d --wait
    else
        # Only the configured database: postgres has no profile and would start too.
        compose up -d --wait "$(db_service)" redis s3
    fi
    compose ps
}

cmd_down() {
    if command -v docker >/dev/null 2>&1 && [ -f "$ENV_FILE" ]; then
        log "Stopping backing services"
        # -v: the stack is disposable, and leftover volumes are how a fresh environment
        # quietly stops being fresh.
        compose down -v --remove-orphans || true
    fi
}

prepare() {
    ensure_env_file
    assert_disposable_target
    db_service >/dev/null   # refuses an unsupported DB_CONNECTION here, not inside $(...)

    mkdir -p "$PID_DIR" "$RUN_DIR/logs"
    rm -f "$RUN_DIR"/logs/*.log

    log "Waiting for backing services"
    # Values are passed as arguments rather than read from the env file inside PHP:
    # parse_ini_file() chokes on a generated `APP_KEY=base64:...==` line and returns
    # false, which turned every probe into a silent, permanent failure.
    # PDO names the MySQL and MariaDB driver "mysql".
    local driver=pgsql
    [ "$(db_service)" = postgres ] || driver=mysql
    wait_for "$(db_service)" php -r '
        new PDO("{$argv[6]}:host={$argv[1]};port={$argv[2]};dbname={$argv[3]}", $argv[4], $argv[5]);
    ' "$(env_value DB_HOST)" "$(env_value DB_PORT)" "$(env_value DB_DATABASE)" \
      "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" "$driver"

    wait_for "redis" php -r '
        $s = @stream_socket_client("tcp://{$argv[1]}:{$argv[2]}", $n, $m, 2);
        if (! $s) { exit(1); }
        fwrite($s, "PING\r\n");
        exit(str_contains((string) fgets($s), "PONG") ? 0 : 1);
    ' "$(env_value REDIS_HOST)" "$(env_value REDIS_PORT)"
    # Only wait for object storage when the application is actually configured to use
    # it. A local run against the filesystem disk has nothing to wait for, and waiting
    # anyway is how a developer concludes the environment is broken when it is not.
    if [ "$(env_value FILESYSTEM_DISK)" = "s3" ]; then
        wait_for "object storage" curl -s -o /dev/null -m 3 "$(env_value AWS_ENDPOINT)/"
    else
        log "skipping: object storage (FILESYSTEM_DISK=$(env_value FILESYSTEM_DISK), not s3)"
    fi

    log "Migrating (fresh)"
    artisan migrate:fresh --force

    if [ "$(env_value FILESYSTEM_DISK)" = "s3" ]; then
        log "Ensuring the object storage bucket exists"
        artisan mozia:ensure-bucket
    fi
}

start_processes() {
    local base_url port
    base_url="$(env_value MOZIA_INTEGRATION_BASE_URL)"
    port="${base_url##*:}"

    log "Starting application on port $port"
    php artisan --env=integration serve --host=127.0.0.1 --port="$port" \
        > "$RUN_DIR/logs/serve.log" 2>&1 &
    echo $! > "$PID_DIR/serve.pid"

    log "Starting queue worker (realtime broadcasts are queued)"
    php artisan --env=integration queue:work redis --queue=realtime,default --tries=1 --sleep=0.2 \
        > "$RUN_DIR/logs/queue.log" 2>&1 &
    echo $! > "$PID_DIR/queue.pid"

    log "Starting WebSocket server"
    php artisan --env=integration reverb:start --host=127.0.0.1 --port="$(env_value REVERB_SERVER_PORT)" \
        > "$RUN_DIR/logs/reverb.log" 2>&1 &
    echo $! > "$PID_DIR/reverb.pid"

    wait_for "http" curl -fsS -o /dev/null "$base_url/up"

    # Every capability this stack claims has to be servable before a suite asserts
    # anything about it. A claimed-but-undeliverable capability exits non-zero here
    # rather than turning into a confusing test failure later.
    log "Checking deployment capabilities"
    artisan mozia:deployment-check
    # A plain GET to the upgrade endpoint is not a successful request, so probe the
    # listener itself rather than asking curl for a 2xx that will never come.
    wait_for "websocket" php -r '
        $s = @stream_socket_client("tcp://127.0.0.1:{$argv[1]}", $n, $m, 2);
        exit($s ? 0 : 1);
    ' "$(env_value REVERB_SERVER_PORT)"
    # The worker has no port to probe; assert the process is alive rather than assuming.
    kill -0 "$(cat "$PID_DIR/queue.pid")" 2>/dev/null || fail "queue worker died during startup; see $RUN_DIR/logs/queue.log"
    log "ready: queue worker"
}

stop_processes() {
    [ -d "$PID_DIR" ] || return 0
    for pidfile in "$PID_DIR"/*.pid; do
        [ -f "$pidfile" ] || continue
        local pid; pid="$(cat "$pidfile")"
        if kill -0 "$pid" 2>/dev/null; then
            kill "$pid" 2>/dev/null || true
            # Give it a moment, then insist.
            ( sleep 5; kill -9 "$pid" 2>/dev/null || true ) &
        fi
        rm -f "$pidfile"
    done
    wait 2>/dev/null || true
}

# QA-03 — the browser suite needs built frontend assets, because `artisan serve` has no
# Vite dev server in front of it and the Inertia pages resolve through the manifest.
cmd_e2e() {
    local project="${1:-full}"

    trap 'status=$?; log "Tearing down"; stop_processes; if [ "$status" -ne 0 ]; then cmd_diagnose; fi; exit $status' EXIT

    prepare

    # Playwright is installed at run time, not declared in package.json. Adding it
    # there rewrote package-lock.json in a way `npm ci` could not install on the CI
    # runner -- optional peer dependencies resolved differently under this machine's npm
    # than under the runner's -- and took every other job down with it. Pinned here
    # instead, where it affects nothing else.
    if [ ! -d node_modules/@playwright/test ]; then
        log "Installing Playwright $PLAYWRIGHT_VERSION (not saved to package.json)"
        npm install --no-save --no-audit --no-fund "@playwright/test@$PLAYWRIGHT_VERSION"
    fi

    if [ ! -f public/build/manifest.json ]; then
        log "Building frontend assets"
        npm run build
    else
        log "Frontend assets already built"
    fi

    start_processes

    # The suite has no default target (tests/E2E/base-url.ts): hand it the one this script serves.
    export MOZIA_INTEGRATION_BASE_URL
    MOZIA_INTEGRATION_BASE_URL="$(env_value MOZIA_INTEGRATION_BASE_URL)"

    log "Running the Playwright '$project' project"
    set +e
    if command -v timeout >/dev/null 2>&1; then
        timeout --preserve-status "$SUITE_TIMEOUT" npx playwright test --project="$project"
    else
        printf 'NOTE: `timeout` not available; running the suite without a hard cap.\n'
        npx playwright test --project="$project"
    fi
    local status=$?
    set -e

    if [ "$status" -ne 0 ]; then
        log "The Playwright '$project' project FAILED (exit $status)"
        return "$status"
    fi

    log "The Playwright '$project' project passed"
}

cmd_diagnose() {
    printf '\n===================== integration diagnostics =====================\n'
    if [ -d storage/e2e/artifacts ]; then
        printf '\n----- playwright artifacts -----\n'
        find storage/e2e/artifacts -maxdepth 2 -type f | head -n 40
    fi
    for log_file in "$RUN_DIR"/logs/*.log storage/logs/laravel.log; do
        [ -f "$log_file" ] || continue
        printf '\n----- %s (last 120 lines, redacted) -----\n' "$log_file"
        tail -n 120 "$log_file" | redact
    done
    if command -v docker >/dev/null 2>&1 && [ -f "$ENV_FILE" ]; then
        printf '\n----- docker compose ps -----\n'
        compose ps 2>/dev/null || true
        for service in "$(db_service)" redis s3; do
            printf '\n----- %s (last 50 lines, redacted) -----\n' "$service"
            compose logs --tail 50 "$service" 2>/dev/null | redact || true
        done
    fi
    printf '\n===================================================================\n'
}

cmd_run() {
    local config="${1:-phpunit.integration.xml}"
    local label="${2:-integration}"

    trap 'status=$?; log "Tearing down"; stop_processes; if [ "$status" -ne 0 ]; then cmd_diagnose; fi; exit $status' EXIT

    prepare
    start_processes

    log "Running the $label suite"
    set +e
    # `timeout` is not POSIX-guaranteed on macOS; fall back to running without it rather
    # than skipping the suite, and say so.
    if command -v timeout >/dev/null 2>&1; then
        timeout --preserve-status "$SUITE_TIMEOUT" \
            php -d memory_limit=2G vendor/bin/pest --configuration="$config" --colors=always
    else
        printf 'NOTE: `timeout` not available; running the suite without a hard cap.\n'
        php -d memory_limit=2G vendor/bin/pest --configuration="$config" --colors=always
    fi
    local status=$?
    set -e

    if [ "$status" -ne 0 ]; then
        log "The $label suite FAILED (exit $status)"
        return "$status"
    fi

    log "The $label suite passed"
}

case "${1:-run}" in
    up)       cmd_up ;;
    down)     cmd_down ;;
    run)      cmd_run ;;
    e2e)      cmd_e2e "${2:-full}" ;;
    diagnose) cmd_diagnose ;;
    *)        fail "Unknown command '${1}'. Use: up | down | run | e2e | diagnose" ;;
esac
