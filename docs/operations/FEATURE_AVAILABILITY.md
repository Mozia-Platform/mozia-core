# Core feature availability

What a Mozia Core 1.0 server serves, what it refuses, and how it says so. The rule: a
feature this release does not serve is **refused with a documented error and no side
effect**. It is never answered as though it worked, and it never takes a supported
operation down with it.

| Status | Meaning |
|---|---|
| **Supported** | Part of Core 1.0 and covered by its test suites. |
| **Conditional** | Supported when the deployment provides what it needs; refused with a reason otherwise. |
| **Disabled** | Code and stored data exist, but Core 1.0 cannot serve the feature. Requests are refused. |
| **Not included** | Not part of Core. It may be provided by an extension the deployment installs. |

## Features

| Feature | Status | Default | When unavailable |
|---|---|---|---|
| Collections, records, queries, files | Supported | on | — |
| App users, sessions, roles, record ACL, field visibility, app keys | Supported | on | — |
| Dashboard, first-admin bootstrap (`mozia:bootstrap-admin`) | Supported | on | — |
| Dashboard self-registration | Supported, opt-in | **off** | `/register` answers 404 (REL-05) |
| Realtime subscriptions | Conditional | derived | `POST /realtime/subscribe` → **503 `REALTIME_UNAVAILABLE`** |
| DevTools | Conditional, opt-in | **off** | API → **404 `DEVTOOLS_DISABLED`**; pages → 404 |
| Push notifications | Disabled | — | `POST /push/send` → **501 `PUSH_UNAVAILABLE`** |
| Cloud Code (functions and hooks) | Disabled | — | create, edit, activate, invoke → **503 `CLOUD_CODE_DISABLED`** |
| Payments (Stripe plugin) | Not included, opt-in | **off** | routes absent → 404 `NOT_FOUND` |
| Billing and quotas | Not included | off | no routes → 404 `NOT_FOUND` |

### Realtime (conditional)

Needs a Pusher-protocol transport (Reverb, Soketi, Pusher) with credentials, and a worker
on the `realtime` queue. Without a transport, subscribing is refused before a channel is
issued, and record writes queue no broadcast work. If the realtime queue rejects a job,
the event is dropped and logged; **the record write still succeeds** (realtime does not
promise delivery). Authentication runs before the refusal, and channel authorization is
unchanged. See [DEPLOYMENT_MODES.md](DEPLOYMENT_MODES.md).

Delivery (REL-09B):
- **One queue hop.** A write queues one job per event on the `realtime` queue, after the
  write's transaction commits. A write that rolls back queues nothing. That job checks
  each subscriber's access and field visibility at run time, then sends to the transport
  directly. Nothing goes through the `default` queue.
- **Best effort, at most once.** If the transport cannot be reached (connection refused,
  DNS, timeout, TLS), the job logs `Realtime transport unreachable; event dropped.` once.
  It skips that event's remaining subscribers and ends normally. Nothing is retried and
  nothing lands in `failed_jobs`, so an outage costs at most one HTTP timeout per event.
- **Per-payload errors don't stop others.** A server error about one payload is logged,
  and the other subscribers are still sent to.
- **No buffering.** Events written during an outage are not delivered later.

Event identity (N3):
- **One event per write.** Each record write gets its own event id (a ULID) when it is
  announced, and the job claims that id in the cache before sending. The claim lasts
  `MOZIA_REALTIME_EVENT_DEDUP_TTL` seconds (default 300, never less than 1; one key of
  fixed length per event that has subscribers). The default outlasts the queue's
  `retry_after` (90 s) plus the job's backoff (5 + 10 + 15 s); because the key is the
  event's own id, a long window never suppresses a different write. A repeat of the same
  event is sent once: the event raised twice, the broadcaster registered twice, or the job
  handed out again within that window. **After the claim expires, a redelivered job is
  sent again.** Keep `MOZIA_REALTIME_EVENT_DEDUP_TTL` above the queue's `retry_after` plus
  30 s of backoff: if you raise `DB_QUEUE_RETRY_AFTER` or `REDIS_QUEUE_RETRY_AFTER`, raise
  it too. Two writes in the same second are two events. Before N3 the key was the
  record's `updated_at`, which has whole-second precision, so the second write in a second
  was dropped as a duplicate, together with any `record.removed` it owed (RT-DEDUP-01). A
  job queued before the upgrade has no event id and is keyed by its full content instead.
- **Checked against the record as it is now.** Each subscriber's access is checked against
  the write's snapshot **and** the record's current state. A job can run after later writes,
  or before earlier ones when several workers share the queue. A subscriber who lost access
  since the write receives `record.removed`, possibly once for each queued update, and never
  the content of the earlier write. Fields hidden since the write stay hidden. The record's
  creator is admitted as over REST.
- **Retries.** A job that fails before it sends to anyone gives back its claim and is retried
  (3 tries). A job that fails part-way logs `Realtime fan-out interrupted; event dropped for
  the remaining recipients.` and is not retried, so nobody receives the event twice.
- **No delivery or ordering guarantee.** Delivery is best effort and at most once within the
  claim window. An event can be missed (outage, disconnect, a failure part-way). A job that
  the queue hands out again after the claim expired (more than
  `MOZIA_REALTIME_EVENT_DEDUP_TTL` seconds later) repeats it, as can the extra
  `record.removed` above. Events
  handled by different workers can arrive out of order.
  Clients must treat events as hints: apply them idempotently by record id, and re-run an
  authoritative query when a subscription becomes ready and after every reconnect.

Realtime is **Beta**. A two-client run against a local Reverb passed (REL-09, REL-09B; PHP
8.4, PostgreSQL 18). The same two-client run passed in the Core 1.0.0 qualification on
PostgreSQL 16 with PHP 8.2 and 8.4 (gate G13, 19/19 checks).

### DevTools (conditional)

Off unless `MOZIA_DEVTOOLS_ENABLED=true`. The switch is enforced on the server for every
DevTools page and API route, not only in the Dashboard. When it is on, each route still
needs the app permission `devtools.read` (replay: `devtools.replay`); payloads, query plans
and bindings are redacted. "Replay" returns the stored, redacted request and re-sends
nothing. `mozia:deployment-check` warns when DevTools are on in production.

### Push (disabled)

The bundled providers cannot deliver. One uses the legacy FCM HTTP API, which Google has
shut down; the other calls APNs without the provider token APNs requires. So sending is
refused **before validation and before anything is queued**. A delivery job queued before
the upgrade is skipped without calling either provider. Devices still register their
installations, and stored installations are kept.

### Cloud Code (disabled)

Nothing can run a function or a hook. Listing them, **deactivating** a hook
(`PUT …/hooks/{id}` with `active: false`) and deleting one still work. Creating or editing a
function, creating a hook, activating one, or re-pointing an active hook is refused.

A hook that was **already active** stays in force, and it fails closed. Writes to its
collection answer 503 `CLOUD_CODE_DISABLED`; they are never let through without the logic
the hook was meant to apply, which may have been validation. Nothing deactivates hooks
automatically. An operator does it deliberately:

```bash
php artisan mozia:cloud-code-hooks                          # report; changes nothing
php artisan mozia:cloud-code-hooks --deactivate --dry-run   # show the plan; changes nothing
php artisan mozia:cloud-code-hooks --deactivate             # asks for confirmation
php artisan mozia:cloud-code-hooks --deactivate --force --app=12   # one app, non-interactive
```

The report lists each active hook, its collection and what it blocks. Hooks are switched off,
never deleted. The audit log entry holds identifiers only, never function source. A second
run finds nothing to do.

A hook's collection must belong to the hook's app. Before REL-06, `POST /hooks` accepted any
app's collection id. Such a hook is matched by nothing and blocks nothing, and the command
reports it as `none: collection belongs to another app`.

### Payments (not included, opt-in)

The plugin is loaded only when `MOZIA_PAYMENTS_ENABLED=true`, and it needs
`stripe/stripe-php`, which Core does not ship. When it is not loaded, its routes do not exist
and the Dashboard does not offer it; stored plugin configuration is kept. When it is enabled
without the SDK, `create-intent` answers **501 `PAYMENTS_UNAVAILABLE`**; without an app
secret key, **503 `PAYMENTS_NOT_CONFIGURED`**. Neither answer is a 500 or names the missing
piece. `mozia:deployment-check` fails when payments are enabled but the SDK is missing.

### Billing (not included)

Core binds no-op quota services and exposes no billing routes. `MOZIA_HOSTED=true` refuses to
boot without the private package. `BILLING_ENABLED=true` without a billing provider fails
`mozia:deployment-check`.

## Error contract

Every refusal has the shape `{"success": false, "message": "…", "code": "…"}` and is JSON on
every `/api/*` request, whether or not the client sent `Accept: application/json`.

| Status | `code` | When |
|---|---|---|
| 501 | `PUSH_UNAVAILABLE` | Push send |
| 503 | `CLOUD_CODE_DISABLED` | Function create/edit/invoke, hook create/activate/re-point, a write blocked by an active hook |
| 503 | `REALTIME_UNAVAILABLE` | Subscribe without a transport |
| 404 | `DEVTOOLS_DISABLED` | DevTools API with DevTools off |
| 501 | `PAYMENTS_UNAVAILABLE` | Payments opted in, SDK absent |
| 503 | `PAYMENTS_NOT_CONFIGURED` | Payments opted in, app has no secret key |
| 404 | `NOT_FOUND` | Payments or billing routes on a deployment that does not load them |

No message names a credential, a package or an internal host. Operator detail goes to
`mozia:deployment-check` and the log.

## `mozia:deployment-check`

It reports each capability and each safety setting with a state and a **severity**. It
exits non-zero only on a `critical` finding, so it can gate a deployment. It never prints a
secret, an account address or a raw driver message (`-v` adds driver messages).

| Severity | States | Examples |
|---|---|---|
| critical | `FAIL` | `APP_DEBUG=true` in production; `APP_KEY` missing or invalid; sample accounts (`example.com`, `.test`, …) in production; storage or `bootstrap/cache` not writable; PostgreSQL older than 16; database unreachable; payments enabled without the SDK; billing claimed without a provider; realtime claimed but undeliverable |
| warning | `WARN`, `DEGRADED`, `UNAVAILABLE` | not `production`; PostgreSQL newer than the target, 16; registration open in production; push credentials set but unused; active hooks blocking writes; DevTools on in production; `sync` queue; realtime unavailable |
| info | `OK`, `INFO`, `DISABLED` | a check passed; scheduler status; a feature Core 1.0 does not include |

The excluded features never fail a minimal Core deployment on their own.

## Upgrading to REL-06

- `POST /push/send` answered 200 with `queued: N`; it now answers 501 `PUSH_UNAVAILABLE`.
- `POST /functions`, `PUT /functions/{name}` and `POST /hooks` answered 201/200; they now
  answer 503 `CLOUD_CODE_DISABLED`. Activating or re-pointing an active hook is refused too.
  `POST /hooks` with another app's collection answers 422 (`errors.collection_id`).
- The Payments plugin disappears from the plugin catalog and its routes are removed unless
  `MOZIA_PAYMENTS_ENABLED=true`. Stored payment plugin rows are not touched.
- `mozia:deployment-check` has new checks, and some may now fail an existing deployment
  that was already unsafe (`APP_DEBUG=true` in production, seeded sample accounts). Its
  JSON adds a `severity` field and more capabilities; existing fields are unchanged.
- The Dashboard hides Push, Cloud Code and (when off) DevTools from its navigation. Their
  pages still open by URL and explain why the action is unavailable.
