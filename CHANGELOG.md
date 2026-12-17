# Changelog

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
