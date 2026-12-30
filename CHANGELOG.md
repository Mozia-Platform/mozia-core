# Changelog

## 1.7.2

Docker image build fix. **No schema change, no API change, no application code change; all BETA
classifications unchanged.**

- **Docker: the image builds again.** The floating `php:8.3-fpm-alpine` base moved to Alpine 3.25,
  whose repository rejected the build's `-dev` packages (`musl-dev` needs a newer `musl` than the
  image ships) and has no `postgresql16-client`, which the PostgreSQL 16 backup tools require. The
  base is now pinned to `php:8.3-fpm-alpine3.24`, the Alpine release the published images were built
  on (PostgreSQL client 16.16, `mariadb-client` 11.8), and the build dependencies install with
  `apk add --upgrade`.
- **Docker: build failures are no longer masked.** The extension build chain ended in `|| true`,
  so a failed install surfaced only at the later extension-load check. It now stops at the failing
  instruction.
- **README:** the Quick Start clones `v1.7.2`. (The README inside the `v1.7.1` tag still clones
  `v1.1.1`.)

## 1.7.1

Developer-experience and documentation refinement. **No schema change, no API change; all BETA
classifications unchanged.** Qualified on CircleCI (quality-and-frontend + the PostgreSQL 16 backend on
PHP 8.2 and 8.4).

- **Dashboard: a per-collection `access_policy` editor (BETA).** Set the parent relation field, the
  create-child permission, the client-read-ACL handling (`reject` inherits read only / `narrow` lets the
  record's own read ACL further restrict) and the exposed author, with inline validation and a clear
  notice of the authorization impact of a policy change. Built on the existing collections API;
  authorization is unchanged (`app.update` / `collections.update`).
- **Dashboard: collection schema-save errors are surfaced inline** instead of failing silently.
- **`CollectionResource` exposes `access_policy`** to managing callers (the same disclosure gate as the
  permission maps).
- **Security: cleared 16 Composer advisories** with the smallest compatible updates (phpseclib 4.0.5,
  mtdowling/jmespath.php 2.11.0, laravel/fortify 1.45.0, and its required laravel/passkeys 0.3.1 and
  web-auth/webauthn-lib 5.3.19). No dependency-constraint changes; no SDK/CLI version changes.

## 1.7.0

**Advanced Record Authorization & Membership Policies.** A generic, opt-in, backward-compatible
capability: a collection may carry a nullable `access_policy` that derives a child record's read from
its parent and assigns an immutable author server-side. When `access_policy` is null, behaviour is
byte-identical to 1.6.2. One additive, reversible migration (nullable `collections.access_policy`); no
other schema change. The capability is **BETA / opt-in**; all other BETA classifications are unchanged.

- **Parent-derived read.** For an inheriting collection a child's read is `read(P, R) AND narrowing(P, C)`:
  the parent's CURRENT read rule is mandatory (so revoking a member is ONE write to the parent — no child
  ACL is rewritten), and the child's own `acl.read` may only further restrict. Enforced on every surface:
  single read, list/count/cursor, search, `?include=` relation includes, the Functions broker, realtime
  delivery, and create/update/delete. A malformed policy fails closed.
- **Server-assigned, immutable authorship.** When the policy names an `author.field`, Core fills it from
  the authenticated creator and refuses a forged value on create and a changed value on update
  (`FIELD_SERVER_ASSIGNED`); readers see an authoritative `author {id, name}`. Applies to author-only
  policies too, not just inheriting ones.
- **F7 — authorization-aware search / count / pagination.** The inheriting-child read ACL is now a WHERE
  clause (an EXISTS-on-parent predicate), proven equal to the model decision per engine, so a listing and
  a search over an inheriting collection count and page over exactly the readable set: `meta.total` is
  exact, cursors are real, and a parent-granted child the member did not author is found. The existing
  guard still withholds total/cursors on any SQL↔model disagreement, so completeness never comes at the
  cost of disclosure.
- **D14 — dashboard access.** A dashboard user is never given app-user parent-derived membership; the app
  owner and super admin keep their pre-existing explicit administrative read; a non-owner dashboard member
  reads an inheriting child only through the child's own ACL — fail closed, no implicit admin bypass.
- **F8 — public keys are parent-gated.** A public key (one shipped inside a client) is anonymous, so on an
  inheriting collection it is now gated by the parent exactly as an app user without an id is — across
  read, list, count, search, `?include=` and realtime. It reads a child only when the parent is
  public/unrestricted-readable AND the child narrows open; otherwise it is denied. This closes a bypass
  where, under `child_read_acl: narrow`, a child with a null or public read reached a public key without
  the mandatory parent check. Secret keys (backends) keep their unrestricted-only reach; non-inheriting
  behaviour is unchanged.
- **Deletion / nesting semantics.** Exactly one level of inheritance; a self-referential parent, a parent
  that itself inherits, and a parent relation whose `on_delete` is `nullify` are all refused at save time.
  Soft-deleting a parent fails every child closed. `manage: creator_and_acl` delegation is refused until
  implemented.
- **Write-side integrity (F1/F2/F3).** Cross-conversation injection, forged sender, and retained-history
  access after removal are all closed generically in Core — no chat-specific logic. Qualified on
  PostgreSQL 16, MySQL 8.4, MariaDB 11.4 and MariaDB 10.11.

Closes the Secure Chat F1/F2/F3 security gates generically. The Secure Chat example remains
publication-gated (private) pending its own harness acceptance and explicit approval.

## 1.6.2

Maintenance release — **delivery reliability**. No new features; no schema change; no API or
response-shape change. All currently-BETA features remain BETA. Resolves the retry-exhaustion
follow-up noted under 1.6.1.

- **Bounded crash-before-record re-dispatch across Functions, Webhooks, Lifecycle Hooks and Push.** A
  delivery/invocation worker atomically claims its row — incrementing `attempts` — before doing the
  work, then records the outcome under the same claim fence. A worker killed *between* the claim and
  that record write (a `queue:work --timeout` SIGALRM, an OOM, a SIGKILL on an over-long run) left a
  `Processing` row the dispatch reconciler re-dispatched — but the attempt cap was consulted only on
  the *retryable-result* path, never on this crash-before-record path, so a job that reliably kills its
  worker could be re-dispatched without bound. Each worker now, immediately after its successful fenced
  claim, terminalizes **under its own fence** any claim whose post-increment `attempts` exceed
  `max_attempts`, without executing or sending again. The final legitimate attempt (`attempts == max`)
  still runs; only the crash-abandoned `(max+1)`-th claim is stopped.
- **Confirmed failure vs. unknown outcome.** The terminalized outcome is recorded as **unknown**, not
  as a confirmed failure: an abandoned earlier attempt may already have dispatched the external request
  (`RETRY_EXHAUSTED` for Functions; `retry_exhausted_outcome_unknown` for webhook / lifecycle / push).
  This is distinct from a *confirmed* failure reason such as an `http_503` on the final attempt. A
  terminal `Failed` status does **not** assert the external provider never accepted the delivery.
  Delivery is still **at-least-once**: duplicate side effects remain possible and documented — this is
  **not** exactly-once and **not** duplicate-free. The fix bounds the *number of executions*
  (≤ `max_attempts`); it does not eliminate duplicates.
- **Push: ambiguous exhaustion is no longer re-dispatched without bound.** When the provider outcome
  was ambiguous *and* the attempt budget was spent, the delivery was set to the **non-terminal**
  `OutcomeUnknown` state, which the reconciler treats as due and re-dispatched. It now terminalizes as
  `Failed` (outcome unknown). The under-budget ambiguous path is unchanged — still retried with backoff.
- **Operator-override hardening.** An empty `MOZIA_FUNCTIONS_MAX_ATTEMPTS` (→ 0) is now floored to 1, so
  a blank override cannot make the claim-time guard reject every first attempt.
- **Reconcilers unchanged (dispatch-only).** Only the fence holder terminalizes a row; a reconciler
  never does, so a still-active (non-stale) delivery can never be terminalized out from under a live
  worker. Claim fencing, cancellation, bounded backoff, stale-worker reclaim, authorization, tenant
  isolation and at-least-once semantics are all preserved.

No SDK or CLI changes accompany this release (`@mozia/js` and `mozia-cli` versions are unchanged).

## 1.6.1

Maintenance release for the **Functions Runtime** (still **BETA**, off by default). No new features; no
schema change; no API or response-shape change. All currently-BETA features remain BETA.

- **Functions async timeout invariant surfaced in `mozia:deployment-check`.** A function's wall-clock
  budget (`max_timeout_ms`, operator-tunable with no ceiling) also runs under two operator-owned clocks
  Core cannot enforce at runtime: the queue's `retry_after` and the worker `--timeout`. The internal
  claim fence (`reclaimFloorSeconds = ceil(max_timeout_ms/1000)+60`, shared by the runner, the dispatch
  reconciler, and the sandbox prune) already prevents a second *execution* when they are too low. The
  new `functions` deployment-check row reports the state and **fails in production** when `retry_after`
  is at or below the max execution time, naming the exact seconds and the `queue:work --timeout`
  requirement. It is explicit that the remaining risk is queue thrash / a worker killing the invocation
  mid-run, **not** double execution. At-least-once delivery is unchanged — it is not duplicate-free.
- **Removed the inert scoped-token minter.** The `mzfn_` bearer token minted for `allow_net` functions
  was never delivered to the sandbox and never verified; the in-process stdio broker has always been the
  sole function→Core channel (and it enforces the resolved execution identity). The dead minter stamped
  a fixed broad capability set regardless of identity — a latent escalation footgun if ever wired to a
  verifier — so it, its `functions.mozia_token_ttl` config key, and the unreachable `mzfn_` log
  redaction were removed. No behavior change; the broker path is unchanged and still covered by the
  gated Functions E2E.
- **Docs/SDK consistency.** The security/operations docs and the internal contract now state the broker
  is the only Core-access channel (no bearer token). `@mozia/js` 0.8.1 drops response fields Core never
  returns (type-only; no runtime change).

> **Known follow-up (next stabilization task, not fixed here):** a worker killed *between* claiming an
> invocation and recording its result (e.g. a `--timeout`/SIGKILL on an over-long run) is re-dispatched
> by the reconciler with no attempts cutoff on that crash-before-record path (`max_attempts` bounds only
> retryable isolation faults). The out-of-process, byte-capped sandbox and the claim fence bound the
> blast radius, but a reliably worker-killing function can be retried indefinitely. Tracked for a focused
> retry-exhaustion fix.

## 1.6.0

**OSS Functions Runtime (BETA, off by default, fail-closed).** Executes JavaScript **out of process**
in an isolated sandbox — never in the Laravel process, and separate from the still-disabled in-process
CloudCode. Disabled unless `MOZIA_FUNCTIONS_AVAILABLE=true`, and even then fail-closed: without a
healthy hostile-code-safe isolation provider (gVisor/`runsc` on Linux) every invocation is rejected,
unless an operator takes two explicit opt-ins to run the unsafe `deno-subprocess` provider for trusted
code. Scoped Core access (`allow_net`) travels over an in-process stdio broker (`context.mozia`), never
the network, under an explicit execution identity (caller-scoped is clamped to the invoker's own ACLs;
service-scoped is manage-authorized). Sync and async (claim-fenced worker + dispatch reconciler +
sandbox orphan sweep) invocation, write-only encrypted secrets, bounded output/logs/broker calls, and a
lifecycle-hook→function target (after-events). Additive upgrade from 1.5.0 (four new tables); rollback
is destructive — back up first. See the Functions Runtime docs. **BETA; not claimed production-stable.**

## 1.5.0

Lifecycle Hooks (self-hosted, HMAC-signed external HTTP before/after record hooks):

> **Lifecycle Hooks are BETA.** The feature is present but inert until an operator creates an active
> hook; there is zero overhead on the record-write path when no hook matches. An **active before-hook
> is fail-closed**: if it rejects, or its endpoint is unavailable / non-200 / times out / returns an
> unparseable or oversized body, the write fails (`422`). After-hook delivery is at-least-once with no
> ordering or exactly-once guarantee — deduplicate on the `Mozia-Hook-Correlation-Id`. BETA is not
> claimed production-stable: the full CI qualification matrix and controlled real-HTTP / live-TLS
> acceptance are owner-gated release gates (see the qualification report), not yet run.

- **Separate subsystem from CloudCode.** Lifecycle Hooks are external HTTP callbacks, NOT in-process
  code execution. The legacy CloudCode `cloud_hooks` system stays **DISABLED and unchanged**
  (`assertNoActiveHooks()` in RecordService is untouched, Phase-0 invariant preserved). Lifecycle
  Hooks have their own tables, config, routes and capabilities.
- **Deterministic event taxonomy.** `beforeCreate afterCreate beforeUpdate afterUpdate beforeDelete
  afterDelete beforeSave afterSave`. A create fires `beforeCreate`/`beforeSave` then
  `afterCreate`/`afterSave`; update fires the `*Update`/`*Save` pair; delete fires `beforeDelete` /
  `afterDelete`. Specific event runs before generic (`beforeCreate` before `beforeSave`); within one
  event, hooks run `priority ASC, id ASC` (stable).
- **BEFORE hooks run outside the DB transaction** (no row/quota lock is ever held across an external
  call); the result is re-validated (field/schema/ACL) inside a short transaction before the write. A
  before-hook may `allow` (proceed), `allow` + `data` with `transform_allowed` (rewrite the write
  payload, then re-validated), or `reject` (`422 LIFECYCLE_HOOK_REJECTED`, reason surfaced). A
  concurrent change between the hook and the write fails closed with `409 LIFECYCLE_STALE_RECORD`
  (snapshot + `FOR UPDATE` re-check on update).
- **AFTER hooks are enqueued inside the write transaction** (atomic): a rolled-back write emits no
  delivery row and therefore no after-hook. A claim-fenced worker delivers post-commit only, with
  bounded jittered-backoff retries up to `max_attempts`, delivery history and abandoned-job recovery,
  mirroring the 1.4.0 webhook worker.
- **HMAC-SHA256 signing (scheme `v1`), reusing the Webhooks signer:**
  `Mozia-Hook-Signature: v1=<hex over "{timestamp}.{rawBody}">`, with `Mozia-Hook-Id/-Event/-Phase/
  -Timestamp/-Correlation-Id/-Depth`. Signing secret generated server-side, stored **encrypted**
  (never serialized), revealed **exactly once** at create and `rotate-secret`.
- **SSRF-safe transport REUSED from Webhooks** (the same `SafeCurlWebhookTransport` + IP policy
  instances — no duplicate SSRF surface): HTTPS/443 public destinations only; resolve all A/AAAA and
  reject if any is blocked; pin the validated IP to the connection (no DNS rebinding); redirects and
  proxy off; TLS verification on; bounded response. An after-delivery snapshots its destination URL at
  enqueue, so changing a hook's URL cannot redirect an already-queued delivery.
- **Recursion guard.** The context carries a `depth`; API requests originating from a hook echo
  `Mozia-Hook-Depth`. At `depth >= max_depth` before-hooks are **blocked** (write fails `422`, outcome
  `blocked`), preventing infinite hook→write→hook loops; after-deliveries carry `depth+1`.
- **Privileged REST management API** (`/api/apps/{app}/lifecycle-hooks`): list/create/show/update/
  delete, activate/deactivate, rotate-secret, paginated execution history, and a synthetic signed
  `test` request that records an execution without writing a record. Server API key
  `lifecycle_hooks.read` / `lifecycle_hooks.manage`, or a dashboard session gated by the **App policy**
  (AppContext resolved — the push-style AppContext-null gap is not repeated). A Dashboard UI, a
  JavaScript server SDK (`@mozia/js/server`, server-only `client.lifecycleHooks.*`), and CLI commands
  (`mozia lifecycle-hook …`) ride the same privileged surface.

Database & qualification:

- Three additive tables (`lifecycle_hooks`, `lifecycle_hook_executions`, `lifecycle_hook_deliveries`)
  with FKs, a uniqueness constraint and indexes; no existing table is altered. The `url` is carried
  with an index-safe `url_hash` surrogate (MySQL index key-length safe).
- Lifecycle engine + integration suite 20 tests green on **PostgreSQL 16, MySQL 8.4, MariaDB 10.11 and
  MariaDB 11.4** (focused local). Full lifecycle feature suite 51 passed / 177 assertions on
  PostgreSQL 16 (engine + REST API + Dashboard); REST API also re-run green on MySQL 8.4. Full release
  matrix (the 8-cell engine×PHP CI matrix): **owner-gated, not run** under the zero-CI constraint.
- Fresh install and **1.4.0 → 1.5.0 upgrade** verified additive + reversible (PostgreSQL): all six
  migrations (three webhook + three lifecycle) apply; rolling back the three lifecycle migrations drops
  exactly them with core tables intact; no `ALTER` of any existing table. Rollback is destructive (it
  drops the new lifecycle tables and any execution/delivery history) — back up before upgrading.
- Regressions held: record-write path 165+ passed (inert when no hook / feature off); Webhooks suite
  132 passed / 15 network-skipped (the shared transport `exchange()` addition reuses one SSRF path);
  CloudCode Phase-0 integrity 60 passed (in-process `cloud_hooks` unchanged, still disabled).

Security:

- Independent security review PASS (10/10 invariants). Two findings fixed + regression-tested: before-
  update hooks now fire on ACL-only updates (fail-open gate closed); specific-before-generic ordering
  enforced in SQL. Preserved: authentication, ACL, app-scoped tenant isolation, protected-write and the
  capability model; hook management is privileged; execution re-validates authz inside the transaction;
  secrets encrypted and redacted; fail-closed for unavailable/invalid active before-hooks; no in-process
  code execution. Note: `Mozia-Hook-Depth` is a cooperative, client-settable bound (blast radius is the
  operator's own app) — strip it from untrusted inbound traffic.

Lifecycle Hooks maturity: BETA. See the release maturity recommendation in the qualification report;
Lifecycle Hooks are not claimed production-stable until that classification is published.
## 1.4.1

Security maintenance over 1.4.0. **Dependency security only — no functional, API, schema, or behaviour
changes.**

- **Dependency security.** Patched a batch of advisories disclosed 2026-12-16/17 within the existing
  major constraints: guzzlehttp/guzzle 7.18.0 -> 7.19.1 (proxy-header/HTTP-proxy on CLI servers),
  the Symfony 7.4 components (http-foundation, http-kernel, mime, serializer, error-handler, mailer,
  routing) 7.4.26 -> 7.4.27, and the dev build tool vite -> 7.3.8 (dev-server RCE, dev-only). No
  runtime API surface changes. `composer audit --locked` and `npm audit --audit-level=high` are clean.
- **Tooling compatibility.** laravel/pint moved to the lowest patched line (1.27.1 -> 1.30.7) for its
  own advisory; pint.json disables the preset's new `fully_qualified_strict_types` fixer so the house
  style is unchanged (zero source restyle) — a configuration change, not a code change.

## 1.4.0

Webhooks (self-hosted, HMAC-signed outbound delivery):

> **Webhooks delivery is at-least-once, not exactly-once.** A receiver may get the same event more
> than once (retries, at-least-once fan-out) and ordering is not guaranteed. Deduplicate on the
> stable event id (`Mozia-Webhook-Event-Id`). An HTTP 2xx means the endpoint accepted the request,
> not that it finished processing it. Webhooks are DISABLED until an operator creates a subscription.

- App-scoped subscriptions to `record.created` / `record.updated` / `record.deleted`, with an
  optional per-collection scope. HTTPS-only endpoints; signing secret generated server-side, stored
  encrypted (never serialized), revealed exactly once at create and rotate-secret.
- Transactional outbox: the event row commits atomically inside the record-mutation transaction
  (a rolled-back write emits no event); an idempotent, claim-fenced reconciler fans out one delivery
  per subscription and dispatches an async worker with bounded jittered-backoff retries, delivery
  history, manual retry, and abandoned-job recovery. Core behaviour is unchanged when webhooks are off.
- HMAC-SHA256 signing: `Mozia-Webhook-Signature: v1=<hex over "{timestamp}.{rawBody}">`, with
  `Mozia-Webhook-Id/-Event-Id/-Timestamp`. Verify over the exact raw body, constant-time, within a
  replay window.
- SSRF-safe transport: HTTPS/443 public destinations only; resolve all A/AAAA and reject if any is
  blocked; pin the validated IP to the connection (CURLOPT_RESOLVE — no DNS rebinding); redirects and
  proxy off; TLS verification on; bounded response. Operator-only private-network escape hatches.
- A delivery snapshots its destination URL at fan-out, so changing a subscription's URL cannot
  redirect an already-queued delivery to a new destination.
- Privileged REST management API (server API key `webhooks.read`/`webhooks.manage`; dashboard sessions
  gated by the App policy — closing the push-style AppContext-null gap), a Dashboard UI, a JavaScript
  server SDK (`@mozia/js/server`, server-only), and CLI commands (`mozia webhook …`).

Database & qualification:

- Webhook suite 130 tests / 265 assertions per engine on PostgreSQL 16, MySQL 8.4, MariaDB 10.11 and
  MariaDB 11.4 (focused local). Full release matrix: see the CI qualification manifest.
- Released 1.3.0 → 1.4.0 upgrade replay verified on all four engines (21/21 assertions each): the
  webhook schema is additive (three new tables + FKs/uniques), webhooks are disabled by default (no
  subscriptions/events/deliveries are created, so no unsolicited outbound request), and existing
  applications, collections, records, users, sessions, API keys, files, Push providers and
  notification history survive unchanged. Rollback is destructive (it drops the new webhook tables and
  any delivery history) — back up before upgrading; it is not lossless.
- Controlled real-HTTP end-to-end delivery verified against a loopback receiver (signed request
  independently verified over the raw body; redirect not followed; retry→deliver with a stable event
  id; oversized response bounded; disabled subscription never delivered). Live TLS certificate
  validation (trusted-accept / untrusted-reject / hostname-mismatch-reject) and timeout/response-limit
  enforcement verified against a controlled TLS receiver.

Also in 1.4.0 (carried from 1.3.1):

- **Fix: push delivery fatalled on asynchronous queues.** `SendPushNotificationJob::backoff(int)`
  shadowed Illuminate\Queue\Queue's reserved `backoff()`, fatalling push dispatch + manual retry on
  the database/redis queues used in production. Renamed to `backoffSeconds()`; adds a regression on
  the async database queue. (The webhook delivery job carried and fixed the same collision.)
- **Dependency security.** laravel/framework 12.77.0, laravel/mcp 1.4.0, phpseclib/phpseclib 4.0.4,
  nesbot/carbon, spomky-labs, web-auth + patched transitives; dompurify override 3.5.1. composer
  audit + npm audit --audit-level=high pass.

Webhooks maturity: see the release maturity recommendation in the qualification report. Webhooks are
not claimed production-stable until that classification is published.

## 1.3.1

Patch release over 1.3.0.

- **Fix: push delivery fatalled on asynchronous queues.** `SendPushNotificationJob` declared a
  private `backoff(int)` that shadows the name Illuminate\Queue\Queue reserves: `getJobBackoffs()`
  calls `$job->backoff()` (no args, from the queue's own scope) on every dispatch to a non-sync
  queue, so push dispatch and manual retry fatalled on the database/redis queues used in production.
  The sync-queue test harness masked it. The job schedules its own retries on the delivery row via
  `next_attempt_at`; the helper is renamed to `backoffSeconds()`. Adds a regression that reproduces
  the fault on the database queue.
- **Dependency security.** Patched advisories against the pinned dependencies (unchanged since 1.3.0):
  laravel/framework, laravel/mcp, phpseclib/phpseclib, nesbot/carbon, spomky-labs, web-auth and
  patched transitives within their existing major constraints; dompurify override 3.4.17 → 3.5.1
  (DOMPurify SAFE_FOR_TEMPLATES bypass). `composer audit` and `npm audit --audit-level=high` pass.

No functional changes to Push behaviour, the API, the schema, or any other subsystem.

## 1.3.0

Push notifications (self-hosted, bring-your-own-credentials):

> **Push notifications ship as BETA / experimental.** Real-device APNs/FCM delivery has not been
> independently verified. `provider_accepted` means the provider accepted the request, not that the
> device received the notification; duplicate delivery is possible and there is no exactly-once
> guarantee. Push is not production-stable in this release.

- FCM HTTP v1 and APNs providers; per-app encrypted, write-only BYOC credentials (redacted in responses).
- Session-scoped installation self-management (`/api/apps/{app}/me/installation`), masked device tokens,
  and server-key send (`push.send`) gated by capability (keys) or the dashboard push policy.
- Explicit broadcast, per-app availability (501 when no provider), idempotency (409 on conflict),
  scheduling, bounded retry, delivery history, claim-fenced workers, and honest delivery statuses
  (`provider_accepted` is provider acceptance, not device receipt; `outcome_unknown` for ambiguity).
- The authorization fix: dashboard `push.read`/`push.send` are enforced server-side (PrincipalDTO),
  closing a bypass where the push routes did not resolve the app context.

Database:

- Qualified on PostgreSQL 16, MySQL 8.4, MariaDB 10.11 and MariaDB 11.4, each on PHP 8.2 and 8.4
  (full eight-cell matrix: 3444–3445 passed, 0 failed, 0 risky). Fresh install verified per cell.
- Released 1.2.0 → 1.3.0 upgrade replay verified on all four engines (18/18 assertions each): the Push
  schema is additive (nullable `installations.app_session_id`, new tables + FKs), no provider is
  silently enabled, and legacy data/installations survive. Rollback is destructive (it drops the new
  Push tables/data and the installation↔session link) — back up before upgrading; it is not lossless.
