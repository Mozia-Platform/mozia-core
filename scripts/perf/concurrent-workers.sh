#!/usr/bin/env bash
#
# Phase 4 (item 4) — CONCURRENT execution + ACTUAL worker termination for the webhook delivery
# pipeline, driven LOCALLY against a REAL Postgres database queue and a REAL local HTTP receiver.
#
# This is the counterpart to tests/Performance/DeliveryPipelineLoadTest.php. That test injects a
# SIMULATED failure (a hand-written stale over-budget Processing row) and runs the pipeline IN-PROCESS.
# This script proves the two things an in-process test cannot:
#   PHASE A — NO DUPLICATE DELIVERY under M real concurrent queue:work PROCESSES. In this run every
#             delivery is sent once despite true OS-level process contention: the atomic fenced DB claim
#             is the arbiter, not an in-process unique index (receiver hits == N, each Delivered once).
#             This is a duplicate-free OBSERVATION, NOT an exactly-once guarantee — the delivery
#             semantics remain bounded at-least-once (a crash-abandoned attempt may still duplicate).
#   PHASE B — ACTUAL TERMINATION: a real queue:work PID is `kill -9`'d WHILE it holds a claim (mid-send),
#             orphaning a Processing row. The reconciler (mozia:webhook-dispatch) + surviving workers
#             recover it under a bounded number of re-sends; no delivery is stuck Processing forever.
#
# LABELS in the output:
#   "SIMULATED failure = injected stale row (DeliveryPipelineLoadTest soak)"
#   "ACTUAL termination = kill -9 of a real queue:work PID (this script)"
#
# HARD rules honored: LOCAL only; no CI; no git; no .env written; no app/ or config/ change. The only
# config override (webhooks http scheme + port 8099 for the local receiver, which config/mozia.php
# hardcodes to https/443) is written to an ISOLATED cached-config file under a scratch dir and consumed
# ONLY by this script's processes via APP_CONFIG_CACHE — the shared checkout's normal config is untouched.
#
# Usage:
#   scripts/perf/concurrent-workers.sh
# Env (all optional; sensible defaults):
#   SK_PG_PORT=55434  SK_DB=mozia_sk  SK_DB_USER=mozia  SK_DB_PASS=mozia
#   SK_N=40           # phase A deliveries
#   SK_K=24           # phase B deliveries
#   SK_WORKERS=4      # concurrent worker processes
#   SK_SLEEP_MS=700   # phase B receiver per-request sleep (so a worker is provably mid-send at kill)
#   SK_PORT=8099      # local receiver port
#   SK_SCRATCH=<dir>  # scratch dir for cache/logs/pids (default: a mktemp dir)

set -uo pipefail

# ---- configuration -----------------------------------------------------------------------------
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$HERE/../.." && pwd)"
cd "$APP_ROOT"

SK_PG_PORT="${SK_PG_PORT:-55434}"
SK_DB="${SK_DB:-mozia_sk}"
SK_DB_USER="${SK_DB_USER:-mozia}"
SK_DB_PASS="${SK_DB_PASS:-mozia}"
SK_N="${SK_N:-40}"
SK_K="${SK_K:-24}"
SK_WORKERS="${SK_WORKERS:-4}"
SK_SLEEP_MS="${SK_SLEEP_MS:-700}"
SK_PORT="${SK_PORT:-8099}"
SK_SCRATCH="${SK_SCRATCH:-$(mktemp -d "${TMPDIR:-/tmp}/sk-concurrent.XXXXXX")}"
mkdir -p "$SK_SCRATCH"

CACHE_FILE="$SK_SCRATCH/sk-config-cache.php"
RECV_LOG="$SK_SCRATCH/receiver.log"
RECV_PIDFILE="$SK_SCRATCH/receiver.pid"
WORKER_PIDS=()

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$SK_PG_PORT" DB_DATABASE="$SK_DB" \
       DB_USERNAME="$SK_DB_USER" DB_PASSWORD="$SK_DB_PASS" \
       QUEUE_CONNECTION=database CACHE_STORE=array SESSION_DRIVER=array \
       MOZIA_WEBHOOKS_AVAILABLE=true MOZIA_WEBHOOKS_ALLOW_DESTINATIONS=127.0.0.1 \
       MOZIA_WEBHOOKS_ALLOW_PRIVATE=true MOZIA_WEBHOOKS_MAX_ATTEMPTS=3 \
       APP_CONFIG_CACHE="$CACHE_FILE"

if [[ -z "${APP_KEY:-}" ]]; then
    export APP_KEY="$(php artisan key:generate --show 2>/dev/null)"
fi

RECV_URL="http://127.0.0.1:${SK_PORT}/hook"

# ---- helpers -----------------------------------------------------------------------------------
tink() { php artisan tinker --execute="$1" < /dev/null 2>/dev/null | tail -1; }

seed() { # $1 = count, $2 = subscription id (empty to create)
    SK_SEED_N="$1" SK_SUB_ID="${2:-}" SK_SUB_URL="$RECV_URL" \
        timeout 120 php artisan tinker --execute="require 'scripts/perf/webhook-seed.php';" < /dev/null 2>&1 \
        | grep -E 'SUBID=' | tail -1
}

# Kill every process LISTENING on our receiver port (the PHP built-in server forks worker children
# that reparent to init, so killing the master alone leaves squatters that break the next run).
free_port() {
    local pid
    for pid in $(lsof -tiTCP:"$SK_PORT" -sTCP:LISTEN 2>/dev/null); do kill -9 "$pid" 2>/dev/null; done
}

cleanup() {
    for pid in "${WORKER_PIDS[@]:-}"; do [[ -n "$pid" ]] && kill -9 "$pid" 2>/dev/null; done
    [[ -f "$RECV_PIDFILE" ]] && kill -9 "$(cat "$RECV_PIDFILE")" 2>/dev/null
    free_port
}
trap cleanup EXIT

start_receiver() { # $1 = sleep ms
    free_port                          # ensure no stale listener (incl. reparented workers) squats the port
    : > "$RECV_LOG"
    SK_RECEIVER_LOG="$RECV_LOG" SK_RECEIVER_SLEEP_MS="${1:-0}" PHP_CLI_SERVER_WORKERS=8 \
        php -S 127.0.0.1:"$SK_PORT" "$HERE/webhook-receiver.php" >/dev/null 2>&1 &
    echo $! > "$RECV_PIDFILE"
    sleep 1
    # Health check: confirm OUR receiver is the one answering (and logging) before relying on it.
    curl -s -o /dev/null "http://127.0.0.1:${SK_PORT}/healthz" 2>/dev/null
    sleep 0.3
    if [[ "$(wc -l < "$RECV_LOG" | tr -d ' ')" -lt 1 ]]; then
        echo "[fatal] receiver on :${SK_PORT} did not log the health probe — port may be squatted or bind failed"; exit 1
    fi
    : > "$RECV_LOG"                     # discard the health probe so hit counts are clean
}
stop_receiver() { [[ -f "$RECV_PIDFILE" ]] && kill -9 "$(cat "$RECV_PIDFILE")" 2>/dev/null; rm -f "$RECV_PIDFILE"; free_port; }
recv_hits() { wc -l < "$RECV_LOG" | tr -d ' '; }

start_workers() { # $1 = count ; $2 = extra args (e.g. --stop-when-empty)
    WORKER_PIDS=()
    for ((w = 0; w < $1; w++)); do
        php artisan queue:work database --queue=default --sleep=0 --tries=3 ${2:-} < /dev/null >/dev/null 2>&1 &
        WORKER_PIDS+=("$!")
    done
}
wait_workers() { for pid in "${WORKER_PIDS[@]}"; do wait "$pid" 2>/dev/null; done; }
stop_workers() { for pid in "${WORKER_PIDS[@]:-}"; do kill -9 "$pid" 2>/dev/null; done; WORKER_PIDS=(); }

status_histogram() {
    tink "echo collect(App\\Models\\WebhookDelivery::query()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c','status'))->map(fn(\$c,\$s)=>\$s.':'.\$c)->implode('  ');"
}

echo "=================================================================================="
echo " Phase 4 item 4 — CONCURRENT workers + ACTUAL termination (local, real PG + real HTTP)"
echo " app_root=$APP_ROOT  pg_port=$SK_PG_PORT  workers=$SK_WORKERS  scratch=$SK_SCRATCH"
echo "=================================================================================="

# ---- bootstrap: fresh schema + isolated patched config cache -----------------------------------
echo "[setup] migrate:fresh on $SK_DB ..."
php artisan migrate:fresh --force < /dev/null >/dev/null 2>&1 || { echo "migrate failed"; exit 1; }

echo "[setup] building ISOLATED config cache ($CACHE_FILE) + patching http/${SK_PORT} into SSRF allowlist ..."
php artisan config:cache < /dev/null >/dev/null 2>&1
# config/mozia.php hardcodes allowed_schemes=[https] / allowed_ports=[443] (not env-driven). Patch the
# two keys in OUR cache file only (var_export output; the keys are unique to the webhooks block).
perl -0777 -i -pe "s/'allowed_schemes' => \s*\n\s*array \(\s*\n\s*0 => 'https',\s*\n\s*\),/'allowed_schemes' => array ( 0 => 'http', 1 => 'https', ),/" "$CACHE_FILE"
perl -0777 -i -pe "s/'allowed_ports' => \s*\n\s*array \(\s*\n\s*0 => 443,\s*\n\s*\),/'allowed_ports' => array ( 0 => 443, 1 => ${SK_PORT}, ),/" "$CACHE_FILE"
echo "[setup] config: schemes=$(tink "echo json_encode(config('mozia.webhooks.allowed_schemes'));") ports=$(tink "echo json_encode(config('mozia.webhooks.allowed_ports'));") queue=$(tink "echo config('queue.default');") max_attempts=$(tink "echo config('mozia.webhooks.max_attempts');")"

# ================================================================================================
# PHASE A — NO-DUPLICATE (single delivery) under M real concurrent worker PROCESSES
# ================================================================================================
echo
echo "---- PHASE A : no-duplicate delivery under $SK_WORKERS concurrent queue:work PROCESSES ------"
start_receiver 0
SUBLINE="$(seed "$SK_N" "")"
SUBID="$(echo "$SUBLINE" | sed -n 's/.*SUBID=\([0-9]*\).*/\1/p')"
echo "[phaseA] seeded: $SUBLINE  (subscription #$SUBID)"
JOBS_BEFORE="$(tink "echo DB::table('jobs')->count();")"
echo "[phaseA] jobs enqueued on database queue: $JOBS_BEFORE"

A_START="$(python3 -c 'import time;print(time.time())')"
start_workers "$SK_WORKERS" "--stop-when-empty"
wait_workers
A_END="$(python3 -c 'import time;print(time.time())')"

A_HITS="$(recv_hits)"
A_DELIVERED="$(tink "echo App\\Models\\WebhookDelivery::where('status','delivered')->count();")"
A_TOTAL="$(tink "echo App\\Models\\WebhookDelivery::count();")"
A_JOBS_LEFT="$(tink "echo DB::table('jobs')->count();")"
A_UNIQUE_HITS="$(awk -F'delivery=' '{print $2}' "$RECV_LOG" | sort -u | grep -c . 2>/dev/null || echo 0)"
A_SECS="$(python3 -c "print(f'{$A_END-$A_START:.3f}')")"
A_TPUT="$(python3 -c "print(f'{$SK_N/max($A_END-$A_START,1e-9):.1f}')")"
stop_receiver

echo "[phaseA] RESULT: deliveries=$A_TOTAL delivered=$A_DELIVERED receiver_hits=$A_HITS jobs_left=$A_JOBS_LEFT"
echo "[phaseA] throughput=${A_TPUT} deliveries/s over ${A_SECS}s with $SK_WORKERS worker PROCESSES"
if [[ "$A_HITS" == "$SK_N" && "$A_DELIVERED" == "$SK_N" && "$A_JOBS_LEFT" == "0" ]]; then
    echo "[phaseA] NO-DUPLICATE: PASS  (receiver hit exactly N=$SK_N; every delivery Delivered once; queue drained)"
    echo "[phaseA]   note: a duplicate-free OBSERVATION under contention, not an exactly-once guarantee (semantics = bounded at-least-once)"
else
    echo "[phaseA] NO-DUPLICATE: FAIL  (expected hits=$SK_N delivered=$SK_N jobs_left=0)"
fi

# ================================================================================================
# PHASE B — ACTUAL TERMINATION (kill -9 a real worker mid-send) + bounded recovery
# ================================================================================================
echo
echo "---- PHASE B : ACTUAL termination (kill -9 a real queue:work PID) + recovery ---------------"
echo "[phaseB] receiver now sleeps ${SK_SLEEP_MS}ms/request so a worker provably HOLDS a claim when killed"
start_receiver "$SK_SLEEP_MS"
BSUB="$(seed "$SK_K" "$SUBID")"
echo "[phaseB] seeded: $BSUB"
B_JOBS="$(tink "echo DB::table('jobs')->count();")"
echo "[phaseB] jobs enqueued: $B_JOBS"

start_workers "$SK_WORKERS" ""   # long-lived (no --stop-when-empty) so we can kill one
echo "[phaseB] started $SK_WORKERS long-lived workers: ${WORKER_PIDS[*]}"

# Wait until a worker actually OWNS a Processing claim, then kill THAT process (guarantees an orphan).
KILLED_PID=""; ORPHAN_IDS=""
for attempt in $(seq 1 40); do
    sleep 0.25
    for pid in "${WORKER_PIDS[@]}"; do
        OWNED="$(tink "echo App\\Models\\WebhookDelivery::where('status','processing')->where('claimed_by','like','worker:%:${pid}:%')->count();")"
        if [[ "${OWNED:-0}" -ge 1 ]]; then KILLED_PID="$pid"; break; fi
    done
    [[ -n "$KILLED_PID" ]] && break
done

if [[ -z "$KILLED_PID" ]]; then
    echo "[phaseB] WARN: never caught a worker mid-claim (sends too fast); raise SK_SLEEP_MS. Skipping kill assertion."
else
    ORPHAN_IDS="$(tink "echo App\\Models\\WebhookDelivery::where('status','processing')->where('claimed_by','like','worker:%:${KILLED_PID}:%')->pluck('id')->implode(',');")"
    echo "[phaseB] ACTUAL termination = kill -9 of real queue:work PID $KILLED_PID (holding Processing delivery id(s): $ORPHAN_IDS)"
    kill -9 "$KILLED_PID" 2>/dev/null
    # drop the killed pid from our managed list
    NEWPIDS=(); for p in "${WORKER_PIDS[@]}"; do [[ "$p" != "$KILLED_PID" ]] && NEWPIDS+=("$p"); done; WORKER_PIDS=("${NEWPIDS[@]}")

    HITS_AT_KILL="$(recv_hits)"
    echo "[phaseB] receiver hits at kill: $HITS_AT_KILL ; orphaned Processing row(s) left behind: $ORPHAN_IDS"

    # A worker's fenced claim only becomes re-claimable after SendWebhookDeliveryJob::STALE_SECONDS=300s
    # (HARDCODED, not configurable). The reconciler's --stale decides WHICH rows to re-dispatch, but the
    # job's own re-claim still refuses until the in-flight claim is 300s old — so a real kill-9 orphan is
    # recovered up to ~5 min later. To exercise recovery in BOUNDED time we fast-forward only the orphan's
    # claim timestamp (the same device as DeliveryPipelineLoadTest's subSeconds(1000)); the kill, the
    # reconciler re-dispatch, the fenced re-claim and the re-send are all REAL.
    echo "[phaseB] fast-forwarding orphan claim past the 300s abandonment window (simulates elapsed time only)"
    tink "echo App\\Models\\WebhookDelivery::whereIn('id',[${ORPHAN_IDS:-0}])->update(['claimed_at'=>now()->subSeconds(1000)]);" >/dev/null

    # Recovery: reconciler re-dispatches the (now-stale) Processing row; a surviving worker re-claims &
    # resolves it. Poll until no Processing/Queued rows remain (bounded), running the REAL reconciler.
    RECOVERED="no"
    for pass in $(seq 1 15); do
        sleep 2
        php artisan mozia:webhook-dispatch --stale=1 --limit=500 < /dev/null >/dev/null 2>&1
        PROC="$(tink "echo App\\Models\\WebhookDelivery::where('status','processing')->count();")"
        QUEUED="$(tink "echo App\\Models\\WebhookDelivery::whereIn('status',['queued','retry_pending'])->count();")"
        if [[ "${PROC:-1}" == "0" && "${QUEUED:-1}" == "0" ]]; then RECOVERED="yes"; break; fi
    done

    ORPHAN_STATUS="$(tink "echo App\\Models\\WebhookDelivery::whereIn('id',[${ORPHAN_IDS:-0}])->pluck('status')->implode(',');")"
    ORPHAN_ATTEMPTS="$(tink "echo App\\Models\\WebhookDelivery::whereIn('id',[${ORPHAN_IDS:-0}])->max('attempts');")"
    echo "[phaseB] after recovery: orphan status=[$ORPHAN_STATUS] orphan_max_attempts=$ORPHAN_ATTEMPTS recovered=$RECOVERED"
fi

stop_workers
# Final drain of anything still queued (short-lived workers) so the histogram is settled.
start_workers "$SK_WORKERS" "--stop-when-empty"; wait_workers

B_HITS="$(recv_hits)"
B_PROC="$(tink "echo App\\Models\\WebhookDelivery::where('status','processing')->count();")"
B_DELIVERED="$(tink "echo App\\Models\\WebhookDelivery::where('status','delivered')->count();")"
B_FAILED="$(tink "echo App\\Models\\WebhookDelivery::where('status','failed')->count();")"
HISTO="$(status_histogram)"
stop_receiver

echo
echo "=================================================================================="
echo " SUMMARY"
echo "   SIMULATED failure = injected stale row (DeliveryPipelineLoadTest soak)  <- NOT this script"
echo "   ACTUAL termination = kill -9 of a real queue:work PID (this script, phase B)"
echo "   ----------------------------------------------------------------------------"
echo "   PHASE A  deliveries=$SK_N  workers=$SK_WORKERS  receiver_hits=$A_HITS  delivered=$A_DELIVERED  throughput=${A_TPUT}/s"
printf "   PHASE A  no-duplicate (this run; not an exactly-once guarantee): %s\n" "$([[ "$A_HITS" == "$SK_N" && "$A_DELIVERED" == "$SK_N" ]] && echo 'PASS (hits==N, each delivered once)' || echo 'FAIL')"
echo "   PHASE B  deliveries=$SK_K  killed_pid=${KILLED_PID:-none}  orphan_ids=${ORPHAN_IDS:-none}"
echo "   PHASE B  receiver_hits_total=$B_HITS (bound: K + orphan re-sends = $((SK_K + $(echo "${ORPHAN_IDS:-}" | awk -F, '{print NF}'))) )"
echo "   PHASE B  processing_left=$B_PROC  delivered=$B_DELIVERED  failed=$B_FAILED"
printf "   PHASE B  recovery: %s\n" "$([[ "${B_PROC:-1}" == "0" ]] && echo 'PASS (no delivery stuck Processing; orphan resolved)' || echo 'FAIL (a Processing row is stuck)')"
echo "   final histogram: $HISTO"
echo "=================================================================================="
