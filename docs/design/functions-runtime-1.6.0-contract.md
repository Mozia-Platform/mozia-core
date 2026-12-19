# Mozia Core 1.6.0 — OSS Functions Runtime: Frozen Contract

Status: FROZEN (shared contract for parallel implementation). Base: Core main `faf6aaa` (v1.5.0).
Branch: `feat/core-1.6.0-functions-runtime`. Maturity: **BETA**. Local-only; no push/CI/publish.

This document is the authoritative contract. Implementation workstreams MUST NOT change the shapes
below without updating this file first.

---

## 0. Guiding principles (from roadmap §3, §15)

- **Core never runs function code in the Laravel/API process.** Code executes OUT-OF-PROCESS in a
  sandbox. The PHP worker only *orchestrates* a sandbox subprocess (builds the command, enforces a
  wall-clock timeout, reads bounded output). PHP never `eval`s or interprets function source.
- **A separate process/container is not automatically a sufficient sandbox.** Isolation strength is
  an explicit, declared property of each provider (`isHostileCodeSafe()`), not assumed.
- **Fail-closed by default.** Without a configured, healthy, hostile-code-safe isolation provider the
  runtime REFUSES to execute. No unsafe fallback is ever silently used.
- **Separate subsystem.** The legacy in-process CloudCode (`cloud_functions`, `cloud_hooks`,
  `assertNoActiveHooks`, `ProcessCloudCodeJob`, `cloud-code.manage/invoke`) stays DISABLED and
  UNTOUCHED. Its Phase-0 containment tests stay green. The new runtime has its own tables, routes,
  capabilities, jobs, config and enable gate. (Same precedent as Lifecycle Hooks vs cloud_hooks.)
- No hard Cloud dependency, no mandatory hosted service, one language (JavaScript) for 1.6.0.

## 1. Runtime = JavaScript via Deno

Initial and only 1.6.0 runtime: **JavaScript/TypeScript on Deno** (single static binary, capability
permission model: default-deny net/read/write/env/run/ffi/sys). Chosen over Node+vm2 (abandoned,
escape-prone) and raw V8 isolates (in-process, weaker boundary). Dependency model is **minimal**:
a function is a single entry module plus optional vendored deps captured into an immutable artifact at
deploy time; **no network package installation at run time** (net is default-deny).

## 2. Isolation & execution contract

### 2.1 `IsolationProvider` (app/Services/Functions/Isolation/IsolationProvider.php)
```
interface IsolationProvider {
    public function name(): string;                 // 'deno-subprocess' | 'gvisor-container' | ...
    public function isHostileCodeSafe(): bool;      // true only for a kernel-isolated sandbox
    public function healthCheck(): ProviderHealth;  // usable right now? (binary/runtime present)
    public function execute(ExecutionRequest $r): ExecutionResult;
}
```
- `ProviderHealth { bool $ok; string $detail; }`
- `ExecutionRequest { string $artifactDir; string $entrypoint; array $input; array $env;
    array $secrets; ExecutionLimits $limits; NetworkPolicy $net; ?string $moziaToken;
    string $correlationId; int $depth; }`
- `ExecutionLimits { int $timeoutMs; int $memoryMb; int $maxOutputBytes; int $pids; }`
- `NetworkPolicy { bool $denyAll=true; array $allowHosts=[]; }` (only the Core API host, when needed)
- `ExecutionResult { string $status; ?int $exitCode; mixed $result; string $logs; int $durationMs;
    bool $truncated; ?string $errorCode; ?string $errorMessage; }`
  status ∈ succeeded | failed | timeout | oom | rejected | isolation_error

### 2.2 Providers
- **`DenoSubprocessProvider`** (`isHostileCodeSafe()=false`). Runs `deno run` as a **non-root**
  subprocess with ALL permissions denied by default: `--deny-net --deny-read --deny-write
  --deny-env --deny-run --deny-ffi --deny-sys --no-prompt`, `--allow-net=<host>` / `--allow-env=<NAME,…>`
  added ONLY for what the function explicitly declares. Memory via `--v8-flags=--max-old-space-size=<mb>`;
  wall-clock timeout via Symfony Process (SIGKILL on expiry); output capped at `maxOutputBytes` (kill on
  exceed, mark truncated). Runs inside an ephemeral artifact dir, removed after. Usable on macOS and for
  operators who TRUST their function authors; **not a hostile-code boundary** (a kernel escape is not
  contained). This is the LOCAL-QUALIFICATION and trusted-code provider.
- **`GvisorContainerProvider`** (`isHostileCodeSafe()=true`). `docker run --runtime=runsc
  --network=none --user=65534:65534 --read-only --tmpfs /tmp:rw,noexec,nosuid,size=<mb>m
  --pids-limit=<n> --memory=<mb>m --cpus=<c> --cap-drop=ALL --security-opt=no-new-privileges
  --security-opt seccomp=<profile> --rm <image>` with Deno + artifact baked/copied in; **no docker
  socket, no host bind-mount**, net none by default. Requires Linux + gVisor(runsc). Command
  construction is unit-tested here; full hostile-code qualification requires a Linux/KVM host
  (documented limitation — see §9).
- **`FirecrackerMicroVmProvider`** — DESIGN ONLY (documented as the strongest option; not implemented
  in 1.6.0).

### 2.3 Fail-closed gate (`FunctionIsolationGate`)
Config `functions.require_hardened_isolation` default **true**. Resolve the configured provider:
- if `require_hardened_isolation` && (`!provider->isHostileCodeSafe()` || `!healthCheck()->ok`) →
  **REFUSE**: management activation blocked; any invocation short-circuits to status `rejected`,
  errorCode `FUNCTIONS_ISOLATION_UNAVAILABLE`. No code runs.
- To run the unsafe provider locally/for trusted code, operator must set BOTH
  `require_hardened_isolation=false` AND `functions.allow_unsafe_provider=true` (two explicit opt-ins,
  logged at boot). Otherwise fail-closed.
- Default deployment (and the test environment) = fail-closed → preserves Phase-0 "no execution".

## 3. Data model (new tables; all additive, nothing altered)

- **`functions`**: id; app_id FK(apps) cascade; name (string, unique per app via `(app_id,name)`);
  runtime (string, default 'javascript'); description (nullable); active_revision_id (nullable FK →
  function_revisions, nullOnDelete); env (text, EncryptedPluginConfig cast — non-secret config map);
  timeout_ms (uint, default 5000); memory_mb (uint, default 128); max_concurrency (uint, default 5);
  invoke_auth (string, default 'server'); allow_net (bool, default false); allow_env (json, declared
  env names); active (bool, default false); created_by_type/created_by_id (nullable); timestamps;
  softDeletes. Unique `(app_id, name)`.
- **`function_revisions`** (IMMUTABLE — insert only): id; function_id FK cascade; app_id FK cascade;
  revision (uint, per-function incrementing); digest (char(64) sha256 of artifact); entrypoint
  (string, default 'main.js'); source (longText — the artifact bytes/bundle); size_bytes (uint);
  created_by_type/id; created_at. Unique `(function_id, revision)`, unique `(function_id, digest)`.
- **`function_secrets`**: id; function_id FK cascade; app_id FK cascade; name (string); value (text,
  EncryptedPluginConfig); secret_version (uint, default 1); created_by_type/id; timestamps. Unique
  `(function_id, name)`. Write-only (never returned after set; revealed implicitly only to the sandbox).
- **`function_invocations`** (outbox + audit + status/history/logs): id; function_id FK cascade;
  revision_id (nullable FK → function_revisions, nullOnDelete); app_id FK cascade; correlation_id
  (uuid); mode (string: sync|async); trigger (string: api|dashboard|lifecycle_hook|cli|schedule);
  caller_type/caller_id (nullable); depth (uint, default 0); status (string, default 'queued':
  queued|processing|succeeded|failed|timeout|oom|cancelled|rejected); attempts (uint, default 0);
  next_attempt_at (ts null); claimed_at (ts null); claimed_by (string null); started_at/finished_at
  (ts null); duration_ms (uint null); exit_code (int null); result (longText null — bounded JSON for
  sync); error_code (string null); error_message (text null — redacted); logs (longText null — bounded,
  redacted); truncated (bool, default false); timestamps. Indexes `(status,next_attempt_at)`,
  `(app_id,function_id)`, `(correlation_id)`, `(function_id,id)`.

## 4. Control-plane API (routes `api.functions.*`, REPLACING the legacy stub endpoints)

Prefix `/apps/{app}/functions` (the legacy CloudFunctionController function endpoints are replaced;
the legacy `api.hooks.*` cloud_hooks routes + in-process gate are LEFT UNTOUCHED and disabled).

- `GET    functions`                 index (list; no source/secret)
- `POST   functions`                 create (name, runtime, config) — **activation gated** (§2.3)
- `GET    functions/{function}`      show (metadata + active revision digest; no source, no secrets)
- `PATCH  functions/{function}`      update (config: timeout/memory/concurrency/invoke_auth/allow_net/env)
- `DELETE functions/{function}`      delete (soft)
- `POST   functions/{function}/revisions`            deploy a new immutable revision (returns digest)
- `GET    functions/{function}/revisions`            list revisions
- `POST   functions/{function}/activate`             activate a revision (gated by §2.3)
- `POST   functions/{function}/deactivate`
- `PUT    functions/{function}/secrets/{name}`       set secret (write-only)
- `DELETE functions/{function}/secrets/{name}`
- `POST   functions/{function}/invoke`               invoke (sync or async) — authz §5
- `GET    functions/{function}/invocations`          invocation history (paginated)
- `GET    functions/{function}/invocations/{id}`     status + logs + result (bounded)

## 5. Authorization (new capabilities — DO NOT reuse cloud-code.*)

- New `Permission` enum: `FunctionsManage='functions.manage'`, `FunctionsRead='functions.read'`,
  `FunctionsInvoke='functions.invoke'`. Added to admin/editor/viewer defaults + grouped().
- New API-key scopes (AppKeyCapabilityRegistry): `functions.read` (index/show/list), `functions.manage`
  (create/update/delete/deploy/activate/secrets), `functions.invoke` (invoke). Granted to server-key
  types; the legacy `cloud-code.*` mappings stay for `api.hooks.*` only.
- **Per-function invocation authz** — each function's `invoke_auth` ∈ {`server`, `dashboard`,
  `app_user`} (stored as a set). Enforcement: a server key needs `functions.invoke` scope; a dashboard
  session needs the `functions.invoke` permission; an **app-user session may invoke only if the function
  opts into `app_user` AND the caller is an authenticated app user** — NEVER unauthenticated/public.
  Dual gate resolves AppContext and reads the `principal` request attribute (avoid the push
  AppContext-null gap, per lifecycle contract).
- **Recursion guard**: invocations carry `depth`; an invocation triggered from within a running
  function carries `depth+1`; at `depth >= functions.max_depth` the invocation is `rejected`.

## 5a. Execution identity (the Core broker acts with an EXPLICIT identity)

A function's Core-broker operations run under an identity derived SERVER-SIDE from the function config +
the invocation's recorded caller (`function_invocations.caller_type/caller_id`, set from the
authenticated principal at dispatch — never from tenant code). Never the master key, never ACL-bypass.

- **`execution_identity = caller`** (default): the broker acts AS the invoker.
  - an **app-user** caller → an app-user principal; every record op is authorized through
    `RecordAuthorizationService` (collection app-user gate + `Record::canPrincipalRead/Write` + protected
    write). An app-user invocation therefore CANNOT reach beyond that user's own ACLs — no implicit
    elevation to a server-key identity.
  - a **server/app-key or dashboard** caller → a NON-master, app-scoped key principal (the caller's own
    server-level reach, clamped below master).
  - a **system trigger** (lifecycle_hook / schedule) with no caller → NO Core access.
- **`execution_identity = service`**: an explicit, MANAGE-authorized identity (set only through the
  manage-gated control plane) with narrow `service_grants` (a subset of `records.read` / `records.write`).
  The broker acts as a non-master key narrowed to those grants regardless of caller — the ONLY way an
  app-user-invoked function reaches beyond the caller, and an explicit owner decision.

Budgets bound one invocation: `max_broker_calls` (200) and `max_broker_bytes` (4 MiB). Secrets must be
≥ `min_secret_bytes` (4) so every stored secret is redactable. App-user invocation responses expose the
result but NOT logs/raw errors (author/operator diagnostics); the invocation history/show endpoints are
server/dashboard only.

## 6. Execution flow

- **Async** (`mode=async` or trigger=lifecycle_hook/schedule): controller inserts a `function_invocations`
  row (status queued) INSIDE a transaction; `DB::afterCommit` dispatches `RunFunctionInvocationJob($id)`.
  Minutely `mozia:function-invoke-dispatch` reconciler re-dispatches due/abandoned rows.
- **Sync** (`mode=sync`): controller inserts the row, runs the invocation inline through the same
  `FunctionInvoker` with a bounded wall-clock budget, returns the bounded result; on timeout → `timeout`.
  (Still out-of-process via the provider; the API process waits but does not execute code.)
- **Worker** `RunFunctionInvocationJob` (mirrors SendLifecycleHookDeliveryJob): carries ONLY `$invocationId`;
  claim-fenced atomic UPDATE (fence token `fn:host:pid:uuid`, STALE=300s, `attempts=attempts+1`);
  resolves function+revision+secrets (decrypt in-worker, never in queue/logs); builds `ExecutionRequest`;
  calls the gate+provider; records result via fenced update; retry only for transient `isolation_error`
  with `backoffSeconds()` (NOT `backoff()` — reserved-method fatal); terminal otherwise. **At-least-once;
  NOT exactly-once** — document duplicate semantics; dedupe/idempotency is the function author's concern
  (correlation_id provided). Output/logs bounded + secret-redacted before persist.

## 7. Secrets & scoped Mozia access

- Env (`functions.env`, non-secret) + secrets (`function_secrets`, encrypted) injected into the sandbox
  as environment variables (`--allow-env` names only). Secrets are write-only via API; never returned,
  never logged, redacted from output.
- When a function declares `allow_net=true` for Core access, it reaches its own app's records through the
  **in-process stdio broker** (`context.mozia`) — see §10a. The sandbox stays default-deny on the network
  under every provider; there is **no injected `MOZIA_TOKEN` and no net egress to the Core API**. (The
  original design minted a scoped `mzfn_` bearer token; the shipped 1.6.0 runtime never delivered it to
  the sandbox and never verified it, so **1.6.1 removed the inert minter** — the broker has always been the
  sole Core-access channel.)

## 8. Lifecycle Hooks integration (safe subset)

- An after-hook may trigger an **async** function invocation (trigger=`lifecycle_hook`, depth+1), fully
  decoupled from the write transaction (enqueue only). Safe and bounded.
- A before-hook may call a function **synchronously** for validation ONLY when hardened isolation is
  available, with a bounded timeout, fail-closed (reject the write on error) — same semantics as an
  external before-hook. If isolation is unavailable → fail-closed (write rejected), never bypass.

## 9. Qualification plan & platform limitation

- Qualify LOCALLY (authorized for this task, overriding no-local-tests): control plane CRUD/revisions/
  secrets; authz + cross-app isolation; fail-closed gate; limits (timeout/memory/output/pids) via the
  DenoSubprocessProvider; default-deny network; secret non-exposure + redaction; worker claim-fencing +
  abandoned recovery + duplicate semantics; lifecycle integration; dashboard/CLI/SDK; fresh install +
  1.5.0→1.6.0 upgrade replay; PHP 8.2/8.4 × PG16/MySQL8.4/MariaDB10.11/11.4.
- **gVisor runtime qualification (updated 2026-12-18):** the gVisor kernel-isolation boundary is now
  **runtime-verified locally**, not just command-construction. In a privileged Linux container
  (`runsc release-20261214.0`, ptrace platform, `--ignore-cgroups --rootless --network=none`), the
  ACTUAL Deno runtime runs UNDER gVisor: `deno eval` returns from inside the sandbox, `uname -r` reports
  `4.19.0-gvisor` (gVisor's sentry, NOT the host kernel — syscalls are intercepted by gVisor), `dmesg`
  shows "Starting gVisor…", and `--network none` is enforced (a Deno `fetch` fails `NET_DENIED`, and the
  sandbox has no external interface). This demonstrates the hostile-code boundary the
  `GvisorContainerProvider` relies on actually contains our workload.
- **gVisor provider END-TO-END qualified (updated 2026-12-18):** the ACTUAL PHP `GvisorContainerProvider`
  was exercised against a real **dockerd with the runsc runtime registered and real cgroups** (the
  function containers are NOT privileged and do NOT use `--ignore-cgroups`). Through `provider->execute()`:
  a compute function **succeeded** ({sum:42}), network was **DENIED**, a filesystem write was **DENIED**,
  the wall-clock **timeout killed** the run, and the **memory limit OOM-killed** it (exit 137). Probing
  the provider's exact flags confirmed **uid=65534** (non-root), **kernel=4.19.0-gvisor** (gVisor sentry,
  not the host), **docker socket ABSENT**, and **rootfs READONLY**. Two real bugs were found and fixed
  doing this: the image-entrypoint override (distroless wraps deno in `/tini -- /bin/deno`, so the
  command had been `deno deno run …`) and staging the artifact in an **ephemeral anonymous volume at /fn**
  (a `docker cp` to a `--read-only` rootfs fails). `buildCreateArgs` is now unit-tested (4 cases).
- **PRODUCTION-PROFILE qualification CLOSED (2026-12-18):** re-qualified on the **systrap** platform
  (NOT ptrace) in a disposable **QEMU/HVF Ubuntu 24.04 VM** with Docker + pinned `runsc`
  (release-20261214.0), **cgroup v2 active**, and the function containers **non-privileged** (no
  privileged DinD wrapper; the control-plane PHP drove the VM's dockerd over TCP). The ACTUAL PHP
  `GvisorContainerProvider->execute()` passed every production-profile test: containment (success /
  network DENIED / filesystem-write DENIED), **resource enforcement** (wall-clock timeout kill;
  **memory-limit OOM-kill** under the cgroup), **cross-execution isolation** (two runs independent, no
  shared sandbox state), **orphan cleanup** (0 leftover containers after timeout- and OOM-killed runs),
  and **fail-closed** (a bogus runtime → ISOLATION_UNAVAILABLE, no code runs). A **pinned seccomp
  profile** (Docker's canonical default, `SCMP_ACT_ERRNO` deny-by-default, sha256
  9c1025c88ccaa517b648da571961838744ea2137f176bfe6a48b21294cae9c76) was pinned via `seccomp_profile`
  and the workload **validated** under it. Minor note: a cgroup OOM-kill surfaces as RUNTIME_ERROR
  (exit 137), not OOM, in the parser. The gVisor provider is therefore production-profile qualified on
  systrap; an operator still pins the runsc release + seccomp profile + image digest for their host.
- **Pre-release acceptance confirmed (2026-12-18, systrap VM):** **concurrent cross-tenant isolation**
  (two OVERLAPPING sandboxes with distinct secrets each kept its own — no leak); **CPU/process limits**
  applied to each sandbox (HostConfig PidsLimit=64, Memory=128M, NanoCpus=1; cgroup v2; the memory
  OOM-kill proves cgroup enforcement is live, and `--deny-run` closes the fork vector); **worker-crash
  orphan recovery** via `GvisorContainerProvider::pruneOrphans()` + the scheduled
  `mozia:function-prune-sandboxes` (every 5 min) reclaiming labeled (`mozia.sandbox=1`) orphaned
  containers a SIGKILLed worker left behind (verified 2 orphans → 0).

## 10. Config (`config/mozia.php` → `functions`)

```
'functions' => [
    'available' => (bool) env('MOZIA_FUNCTIONS_AVAILABLE', false),   // BETA: off by default
    'require_hardened_isolation' => (bool) env('MOZIA_FUNCTIONS_REQUIRE_HARDENED_ISOLATION', true),
    'allow_unsafe_provider' => (bool) env('MOZIA_FUNCTIONS_ALLOW_UNSAFE_PROVIDER', false),
    'provider' => env('MOZIA_FUNCTIONS_PROVIDER', 'deno-subprocess'),
    'deno_binary' => env('MOZIA_FUNCTIONS_DENO_BINARY', 'deno'),
    'max_depth' => (int) env('MOZIA_FUNCTIONS_MAX_DEPTH', 3),
    'default_timeout_ms' => 5000, 'max_timeout_ms' => 60000,
    'default_memory_mb' => 128, 'max_memory_mb' => 512,
    'max_output_bytes' => 262144, 'max_log_bytes' => 65536,
    'dispatch_schedule' => (bool) env('MOZIA_FUNCTIONS_DISPATCH_SCHEDULE', true),
],
```

## 10a. 1.6.0 BETA status — wired capabilities + bounds (updated after the M2/M3/M4 integration)

The three capabilities that were "designed but not wired" in the first 1.6.0 pass are now **WIRED and
qualified** (commits 99eb8ef M2, 1e084ba M3+M4, e6a48b4 tests), each with explicit BETA bounds:

- **Scoped Core access (§7) — WIRED as an in-process BROKER, not network.** A function with
  `allow_net=true` reaches its own app's records through `context.mozia.records.{list,get,create,update,
  delete}`, carried over the sandbox's stdio (BrokerSession) — the sandbox keeps default-deny net under
  every provider. The host performs each op via the existing RecordService + RecordAuthorizationService
  as a NON-MASTER, app-scoped key principal narrowed to `records.read`/`records.write`; tenant isolation,
  record read-ACLs, field ACLs and capability checks are preserved. The broker is the sole channel — no
  bearer token and no raw egress (the never-delivered `mzfn_` minter was removed in 1.6.1). BETA bounds:
  records only (list newest-first with limit/skip, no arbitrary field filter); no raw internet egress.
- **`app_user` invoke (§5) — WIRED.** The ONE invoke route now lives under the `mozia.app-auth` stack,
  which authenticates server/app keys (capability `functions.invoke`), dashboard sessions and app users.
  An app user may invoke only a function that opts into `app_user` AND passes the per-function access
  policy (new nullable `app_user_access`: null = any app user of the app, or an `app_user_ids`
  allow-list) AND belongs to the app. Never public.
- **Lifecycle→function (§8) + recursion depth (§5) — WIRED (after-events).** A lifecycle hook may target
  a function (`target_kind=function`, after-events only); the after-dispatcher enqueues an ASYNC
  invocation off the post-commit path at `depth = source+1`, bounded by `functions.max_depth`. A
  function's broker writes seed the hook depth (RecordService `hookDepthOverride`), so
  function→write→hook→function is bounded. A **synchronous before-hook→function is intentionally
  DEFERRED** in 1.6.0 (added per-write latency + a decision protocol; before-targets are rejected at
  creation) and documented as a limitation.

**Independent security review (2026-12-18, second pass on the integrated candidate): SAFE to integrate
as a fail-closed BETA; no critical/high.** One MEDIUM was fixed: a per-invocation broker-call budget
(`functions.max_broker_calls`, default 200) now bounds the DB/worker amplification one invocation can
drive (over-budget `context.mozia` calls fail terminally). Two lower bounds are ACCEPTED for BETA and
recorded here: (a) lifecycle→function **fan-out width** is bounded only by depth, not width — N writes ×
M function-target hooks, the same fan-out class as URL/webhook hooks; (b) log **secret redaction** covers
secret values ≥ 4 chars (1–3 char secrets, and any secret a function deliberately returns, are the
author's responsibility).

**Still must-fix before any non-BETA / Linux-production enablement:** qualify the gVisor provider
end-to-end on a Linux/runsc host (the only real hostile-code boundary) and pin a seccomp profile
(`functions.gvisor.seccomp_profile`; Docker's default profile applies otherwise). **Operator note:** the
`deno-subprocess` provider bounds the V8 old heap only (not ArrayBuffers/typed arrays/RSS); it is for
TRUSTED authors under the two explicit opt-ins and is NOT a hostile-code boundary. A function with Core
access can, by design, read/modify its app's records and can deliberately return a secret it was given —
Core-access and secret grants are a trust decision by the function's owner.

## 11. Preflight (carry 1.5.0 lessons)

Register the four new tables in `tests/Concerns/UsesSqliteTestDatabase::createCoreTestSchema()`;
add any gated/opt-in runtime acceptance tests to `scripts/ci/assert-skips.php` ALLOWED; add
`seed160`/`assert160` to `UpgradeReplayCommand`; keep `composer audit`/`npm audit` clean; CI-matched
`npm ci` for any lockfile change; identity `Mokhlas Hussein <contact@imokhles.com>`, no AI trailers.
