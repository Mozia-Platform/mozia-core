# Mozia Core 1.5.0 — Lifecycle Hooks — FROZEN CONTRACT

Status: FROZEN 2026-12-17. Branch `feat/core-1.5.0-lifecycle-hooks` off Core `a8eab32` (v1.4.0).
This is the single coordination contract. Agents MUST build against it and MUST NOT change shared
names/shapes without updating this file centrally.

## 0. What this is / is NOT
- IS: secure **external HTTP** lifecycle hooks (before/after × create/update/delete/save), reusing the
  1.4.0 Webhooks transport (SSRF-safe), signer (HMAC v1), and async worker pattern.
- IS NOT: in-process code execution. The legacy **CloudCode** `cloud_hooks` system stays DISABLED and
  UNCHANGED (Phase-0 invariant #3). `assertNoActiveHooks()` in RecordService is untouched. Lifecycle
  Hooks are a SEPARATE subsystem with its own tables, config, routes, capabilities.
- No mandatory hosted service / Mozia Cloud dependency. Self-hosted, operator-configured.

## 1. Event taxonomy (deterministic)
Events: `beforeCreate afterCreate beforeUpdate afterUpdate beforeDelete afterDelete beforeSave afterSave`.
- A **create** fires before: [`beforeCreate`,`beforeSave`]; after: [`afterCreate`,`afterSave`].
- An **update** fires before: [`beforeUpdate`,`beforeSave`]; after: [`afterUpdate`,`afterSave`].
- A **delete** fires before: [`beforeDelete`]; after: [`afterDelete`]. (save = create|update only.)
- Phase ordering within a write: specific event (`beforeCreate`) before generic (`beforeSave`).
- Within one (event), hooks run by `priority ASC, id ASC` (stable, deterministic).

## 2. Persistence (migrations are additive; nothing existing altered)
### table `lifecycle_hooks`
- `id` pk
- `app_id` FK apps cascadeOnDelete
- `collection_id` FK collections cascadeOnDelete **nullable** (null = all collections in the app)
- `event` string (one of §1)
- `phase` string enum `before`|`after` (derived from event but stored for indexing)
- `url` string (https only, SSRF-validated at write time and at execution time)
- `signing_secret` text, **encrypted** (cast `encrypted`), never serialized / never in any response
- `active` boolean default true
- `priority` integer default 0
- `timeout_ms` unsignedInteger nullable (null → config default)
- `transform_allowed` boolean default false (before only; may a hook rewrite `data`?)
- `description` string nullable
- `created_at`,`updated_at`
- unique (`app_id`,`collection_id`,`event`,`url`); index (`app_id`,`collection_id`,`event`,`active`)

### table `lifecycle_hook_executions` (history + diagnostics)
- `id` pk
- `hook_id` FK lifecycle_hooks nullOnDelete (history survives hook deletion)
- `app_id` FK apps cascadeOnDelete
- `event` string, `phase` string (snapshot)
- `url` string (snapshot of destination at execution)
- `record_id` string nullable (the record acted on)
- `outcome` string enum: `allowed` `transformed` `rejected` `delivered` `failed` `timeout` `blocked` `skipped`
- `status_code` integer nullable
- `duration_ms` integer nullable
- `attempt` unsignedInteger default 1
- `error_reason` string nullable (redacted; never secrets/tokens)
- `correlation_id` string (uuid; ties the before/after of one write together)
- `created_at`
- index (`app_id`,`event`,`created_at`), (`hook_id`), (`correlation_id`)

### table `lifecycle_hook_deliveries` (AFTER hooks only — durable async, mirrors webhook_deliveries)
- `id` pk, `hook_id` FK cascade, `app_id` FK cascade
- `event` string, `url` string (snapshot at enqueue — URL change can't redirect a queued delivery)
- `payload` json (the signed body as enqueued), `correlation_id` string
- `status` string: `pending` `delivering` `delivered` `failed`
- `attempts` unsignedInteger default 0, `max_attempts` unsignedInteger
- `next_attempt_at` timestamp nullable, `claimed_at` timestamp nullable, `claim_token` string nullable
- `last_status_code` int nullable, `last_error` string nullable (redacted), `response_summary` string nullable
- `created_at`,`updated_at`; index (`status`,`next_attempt_at`), (`app_id`,`event`)

## 3. Config `config/mozia.php` → `lifecycle_hooks` (SSRF/transport REUSED from webhooks)
```
'lifecycle_hooks' => [
  'available'              => env('MOZIA_LIFECYCLE_HOOKS_AVAILABLE', true),  // feature present; inert until an active hook exists
  'before' => [
    'connect_timeout'      => env('MOZIA_LIFECYCLE_BEFORE_CONNECT_TIMEOUT', 3),  // s, short: on request path
    'timeout'              => env('MOZIA_LIFECYCLE_BEFORE_TIMEOUT', 5),          // s
    'max_response_bytes'   => env('MOZIA_LIFECYCLE_BEFORE_MAX_RESPONSE_BYTES', 65536), // transform body
    'max_hooks_per_write'  => env('MOZIA_LIFECYCLE_MAX_HOOKS_PER_WRITE', 10),    // bound chain length
    'max_depth'            => env('MOZIA_LIFECYCLE_MAX_DEPTH', 3),               // recursion guard
  ],
  'after' => [  // mirrors webhooks worker
    'max_attempts'         => env('MOZIA_LIFECYCLE_AFTER_MAX_ATTEMPTS', 8),
    'base_backoff'         => env('MOZIA_LIFECYCLE_AFTER_BASE_BACKOFF', 15),
    'max_backoff'          => env('MOZIA_LIFECYCLE_AFTER_MAX_BACKOFF', 3600),
    'connect_timeout'      => env('MOZIA_LIFECYCLE_AFTER_CONNECT_TIMEOUT', 5),
    'timeout'              => env('MOZIA_LIFECYCLE_AFTER_TIMEOUT', 15),
    'dispatch_schedule'    => env('MOZIA_LIFECYCLE_AFTER_DISPATCH_SCHEDULE', true),
  ],
  'history_retention_days' => env('MOZIA_LIFECYCLE_HISTORY_RETENTION_DAYS', 30),
  // SSRF (allowed_schemes/ports, allow_private, allow_destinations) REUSED from config('mozia.webhooks'):
  // the SAME SafeCurlWebhookTransport + IpAddressPolicy instances are used; no duplicate SSRF surface.
],
```

## 4. HTTP hook request/response contract (signed; receiver side)
Request: `POST {url}` with headers (REUSE WebhookSigner constants, same scheme `v1`):
- `Mozia-Hook-Signature: v1=<hmac_sha256 hex over "{timestamp}.{rawBody}">`
- `Mozia-Hook-Timestamp`, `Mozia-Hook-Id` (hook id), `Mozia-Hook-Event`, `Mozia-Hook-Correlation-Id`,
  `Mozia-Hook-Phase` (before|after), `Mozia-Hook-Depth` (int), `Content-Type: application/json`.
Body (JSON): `{ app, collection, event, phase, record: {id,data,...}|null, proposed_data?, actor?, correlation_id, timestamp }`.
BEFORE response (bounded, must be HTTP 200): JSON
```
{ "decision": "allow" | "reject", "reason"?: "<string, surfaced to caller on reject>", "data"?: { ... } }
```
- `allow` + no `data` → proceed unchanged.
- `allow` + `data` AND hook.transform_allowed → replace write payload with `data` (then re-validated §5).
- `allow` + `data` AND NOT transform_allowed → `data` ignored (recorded as `allowed`, not `transformed`).
- `reject` → write fails `422 LIFECYCLE_HOOK_REJECTED` (reason surfaced).
- Non-200 / connection error / timeout / unparseable / oversized → **FAIL-CLOSED**: write fails
  `422 LIFECYCLE_HOOK_UNAVAILABLE`. An active before-hook that cannot be satisfied blocks the write.
AFTER response: any 2xx = accepted; non-2xx/err → retry with bounded jittered backoff up to max_attempts.

## 5. RecordService integration (THE security core)
BEFORE hooks run **outside** the DB transaction (NO locks held during any HTTP call — never hold a row/
quota lock across an external call). AFTER-commit the result is re-validated inside a short transaction.
- **create**: `data' = BeforeHookRunner::run(app,coll,[beforeCreate,beforeSave],data,ctx)` (may transform
  / fail-closed / reject) → `DB::transaction{ guardRecordCreation; assertNoActiveHooks (cloud-code, unchanged);
  re-run field/schema/ACL validation on data'; repository->create(data'); recordToOutbox(RecordCreated);
  AfterHookDispatcher::enqueue(app,coll,[afterCreate,afterSave],record,ctx) }`.
- **update**: capture `version=record.updated_at` snapshot → BeforeHookRunner::run([beforeUpdate,beforeSave])
  outside txn → `DB::transaction{ re-fetch record FOR UPDATE; if record.updated_at != version → 409
  LIFECYCLE_STALE_RECORD (concurrency fail-closed); re-validate authz+schema on data'; repository->update;
  recordToOutbox(RecordUpdated); enqueue([afterUpdate,afterSave]) }`.
- **delete**: BeforeHookRunner::run([beforeDelete]) outside txn → `DB::transaction{ delete; recordToOutbox;
  enqueue([afterDelete]) }`.
- AFTER enqueue is INSIDE the txn (atomic). A rolled-back write ⇒ no delivery row ⇒ no after-hook. Worker
  sends only post-commit.
- When `config('mozia.lifecycle_hooks.available')` is false, OR no active hook matches: behaviour is byte-for-
  byte the existing path (zero overhead, one indexed existence check).

## 6. Recursion / ordering / failure / timeout / concurrency / retry
- Recursion: ctx carries `depth`; API requests from a hook echo `Mozia-Hook-Depth`. Before running hooks,
  if `depth >= max_depth` → before-hooks are **blocked** (write fails `422`, outcome `blocked`); prevents
  infinite hook→write→hook loops. after-hook deliveries carry depth+1.
- Ordering: deterministic `priority ASC, id ASC`; specific event before generic (§1).
- Failure: before = fail-closed (reject/unavailable both fail the write). after = retry, then `failed` + history.
- Timeout: before bounded by config (short); after bounded per attempt.
- Concurrency: update uses snapshot+FOR UPDATE stale check (§5); before-hook chain length bounded.
- Retry: before = none (synchronous). after = jittered exponential backoff, claim-fenced worker, max_attempts.

## 7. REST API (additive; existing routes unchanged — backward compatible)
Base `/api/apps/{app}/lifecycle-hooks`. Authz: server key capability `lifecycle_hooks.read` /
`lifecycle_hooks.manage`, OR dashboard session gated by the **App policy** (resolve AppContext — do NOT
repeat the push AppContext-null gap). App key / anon → 401; wrong-capability key → 403.
- `GET  /`                      list (secret never included)
- `POST /`                      create → **201**, response includes `secret` EXACTLY ONCE
- `GET  /{hook}`                show
- `PATCH /{hook}`               update (url/active/priority/timeout_ms/transform_allowed/description; not secret)
- `DELETE /{hook}`              delete
- `POST /{hook}/activate` · `/{hook}/deactivate`
- `POST /{hook}/rotate-secret`  → new secret revealed once
- `GET  /{hook}/executions`     paginated history/diagnostics
- `POST /{hook}/test`           synthetic signed request to the hook; records an execution; no record write
Error codes: `LIFECYCLE_HOOK_REJECTED` (422), `LIFECYCLE_HOOK_UNAVAILABLE` (422), `LIFECYCLE_STALE_RECORD`
(409), `LIFECYCLE_HOOKS_UNAVAILABLE` (503 when feature off and a manage call needs it — mirror webhooks).

## 8. SDK / CLI (LOCAL ONLY — no publish, no version bump, no release)
- `@mozia/js/server` (server entry only; never in client bundle): `client.lifecycleHooks.{list,create,get,
  update,delete,activate,deactivate,rotateSecret,executions,test}`. Mirror `client.webhooks.*`.
- CLI `mozia lifecycle-hook {list,create,show,update,delete,activate,deactivate,rotate-secret,executions,test}`.
- Client SDKs: NO lifecycle hook send/manage (server-only), same boundary as webhooks.

## 9. Security invariants (MUST hold — independent review gate)
Preserve: authentication, ACL, tenant isolation (app-scoped), protected-write, capability model. Hooks
management privileged. Execution re-validates authz inside the txn. SSRF reuse (HTTPS/443 public only,
A/AAAA pinned, no redirects, TLS verify, bounded response). Secrets encrypted + redacted. Fail-closed for
unavailable/invalid active before-hooks. No in-process code exec. Cloud-code `cloud_hooks` stays disabled.

## 10. Qualification gates (executed, not just written)
before/after execution+ordering · validate/reject/transform · rollback⇒no-after · concurrent-writes stale ·
cross-app & cross-user isolation · SSRF/redirect/timeout/signing/credential · recursion/retry · existing
record-write + Push + Webhooks regressions · fresh install + 1.4.0→1.5.0 upgrade · PG16 + MySQL8.4 +
MariaDB10.11 + MariaDB11.4 · dashboard build + SDK/CLI tests. Do not weaken existing assertions.
