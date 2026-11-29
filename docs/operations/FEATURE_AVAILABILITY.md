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
| App users, sessions, record ACL, field visibility, app keys | Supported | on | — |
| Dashboard members and their roles | Supported | on | — |
| App-user roles or groups | Not included | — | ACL `roles` entries name dashboard roles only; for app users they grant nothing |
| Dashboard, first-admin bootstrap (`mozia:bootstrap-admin`) | Supported | on | — |
| Dashboard self-registration | Supported, opt-in | **off** | `/register` answers 404 (REL-05) |
| Realtime subscriptions | Conditional, **Beta** | derived | `POST /realtime/subscribe` → **503 `REALTIME_UNAVAILABLE`** |
| Search (`GET /apps/{app}/search`) | Supported, **Beta** | **on**, no switch | — (see [Known limitations](#known-limitations)) |
| DevTools | Conditional, opt-in | **off** | API → **404 `DEVTOOLS_DISABLED`**; pages → 404 |
| Record version history | DevTools only | written always; readable only with DevTools on | not an audit trail (see [Known limitations](#known-limitations)) |
| Push notifications | Disabled | — | `POST /push/send` → **501 `PUSH_UNAVAILABLE`** |
| Cloud Code (functions and hooks) | Disabled | — | create, edit, activate, invoke → **503 `CLOUD_CODE_DISABLED`** |
| Outbound webhooks | Not included | — | no routes; the `webhook_key` key type authorizes nothing |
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

Core 1.1.x does not include team membership management; an app is managed by its owner
and platform super admins. The role rules below apply to member records if they exist (for
example, created directly in the database), and are enforced as described.

Who can read what (since 1.1.2):

- **Only Dashboard members.** No app key type carries `devtools.read` or
  `devtools.replay`, so every key, the master key included, gets `403`. The owner and the
  admin role hold both permissions; the editor and viewer roles hold neither.
- **Credentials never leave.** Every response passes the redactor: API and app keys (any
  `mz_…` value), session and bearer tokens, cookies, passwords, secrets, private keys,
  credentials and email addresses, wherever they appear. Key, session-token and password
  hashes are hidden from every API response, so they never reach the request log, and no
  configuration (`.env`) value is stored where DevTools reads.
- **Record diagnostics** (record versions, records by collection, query explain) also need
  `records.read`. Each record passes its read ACL and loses the fields hidden from the
  reader, as on the records API; query explain refuses a hidden field with `422`.
- **Request logs** (`GET devtools/api-logs`, the API debugger page, replay) return method,
  endpoint, status, duration, client address and redacted headers to anyone with
  `devtools.read`. The stored request and response bodies are other callers' traffic, which
  no record ACL or field privacy filtered for the reader, so they are returned only to a
  reader who may manage the app's master keys, and so could already read every record and
  field through one: the owner, a member of the system Admin role that still grants
  `keys.manage`, and a super admin (see [Keys](#keys)). For anyone else, a member of a
  custom role with `keys.manage` included, they are `null` and `bodies_withheld` is
  `true`. `keys.manage` alone, without `devtools.read`, gets `403`. `limit` is clamped to
  1–200 (default 100); up to 1.1.1 a negative `limit` returned every stored request.
- **The event log page** lists the app's analytics events, so it also needs
  `analytics.read`.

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

The app sets the price; Core checks only what the provider could never accept, and answers
it with **422 `VALIDATION_ERROR` before the provider is called** (since 1.1.2):

| Field | Accepted |
|---|---|
| `amount` | A whole number in the currency's smallest unit: a JSON integer, or a string of digits only (`"500"`, for form-encoded bodies). `500` is $5.00 in `usd` and ¥500 in `jpy`. Every JSON float (`1000.0` and `500.0` too), fractions, signs, exponents, booleans, `null`, arrays and objects are refused. |
| | From 50 (Core's floor since 1.0: $0.50, ¥50) to 99999999 (Stripe's eight-digit maximum, $999,999.99). |
| | In the three-decimal currencies `bhd`, `jod`, `kwd`, `omr` and `tnd`, the last digit must be 0 (Stripe's rule). |
| `currency` | Optional, default `usd`. A three-letter ISO 4217 code of a circulating currency, in either case; it is sent lowercase. Zero-decimal currencies (`bif`, `clp`, `djf`, `gnf`, `jpy`, `kmf`, `krw`, `mga`, `pyg`, `rwf`, `ugx`, `vnd`, `vuv`, `xaf`, `xof`, `xpf`) take whole units. |
| `metadata` | Optional object of at most 49 keys (Core adds `app_id`, replacing any sent, for Stripe's 50), names of 1–40 characters without `[` or `]`, values that are strings or numbers of up to 500 characters. |

The provider still decides whether the account can charge in a currency and any
per-currency minimum above 50 (for example HKD 4.00); a refusal there is the existing
`400` "Payment provider rejected the request." These limits come from Stripe's documented
PaymentIntent rules; Core does not query Stripe for them.

### Billing (not included)

Core binds no-op quota services and exposes no billing routes. `MOZIA_HOSTED=true` refuses to
boot without the private package. `BILLING_ENABLED=true` without a billing provider fails
`mozia:deployment-check`.

## Known limitations

What Core 1.1.2 does **not** do, or does only partly. Each item is current behaviour, not a
plan. Design around these; [TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md) shows the pattern
for policies Core does not enforce itself. What 1.1.2 changed is in
[RELEASE_NOTES_1.1.2.md](RELEASE_NOTES_1.1.2.md).

### App users

- **Signup is open and cannot be turned off.** `POST /apps/{app}/auth/signup` needs no
  key, is always on, and has no per-app switch or allow-list. Anyone who knows the app id
  can create an account. A grant to "all app users" (a collection's
  `app_user_permissions`, `read.public: true`, or a record with no `read` grant) is
  therefore a grant to anyone who signs up.
- **Email verification is not required to act.** Verification exists
  (`verify-email`, `resend-verification`), but login and every app-user request work
  without it.
- **No disable, ban or delete.** There is no API or Dashboard action to disable, ban or
  delete an app user. The only control is "sign out everywhere"
  (`POST /apps/{app}/app-users/{appUser}/sessions/revoke`), and the user can sign in again
  afterwards.
- **No app-user roles or groups.** App users have no role or group. In a record ACL,
  `read.roles`, `write.roles` and `field_access.*.roles` name **dashboard** roles and are
  evaluated for dashboard members only; for app users they grant nothing (fail closed).
  The app roles managed under `/apps/{app}/roles` are dashboard-member roles. To share a
  record with several app users, list each id under `read.app_users` / `write.app_users`.

### Keys

- **Non-master keys read only records with no `read` grant.** Public keys and every
  secret key except the master key read only records whose ACL has **no** `read` grant.
  Since 1.1.1 (F4) every record an app user creates carries one, so these keys get `404`
  for every app-user-created record. Only the master key reads them, and it also manages
  the app's keys, roles, sessions, settings and billing. There is no least-privilege key
  that reads every record. Details: [APP_KEYS.md](../APP_KEYS.md).
- **The read rule does not hold against a key that can write.** A `rest_api_key`, `write`
  or `admin` key (unless scoped without `records.update` and `records.delete`) may update
  or delete any record of its app whatever its ACL, including records it gets `404` for,
  and rewrite its ACL. The read rule stops passive and bulk reads by such a key, not
  access to the data. Since 1.1.2 the write itself is not a read: see
  [Write responses](#write-responses).
- **Managing keys.** Since 1.1.2 an API key never issues more than it holds: only the
  master key creates, rotates or revokes a master key; any other key it creates, rotates
  or revokes must have a subset of its capabilities; and a key with an expiry, the master
  key included, creates or rotates only keys that expire no later than it does. Dashboard
  members with `keys.manage` manage every other key type, but a master key only as the
  app's owner, a member of the system Admin role or a super admin. The system Admin role is
  recognised by its slug `admin`: renaming the slug removes master-key management and
  DevTools bodies from its members (fails closed); the owner keeps them. Core 1.1.x does not
  include team membership management, so these member rules apply only to member records
  created outside Core. No route changes an existing key's type, scopes or expiry. Details:
  [APP_KEYS.md](../APP_KEYS.md#managing-keys-with-a-key).
- **Keys do not read `read.public: true` over REST, but receive it over realtime.** REST,
  listing, search and `?include=` hide an explicitly public record from public and
  non-master keys. Their realtime subscriptions, however, are delivered records with
  `read.public: true`.
- **`webhook_key` does nothing.** It is a key type with no capabilities; there is no
  outbound webhook feature.

### Write responses

A create or update (`POST`, `PUT`, `PATCH`) returns the record only to a caller that may
`GET` it afterwards. Since 1.1.2 any other caller (an app user granted write but not read,
a write-only inbox collection, a key scoped without `records.read`, a non-master key
writing a record with a `read` grant, a Dashboard member who may update but not view)
gets a receipt with exactly `id`, `app_id`, `collection_id`, `readable: false`,
`created_at` and `updated_at`, and no `data`, `included`, `acl`, `created_by` or
`is_owner`. The write itself is unchanged. Clients must check `readable === false` before
reading fields from a write result, and keep what they sent or `GET` the record with a
principal that may read it. The Android SDK 1.0.0 does not handle a receipt: see
[Client SDK compatibility](RELEASE_NOTES_1.1.2.md#client-sdk-compatibility).

### Data model and integrity

- **No server-only or immutable fields.** A collection schema has no field-level access
  setting. `field_access.readonly_fields` is set per record and per user, is silently
  stripped rather than rejected, and the record's creator can rewrite the whole ACL,
  including that map. The only values Core stamps itself are `created_by`, `created_at`
  and `updated_at`.
- **Readers cannot see who wrote a record.** `created_by` is returned only to the
  record's creator, secret and master keys, and dashboard members who may change the ACL.
  An "author" or "sender" field inside `data` is whatever the writing client sent.
- **No concurrency control.** There is no record version, ETag or `If-Match`, and no lock
  a client can take: of two concurrent updates to the same `data` key, or to the ACL (which
  is replaced whole), the later one wins. Since 1.1.2 an update merges `data` onto the
  record as committed, so concurrent updates of different keys both survive; a
  read-modify-write in the client still loses the other writer's change. There is no batch API, no multi-record
  transaction, no atomic increment and no unique constraint on `data` fields. One request
  that changes `data` and `acl` of one record is applied atomically.
- **Relations are never cascaded or cleared on delete.** Core has no cascade or nullify
  engine. Deleting a record never deletes or clears the records that point to it; without
  a stored delete rule their relation ids are left dangling, and `?include=` resolves them
  to `null`. Up to 1.1.1, `on_delete` (`restrict`, `nullify`, `cascade`) was accepted and
  stored without effect, and the Dashboard saved `restrict` on every relation it created.
  Since 1.1.2:
  - a new or changed non-null `on_delete` is refused with `422`; a stored value sent back
    unchanged on the same relation field is accepted, and `null` or no key removes it;
  - every stored rule, whatever its value, is **enforced as restrict**: deleting a record
    that a live record references through that field answers
    `409 RELATION_DELETE_RESTRICTED`, and a collection delete is refused the same way while
    another collection's live records reference its live records. `nullify` and `cascade`
    are never performed;
  - soft-deleted referencing records, and a record's references to itself, do not block;
  - stored rules are returned by the API and shown read-only in the Dashboard.

  Not covered: relations to `app_users` (no API deletes an app user). Renaming a target
  collection detaches the rules that name it, as it detaches the relations. A schema
  rollback can restore a rule from the schema history, which is then enforced. The
  reference check reads the referencing collection's live records without an index, so
  deletes of a target slow down as that collection grows. See
  [UPGRADES.md](UPGRADES.md#relation-delete-rules-on_delete).
- **Authentication is checked once per request, not at commit.** Since 1.1.2 a record
  write re-checks, under row locks before it commits, both its relation targets (a
  concurrent change that stops an app user reading a target either waits for the write or
  makes it fail exactly like a missing target, and a target with a stored delete rule
  cannot be deleted under it) and the writer's own permission: the collection's app-user
  `create`, `update` or `delete` permission and the record's `write` ACL. A revocation
  of those either waits for the write or refuses it exactly as the next request would be
  refused. What is not re-checked is the credential itself: a session or key revoked
  while a request is in flight does not stop that request. A Dashboard member's app
  membership and role permissions are read again at the re-check but not locked.
- **Objects with keys `0` to `n-1`, and `{}`, are stored as lists.** Since 1.1.2, record
  `data` and `included` maps with numeric keys are returned as stored. The request body is
  decoded into arrays that cannot tell a JSON object from a JSON array, so in `data`, at
  any depth, an object whose keys are exactly `"0"`, `"1"`, … `"n-1"` in that order (for
  example `{"0": "a", "1": "b"}`) is stored and returned as the list `["a", "b"]`, and an
  empty object `{}` as `[]`. Every other object keeps its keys (`{"10": "a"}`,
  `{"1": "a"}`, `{"00": "a"}`, `{"0": "a", "x": "b"}`). PostgreSQL does not keep object
  key order, so the keys `0` to `n-1` sent in another order (`{"1": "b", "0": "a"}`) are
  read back as the list too. No value is dropped, and REST, realtime and version history
  return the same shape. A record whose every field is hidden from the caller has
  `data: []`. Some 1.0.0 client SDKs fail on list-shaped `data`: see
  [Client SDK compatibility](RELEASE_NOTES_1.1.2.md#client-sdk-compatibility).
  Consequences:
  - a `data` that is itself such a map is a list until an update adds a named key, which
    makes it an object (`{"0": "a", "1": "b", "title": "x"}`);
  - an app user whose field ACL hides every other key receives the remaining keys `0` to
    `n-1` as a list;
  - `{"data": {}}` is refused (`422`, `data` is required);
  - an update replaces each top-level key it names, whole, and writes every other key back
    as it was read: an object that is read as a list (keys `0` to `n-1` out of order, or
    `{}` written to the database outside the API) is stored as that list after the
    record's next update;
  - an integer beyond 64 bits is decoded as a float before it is stored.

  Use keys that are not the sequence `0` to `n-1` (for example `"k0"`), or a list.

### Version history

Every create, update and delete queues a `record_versions` row, but the row is **not
reliable as an audit trail**: its `actor_id` is the record's `created_by`, not the
principal who made the change, so a change by a collaborator or a key is attributed to the
creator (or to nobody), and because the row is written later by a queued listener it can
hold a later state than the write it describes. It is readable only through DevTools, which
are off by default (`MOZIA_DEVTOOLS_ENABLED=false`).

### Cloud Code, push and webhooks

No server-side code runs inside Core. Functions and hooks are disabled (503
`CLOUD_CODE_DISABLED`), and an active hook left from an older release blocks every write to
its collection (see [Cloud Code](#cloud-code-disabled)). Push sending answers 501. There
are no outbound webhooks. A write-time business rule (validation, a server-assigned value,
a workflow step) has to live in your own backend, as the only writer of that collection.

### Realtime

Beta. Delivery is best effort and at most once, with no replay, buffering or ordering
guarantee (see [Realtime](#realtime-conditional)). A revoked session or key stops delivery
without an event to the client. Treat events as hints and re-query.

### Search

Search is on by default and has no switch to turn it off. It matches the term as a literal,
case-insensitive substring of the record's serialised JSON, so it also matches key names
and JSON syntax. Since 1.1.2 the collection gate, the record ACL and the fields hidden from
the caller on each record are applied in the query before counting and paging, so
`meta.total` is always present and exact; `%` and `_` are literal characters; and the
route runs the same SDK rate limits as the records routes
([FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md#hidden-fields-and-public-keys-n4)).
What remains:

- **Search can hide more than the record body does, never less.** A dotted hidden name
  such as `profile.ssn` makes the whole top-level `profile` key unsearchable for that
  caller on that record, and a malformed hidden-field entry makes the record match no term
  for that caller. The record itself is returned as usual by show and listing.
- **Timing is not addressed.** Records that carry `field_access.hidden_fields` cost more to
  match, so a search's duration can depend on how many such records the searched
  collections hold, including records the caller cannot read.
- **Engine differences.** Since 1.2.0 search runs on PostgreSQL 16, MySQL 8.4 and MariaDB
  10.11 and 11.4 with the same matching rule. Case pairs are matched case-insensitively on
  every engine; other characters, such as fullwidth letters, can differ, and on MariaDB a
  record whose data or ACL holds an escaped character never matches for a caller with hidden
  fields on it (see the
  [1.2.0 release notes](RELEASE_NOTES_1.2.0.md#what-differs-between-engines)).
- **Substring only.** No ranking, stemming or full-text index.

### Identifiers and names

- Since 1.1.2 (R4) an app user may name in a relation to `app_users` only themselves, the
  app users the record's ACL grants, and ids already on a record they can read. Any other
  id is refused with the same `422` whether it exists or not, and `?include=` on such a
  relation gives app users and public keys
  `{id, app_id, data: {}, created_at: null, updated_at: null}`, except an app user's own
  entry ([FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md)).
  File upload ACLs from app users no longer refuse unknown ids; they are left out of the
  stored ACL. See [IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md).
- Signup ("This email is already registered for this app.") reveals whether an email
  address has an account. Since 1.1.2 `resend-verification` gives every address the same
  answer.
- The Dashboard's `POST /forgot-password` tells whether an operator account exists for an
  email address. Since 1.1.2 it is limited to 6 requests a minute per client address.
- Response times are not equalised beyond login (since 1.1.2 an unknown address costs a
  password hash like a known one): `resend-verification` mails a link during the request
  for an unverified account, and an app user's forgot-password stores a token for a known
  address.

### Field privacy

- A query or sort on a field that any record in the collection hides from the caller is
  refused with 422. The check reads every record of the collection, including ones the
  caller cannot read, so one record that hides a field from another user blocks that user's
  filtering and sorting on the field across the collection, and a 422 can reveal that such
  a record exists.

### Routes without an SDK rate limit

Besides those listed in the 1.1.1 release notes (`auth/logout`, `auth/me`, the `/apps`
management API, `GET /api/user`, `DELETE /api/cli/token`): the public plugin catalog
`GET /api/plugins`, which is static (plugin names and versions, no app data). Put edge rate
limits in front of them.

Since 1.1.2, `GET /apps/{app}/search`, the analytics export
`GET /apps/{app}/analytics/export`, the payments routes `POST /apps/{app}/payments/create-intent`
and `GET /apps/{app}/payments/config`, and `GET /apps/{app}/rate-limit/config` run the SDK
rate limits ([RATE_LIMITS.md](RATE_LIMITS.md#plugin-routes)), and the Dashboard's
`POST /forgot-password`, `POST /reset-password` and `POST /user/confirm-password` are
limited to 6 requests a minute each, per client address for guests and per user once
signed in ([RATE_LIMITS.md](RATE_LIMITS.md#dashboard-password-routes)).

### Analytics events are not attributed to a user

`POST /apps/{app}/analytics` is a client ingestion endpoint. Keys holding `analytics.write`
(the public client keys, and the rest, write, admin and master keys) and, since 1.1.2,
Dashboard members whose role holds `analytics.write` may send events; until 1.1.1 any
member could. Sending grants no read.

- **App users cannot send events.** A request with an app-user session is refused with
  `403`, as before; a signed-in client sends events with its app key alone. Signup needs no
  key, so admitting sessions would let anyone who knows the app id write events.
- **Nothing records who sent an event.** An event holds the app (from the authenticated
  route, never from the body), its name and its payload. A `user_id` or similar field in
  the payload is whatever the client sent; Core never reads it as an identity. Treat
  events from public keys as untrusted input.
- **`platform.` names are Core's own.** Events whose name starts with `platform.` (any
  case) are recorded only by Core, with server-side ids; a client sending one gets `422`.
- **Limits (since 1.1.2, `422` otherwise):** `event` is 1–255 printable characters (no
  control characters); `payload` is an object or list of at most 100 top-level fields, 5
  levels of nesting and 16384 bytes of JSON. Ingestion runs the SDK rate limits.

### The rate-limit plugin can only lower the limit

Since 1.1.2 the "Per-App Rate Limit" plugin's `requests_per_minute` is enforced as the
per-principal SDK limit of its app, and only where it is lower than the server's
`MOZIA_RATE_LIMIT_SDK_REQUESTS`. It cannot raise that limit or change the app ceiling or the
unauthenticated limit; a value it cannot enforce is refused when saved. Up to 1.1.1 it was
stored and reported but enforced nowhere. If an enabled setting can no longer be decrypted
(an `APP_KEY` changed without `APP_PREVIOUS_KEYS`), every authenticated SDK request of that
app answers `500` rather than run without the configured limit. See
[RATE_LIMITS.md](RATE_LIMITS.md#per-app-limit-rate-limit-plugin).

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
