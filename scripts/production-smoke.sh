#!/usr/bin/env bash
#
# PROD-02 — does a production-shaped install actually serve?
#
# Boots the application the way a deployment does, then asks it the questions that
# distinguish "the process started" from "the deployment works": does it answer HTTP,
# does it refuse what it should refuse, and does it tell a realtime client the truth
# about what this deployment can do.
#
# Usage: scripts/production-smoke.sh [--expect-realtime-unavailable]
#
# Assumes the environment is already configured (migrated database, .env in place) --
# the CI job does that, and so does a real deployment.
#
# `--expect-realtime-unavailable` probes /realtime/subscribe, which needs a real app and
# a real key, so that run WRITES to the database: a user, an app, a collection and a
# master key. It deletes them again on the way out, including on failure. Because a
# master key bypasses the collection gate and field visibility entirely, the seeding is
# refused unless MOZIA_SMOKE_ALLOW_SEEDING=1 is set -- deliberately, so that nobody runs
# the probe against a production database by reflex.

set -Eeuo pipefail

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

PORT="${MOZIA_SMOKE_PORT:-8099}"
BASE="http://127.0.0.1:${PORT}"
EXPECT_REALTIME_UNAVAILABLE=0
LOG="$(mktemp)"

[ "${1:-}" = "--expect-realtime-unavailable" ] && EXPECT_REALTIME_UNAVAILABLE=1

log()  { printf '\n[smoke] %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }

# Set by the realtime probe so cleanup() can remove exactly what it inserted.
SEEDED_USER_ID=""
SEEDED_APP_ID=""
REALTIME_BODY=""

unseed() {
    [ -n "$SEEDED_APP_ID" ] || return 0
    # Runs on the failure path too: a probe that aborts half way must not leave a live
    # master key behind. Errors here are reported, never swallowed -- a failed delete is
    # the one outcome an operator has to know about.
    php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $appId = (int) $argv[1];
        $userId = (int) $argv[2];
        $db = Illuminate\Support\Facades\DB::connection();
        $db->table("app_keys")->where("app_id", $appId)->delete();
        $db->table("collections")->where("app_id", $appId)->delete();
        $db->table("apps")->where("id", $appId)->delete();
        $db->table("users")->where("id", $userId)->delete();
    ' "$SEEDED_APP_ID" "$SEEDED_USER_ID" \
        && printf '\n[smoke] removed the seeded probe app (%s) and user (%s)\n' "$SEEDED_APP_ID" "$SEEDED_USER_ID" \
        || printf '\nWARNING: could not remove seeded probe rows -- app_id=%s user_id=%s. Delete them by hand; the app key is a master key.\n' "$SEEDED_APP_ID" "$SEEDED_USER_ID" >&2
    SEEDED_APP_ID=""
}

cleanup() {
    local status=$?
    unseed
    [ -n "$REALTIME_BODY" ] && rm -f "$REALTIME_BODY"
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
    if [ "$status" -ne 0 ]; then
        printf '\n----- server log -----\n'
        # The log can carry a DSN or a key in a stack trace, so it is redacted the same
        # way the integration diagnostics are.
        tail -n 80 "$LOG" | sed -E 's/((password|secret|token|key)[=:"'"'"' ]+)[^[:space:]"'"'"',}]+/\1***REDACTED***/Ig'
    fi
    rm -f "$LOG"
}
trap cleanup EXIT

log "Starting the application on port ${PORT}"
php artisan serve --host=127.0.0.1 --port="$PORT" > "$LOG" 2>&1 &
SERVER_PID=$!

for _ in $(seq 1 40); do
    if curl -fsS -o /dev/null "${BASE}/up" 2>/dev/null; then
        break
    fi
    kill -0 "$SERVER_PID" 2>/dev/null || fail "the server exited during startup"
    sleep 1
done

curl -fsS -o /dev/null "${BASE}/up" || fail "the health endpoint never answered"
log "ok: health endpoint"

status() { curl -s -o /dev/null -w '%{http_code}' "$@"; }

# An unauthenticated API call must be refused, not served and not 500. A deployment that
# answers 500 here is one where something is misconfigured deeply enough that the
# authentication middleware never ran.
code="$(status -H 'Accept: application/json' "${BASE}/api/apps/1/collections")"
case "$code" in
    401|403|404) log "ok: unauthenticated API refused (${code})" ;;
    *) fail "unauthenticated API answered ${code}" ;;
esac

# The dashboard redirects a signed-out visitor rather than rendering.
code="$(status -o /dev/null "${BASE}/dashboard")"
case "$code" in
    302|301) log "ok: dashboard redirects when signed out (${code})" ;;
    *) fail "dashboard answered ${code} when signed out" ;;
esac

# Debug output must not be reachable.
#
# Scraping a 404 body does not establish that: Laravel renders its ordinary 404 page
# whether or not debug is on, so the grep below passes with APP_DEBUG=true and proves
# nothing on its own -- mutation-tested, it did not fail. The assertion that discriminates
# reads the setting out of a booted application, from the same .env the server booted
# from, so it fails on exactly the misconfiguration this check exists to catch.
debug="$(php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo config("app.debug") ? "true" : "false";
' || true)"
[ "$debug" = "false" ] || fail "app.debug is '${debug}' -- a production deployment must have APP_DEBUG=false"
log "ok: app.debug is off"

# Secondary surface check: whatever the error page renders, it carries no trace.
body="$(curl -s "${BASE}/this-route-does-not-exist" || true)"
if printf '%s' "$body" | grep -qiE 'stack trace|vendor/laravel/framework|APP_KEY'; then
    fail "a 404 page leaked debug output"
fi
log "ok: no debug output on an unknown route"

if [ "$EXPECT_REALTIME_UNAVAILABLE" -eq 1 ]; then
    # The shared-hosting promise, asserted rather than assumed: subscribe refuses up
    # front instead of issuing a channel that can never carry an event.
    #
    # This needs a real app and a real key, because an unknown app id answers 404 at
    # route binding and never reaches the controller -- a 404 would "pass" an assertion
    # that only checks for "not 201" while proving nothing about the transport.
    [ "${MOZIA_SMOKE_ALLOW_SEEDING:-0}" = "1" ] || fail \
        "the realtime probe writes a throwaway app and a master key to ${DB_DATABASE:-the configured database}; re-run with MOZIA_SMOKE_ALLOW_SEEDING=1 if that database is disposable"

    log "Seeding a throwaway app for the realtime probe"
    SMOKE_KEY="$(php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $suffix = bin2hex(random_bytes(4));
        $userId = Illuminate\Support\Facades\DB::table("users")->insertGetId([
            "name" => "Smoke", "email" => "smoke+{$suffix}@prod-check.test",
            "password" => bcrypt("secret"), "created_at" => now(), "updated_at" => now(),
        ]);
        $appId = Illuminate\Support\Facades\DB::table("apps")->insertGetId([
            "name" => "Smoke App", "slug" => "smoke-{$suffix}", "owner_id" => $userId,
            "created_at" => now(), "updated_at" => now(),
        ]);
        Illuminate\Support\Facades\DB::table("collections")->insert([
            "app_id" => $appId, "name" => "smoke_notes",
            "app_user_permissions" => json_encode(["read" => true]),
            "created_at" => now(), "updated_at" => now(),
        ]);
        $key = "mz_master_".bin2hex(random_bytes(16));
        Illuminate\Support\Facades\DB::table("app_keys")->insert([
            "app_id" => $appId, "name" => "Smoke", "key_type" => "master_key",
            "key_value" => $key,
            "key_hash" => Modules\Apps\app\Models\AppKey::hashKeyValue($key),
            "scopes" => json_encode([]), "is_revoked" => false,
            "created_at" => now(), "updated_at" => now(),
        ]);
        echo $appId, " ", $userId, " ", $key;
    ')"

    SMOKE_APP_ID="$(printf '%s' "$SMOKE_KEY" | cut -d' ' -f1)"
    SMOKE_USER_ID="$(printf '%s' "$SMOKE_KEY" | cut -d' ' -f2)"
    SMOKE_APP_KEY="$(printf '%s' "$SMOKE_KEY" | cut -d' ' -f3)"

    [ -n "$SMOKE_APP_ID" ] || fail "could not seed an app for the realtime probe"

    # Registered before the probe runs, so an abort between here and the end still unseeds.
    SEEDED_APP_ID="$SMOKE_APP_ID"
    SEEDED_USER_ID="$SMOKE_USER_ID"

    REALTIME_BODY="$(mktemp)"

    # The key goes through a curl config file, not argv: on the shared hosting this
    # script is written for, `ps` is readable by every other account on the box.
    CURL_CONFIG="$(mktemp)"
    chmod 600 "$CURL_CONFIG"
    printf 'header = "X-Mozia-App-Key: %s"\n' "$SMOKE_APP_KEY" > "$CURL_CONFIG"

    response="$(curl -s -o "$REALTIME_BODY" -w '%{http_code}' --config "$CURL_CONFIG" \
        -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' \
        -H 'X-Connection-Id: smoke-conn' \
        -d '{"collection":"smoke_notes"}' \
        "${BASE}/api/apps/${SMOKE_APP_ID}/realtime/subscribe" || true)"
    rm -f "$CURL_CONFIG"

    [ "$response" = "503" ] || fail "realtime subscribe answered ${response}, expected 503 on a deployment with no transport"

    grep -q 'REALTIME_UNAVAILABLE' "$REALTIME_BODY" \
        || fail "the refusal did not carry REALTIME_UNAVAILABLE"

    grep -q '"channel"' "$REALTIME_BODY" \
        && fail "realtime subscribe returned a channel name"

    log "ok: realtime subscribe refused 503 REALTIME_UNAVAILABLE, no channel issued"
fi

log "PASS: the deployment serves."
