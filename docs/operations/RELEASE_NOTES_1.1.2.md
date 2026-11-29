# Mozia Core 1.1.2 release notes (DRAFT)

> **DRAFT.** Not released and not yet qualified. These notes describe the integrated 1.1.2
> candidate.

<!-- 1.1.2: pending qualification. The backend suite (PHP 8.2 and 8.4 with PostgreSQL 16), the extended release gates and the Mozia Examples security suite have not run on the 1.1.2 candidate. Once they have, replace this comment with the qualification summary, in the style of the 1.1.1 notes. Pending, not yet run: the legacy ACL audit SQL in UPGRADES.md and ACL_PRINCIPAL_SEPARATION.md is exercised by an automated test (#48) in the release qualification; state it only after that test has passed. Record no result that has not run. -->

**Upgrading from 1.1.0 or earlier still requires the legacy ACL audit first:** see
[Required before upgrading](#required-before-upgrading-legacy-acl-audit) below.

**Most apps should review their relation delete rules before upgrading:** the Dashboard
saved `restrict` on every relation it created, and 1.1.2 enforces it. See
[Relation delete rules](#relation-delete-rules-are-enforced-as-restrict-40).

1.1.2 is a security and correctness patch on top of 1.1.1. It has **no database
migrations**, no dependency changes and no new settings. Some API answers change on
purpose; each change is listed below with how to keep the old behaviour, where that is
possible.

## Included changes

In merge order:

| PR | Change |
|---|---|
| #39 | Search: the record ACL and hidden fields are applied before paging and counting; literal terms; SDK rate limits |
| #40 | Relation `on_delete`: no new rules; stored rules enforced as restrict |
| #41 | `resend-verification` gives every address the same answer |
| #43 | Dashboard password routes are throttled |
| #44 | Record `data` with numeric keys keeps its keys over REST and on update |
| #46 | The analytics export requires `analytics.read` and is rate-limited |
| #47 | Tests only: app key permission matrix |
| #48 | Tests only: legacy ACL audit SQL |
| #45 | Documentation corrections and these notes |

**Not included: #42.** It would have let existing `rest_api_key`, `write` and `admin` keys
read every record of their app without any action by their owners. Keys keep the 1.1.1
read rule ([APP_KEYS.md](../APP_KEYS.md)).

## Required before upgrading: legacy ACL audit

Unchanged from 1.1.1, and still required for any installation that has run **1.1.0 or
earlier**: records an app user wrote before 1.1.1 with an ACL that names no reader stay
public by omission. They are readable by every app user the collection lets read, by the
app's server keys, and, where the collection grants public-key read, by anyone holding
the public client key.

1. Run the read-only audit in [UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading).
2. If it finds rows, review them with each app's owner and remediate only what the owner
   approves.

An installation upgraded to 1.1.1 whose audit was run and recorded needs nothing further,
unless a backup taken before remediation has been restored since: re-run the audit after
any restore. A fresh installation needs nothing.

1.1.2 ships no audit command: the SQL procedure in UPGRADES.md remains the way to run the
audit.

## Security fixes

### Search pages and counts cover only what the caller may read (#39)

In 1.1.1, search cut each page from all records that matched the term, and only then
removed the records the caller may not read and the records whose only match was in a field
hidden from the caller. Such records still took a slot, so the page came back short. An app
user holding one older matching record could ask for `limit=1` and read an empty page as
"a newer record I cannot read contains my guess": other users' records and hidden fields,
read one guess at a time. `%` and `_` in the term acted as wildcards, which made guesses
cheap, and the route had no rate limit.

- **Membership is decided in one query, before counting and paging.** The collection gate,
  the record ACL (as on the records listing) and the term are all part of the query. On
  PostgreSQL the term is matched against each record's `data` with the fields hidden from
  that caller on that record removed, so hidden values, and whether a hidden field exists,
  never affect the result. Pages are full, positions depend only on records the caller may
  read and values the caller may see, and `meta.total` is always present and exact. There
  is no scan bound.
- **It fails closed.** Where a hidden-field entry cannot be applied exactly, search hides
  more for that caller on that record, never less: a dotted hidden name such as
  `profile.ssn` makes the whole top-level `profile` key unsearchable for that caller on
  that record, and a malformed hidden-field entry makes the record match no term for that
  caller. The record body that show and listing return is unaffected.
- **The term is literal.** `%` and `_` match themselves. For a record with hidden fields
  the term is matched against the JSON text of what the caller can see, as it always was
  for records without hidden fields.
- **Search is rate-limited.** The route runs the same middleware as the records routes:
  the address budget for failed authentication, authentication, then the caller's
  per-principal SDK budget, which search now shares with the records routes. Limits and
  defaults are unchanged.
- **Stable order.** Records created in the same second are ordered by id, newest first,
  so they keep their place from one page to the next.

PostgreSQL is the certified engine; on other engines the hidden-field match is evaluated in
PHP. Timing is not addressed: records that carry hidden fields cost more to match. Search
stays on by default and has no switch to turn it off. Details:
[FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md#hidden-fields-and-public-keys-n4),
[COLLECTION_APP_USER_PERMISSIONS.md](../COLLECTION_APP_USER_PERMISSIONS.md#three-places-that-reached-around-the-gate),
[RATE_LIMITS.md](RATE_LIMITS.md).

### The analytics export requires `analytics.read` (#46)

From 1.0.0 to 1.1.1, the analytics plugin's export, `GET /api/apps/{app}/analytics/export`,
checked only that the plugin was enabled for the app. Any app user with a valid session, and
any Dashboard member of the app whatever their role, could download up to 5000 of the app's
analytics events. App keys were already required to hold `analytics.read`. The route had no
rate limit.

- **Keys** need `analytics.read`, from their type and, when the key has `scopes`, from its
  scopes. Public keys never hold it.
- **Dashboard members** need the `analytics.read` role permission. The owner and the system
  roles (admin, editor, viewer) have it; members of a custom role without it can no longer
  export.
- **App-user sessions are refused** with `403 FORBIDDEN`.
- **The plugin state is told only to authorized callers.** "Analytics plugin not enabled."
  goes only to a caller that may read analytics; any other caller gets the same `403`
  whether the plugin is on or off.
- **The export is rate-limited** with the SDK stack, as search is
  ([RATE_LIMITS.md](RATE_LIMITS.md#analytics-export)). A key of another app gets `403`
  instead of `401`, and a super admin who is not a member of the app is admitted.

The response shape, `limit` (default 1000, at most 5000) and the plugin-disabled body are
unchanged.

### Analytics list, summary and Dashboard page require `analytics.read` (RC2)

The same issue (MZ-2026-008) on the analytics module: `GET /api/apps/{app}/analytics`,
`GET /api/apps/{app}/analytics/summary` and the Dashboard page `/apps/{app}/analytics` were
authorized on membership, so a Dashboard member whose custom role lacks `analytics.read`
read the app's events. Keys already needed `analytics.read` and app users were already
refused. Now:

- **Dashboard members** need the `analytics.read` role permission, as for the export.
- **App-user sessions are refused** by principal, even when the request also carries a
  Dashboard login.
- **The list's `limit` is clamped to 1–1000** (the records listing's maximum) and `skip` to
  0 or more. A negative `limit` used to remove the limit, so `?limit=-1` returned every
  event of the app in one page. `meta.limit` and `meta.skip` report the values applied.
- Tracking events (`POST /analytics`) grants no read; see the next section for who may
  track.

### Analytics ingestion requires `analytics.write` and validates events (RC2)

`POST /api/apps/{app}/analytics` is the client ingestion endpoint: keys holding
`analytics.write`, public client keys included, send events. Dashboard members were
admitted on membership, so a viewer could write events into the app's analytics. Now:

- **Dashboard members** need the `analytics.write` role permission. The owner and the admin
  role hold it; the editor and viewer roles do not.
- **Authorization runs before validation**, so a refused caller gets `403`, never a `422`.
- **Names starting with `platform.` are refused** (`422`): they are reserved for the events
  Core records itself, whose `app_user_id` comes from the server. A client could send one
  with any `app_user_id` before.
- **Limits** (`422`): `event` is 1–255 printable characters; `payload` has at most 100
  top-level fields, 5 levels of nesting and 16384 bytes of JSON. Until 1.1.1 a payload
  was limited only by the request size.
- Unchanged: keys still need `analytics.write`, app-user sessions are still refused, the
  event's app comes from the route, and nothing records who sent an event
  ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#analytics-events-are-not-attributed-to-a-user)).

### DevTools return logged bodies and record data only to readers entitled to them (RC2)

DevTools are off by default (`MOZIA_DEVTOOLS_ENABLED=false`); this applies where an operator
turned them on. `devtools.read` alone was enough to read data that the records and
analytics routes refuse the same member:

- **Request logs** (`GET devtools/api-logs`, the API debugger page, replay) returned the
  stored request and response bodies of every caller: an app user's private record, a
  field hidden from the reader. The bodies are now returned only to a reader who may manage
  the app's keys (`keys.manage`: the owner and the admin role), who could read the same data
  with a master key. Other readers get `null` bodies and `bodies_withheld: true`.
  `limit` is clamped to 1–200; a negative `limit` returned every stored request.
- **Record diagnostics** (record versions, records by collection, query explain) also need
  `records.read`. Record ACL and field privacy were already applied.
- **The event log page** also needs `analytics.read`.

Credentials were already redacted everywhere and still are
([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#devtools-conditional)).

### Payment amounts are validated before the provider is called (RC2)

`create-intent` accepted any integer from 50 up, any three-character currency and any
metadata, and passed them to the provider. It now refuses with `422`, before the provider
is called: an amount that is not a whole number of the currency's smallest unit (floats such
as `500.0` included), above 99999999 (Stripe's eight-digit maximum), or not ending in 0 in a
three-decimal currency; a currency that is not an ISO 4217 code of a circulating currency;
metadata over Stripe's limits (50 keys with Core's `app_id`, 40-character names, 500-character
values, no nesting). The currency is sent lowercase. The floor of 50 is unchanged. See
[FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#payments-not-included-opt-in).

### Payments and rate-limit plugin routes are rate-limited (RC2)

`POST /api/apps/{app}/payments/create-intent`, `GET /api/apps/{app}/payments/config` (payments
is off by default) and `GET /api/apps/{app}/rate-limit/config` ran without any rate limit, so
any principal of the app, a public client key included, could create PaymentIntents at the
provider as fast as it could send requests. They now run the SDK stack, as search and the
export do ([RATE_LIMITS.md](RATE_LIMITS.md#plugin-routes)). Authorization is unchanged
(`payments.create`, `payments.read`, `app.read` for keys). A refused or throttled request
never reaches the payment provider. A key of another app gets `403` instead of `401`, and a
super admin who is not a member of the app is admitted.

### The rate-limit plugin's setting is enforced (RC2)

The "Per-App Rate Limit" plugin stored `requests_per_minute` and reported it, but nothing
enforced it. It now lowers the per-principal SDK limit of its app
([RATE_LIMITS.md](RATE_LIMITS.md#per-app-limit-rate-limit-plugin)); it can never raise it.
Saving a value that is not a whole number from 1 up to the server's
`MOZIA_RATE_LIMIT_SDK_REQUESTS` (120 by default) is refused with `422`. A value stored
before 1.1.2 above the server's limit, or unusable, is ignored: the server's limit applies,
and `GET /rate-limit/config` reports the limit actually enforced.

### `resend-verification` no longer tells which addresses have an account (#41)

`POST /api/apps/{app}/auth/resend-verification` is public. It answered an unknown address,
a verified account and an unverified account with three different messages, so anyone could
list an app's registered addresses and tell verified accounts from unverified ones. Every
address now gets the same `200` body: "If an unverified account with that email exists, a
verification link has been sent." Only an unverified account is sent a link, as before. The
route keeps its limit of 5 requests a minute. Details:
[IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md#still-open).

The other app-user identifier oracles are not changed in 1.1.2: see
[Known open issues](#known-open-issues).

### Dashboard password routes are throttled (#43)

Laravel Fortify registers three Dashboard routes without a throttle: `POST /forgot-password`
answered at any speed, `POST /reset-password` checked a reset token for any registered
address on every request, and `POST /user/confirm-password` allowed unlimited password
guesses to anyone holding a Dashboard session. Each is now limited to **6 requests a
minute**, with its own bucket: per client address for guests, per Dashboard user once
signed in. Details: [RATE_LIMITS.md](RATE_LIMITS.md#dashboard-password-routes).

### A write returns the record only to a caller that may read it (A3)

Write permission is not read permission, but a record create or update (`POST`, `PUT`,
`PATCH`) answered with the full record whatever the caller could read: every field, the
ACL and the owner id. So a write, including a `PATCH` that changes nothing, was a read of
any record the caller could write:

- an app user named in `acl.write` but not in `acl.read`, who gets `404` on `GET`;
- an app user writing to a collection whose `app_user_permissions` allow `create` or
  `update` but not `read`;
- a key scoped without `records.read`, which may not `GET` any record;
- a `rest_api_key`, `write` or `admin` key, for the records with a `read` grant it gets
  `404` for;
- a Dashboard member who may update a record but not view it.

The body of a successful create or update is now decided as `GET` would decide it, on the
record the write produced. A caller that may read that record gets exactly the body `GET`
returns, with the same field redaction (`field_access`, N4) and metadata rules (N1), as in
1.1.1. Any other caller gets a receipt:

```json
{"success": true, "data": {"id": 42, "app_id": 1, "collection_id": 7, "readable": false,
  "created_at": "…", "updated_at": "…"}}
```

with no `data`, `included`, `acl`, `created_by` or `is_owner`. The status (`201` or `200`)
and the write itself are unchanged: every write that succeeded on 1.1.1 still succeeds and
stores the same values. `DELETE` answers are unchanged; they never carried the record. The
master key and the app owner read every record, so their answers do not change.

## Correctness fixes

### Relation delete rules are enforced as restrict (#40)

In 1.1.1, `on_delete` (`restrict`, `nullify`, `cascade`) was accepted, validated and stored,
and the Dashboard saved `restrict` on every relation it created, but deleting a record
never read it: `restrict` did not block the delete, `cascade` deleted nothing and
`nullify` cleared nothing. Related ids were left dangling.

- **No new rules.** Creating a collection, or updating its schema, with a new or changed
  non-null `on_delete`, on any field, answers `422 VALIDATION_ERROR` on
  `schema.fields.N.on_delete`. A rule stored before 1.1.2 may be sent back unchanged on the
  same relation field (same name and target collection), so a schema read back and saved
  again keeps working. `null` or no key removes a rule. The Dashboard no longer offers a
  rule for new relations.
- **Every stored rule is enforced as restrict**, whatever its value. Deleting a record that
  a live record references through a ruled field answers
  `409 RELATION_DELETE_RESTRICTED`, with a message that names no collection, field or
  record. Deleting a collection is refused the same way while live records of another
  collection reference its live records. `nullify` and `cascade` are never performed:
  nothing is cleared or deleted for you.
- **What does not block:** soft-deleted referencing records, and a record's references to
  itself. Relations to `app_users` are not enforced.
- **Stored rules are visible.** The API returns them as stored, as in 1.1.1, and the
  Dashboard collection page lists them read-only under "Legacy delete rules", with
  **Remove rule** in the schema editor.
- **No race.** A delete locks the target record before it looks for references, and a write
  that sets a ruled field locks the records it names, so a reference cannot be added
  between the check and the delete. An update merges onto the record as locked, so a
  stale copy cannot write back a reference the delete relied on (see
  [Relation checks hold until the write commits](#relation-checks-hold-until-the-write-commits)).
- Renaming the target collection detaches the rules that name it, as it detaches the
  relations. A schema rollback can restore a rule from the schema history; it is then
  enforced.

> **Compatibility: many apps are affected.** The Dashboard saved `restrict` on every
> relation it created before 1.1.2, so in many apps deleting a record that another live
> record references now answers `409` where it succeeded in 1.1.1. Review your schemas
> before upgrading, and remove the rules you do not want: removing a rule removes the
> protection. See [UPGRADES.md](UPGRADES.md#relation-delete-rules-on_delete).

The reference check reads the referencing collection's live records without an index, so
deletes of a target slow down as that collection grows.

### Records with numeric keys keep their keys (#44)

A record `data` map whose keys were all numeric (for example `{"10": "a", "20": "b"}`, at
any depth, or what was left after hidden fields were removed) reached REST clients as a
list (`["a", "b"]`), while realtime delivered it intact. Updates also renumbered numeric
keys: `{"10": "a"}` updated with `{"20": "b"}` was stored as `["a", "b"]`.

- **Reads:** record `data` and `included` are returned as stored over REST (show,
  listing, search, create and update responses, `?include=`) and on the Dashboard records
  page, matching realtime. Lists stay lists; empty `data` stays `[]`. Which fields each
  caller sees is unchanged.
- **Updates (`PUT` and `PATCH`, which both merge):** `data` is merged by key. A numeric key
  replaces the stored value with that key or is added; it is no longer appended and
  renumbered. String keys merge as before. If a record's `data` is stored as a top-level
  list, a numeric-key update now merges by position: `["a", "b"]` updated with `{"5": "c"}`
  is stored as `{"0": "a", "1": "b", "5": "c"}` (it was `["a", "b", "c"]`).

A map whose keys are exactly `0`, `1`, `2`, … in order is still stored as a list, and `{}`
as `[]`: see [Known open issues](#known-open-issues).

### Relation checks hold until the write commits

For an app user, a relation to a record they cannot read answers like a missing one (F6,
1.1.1). The check ran before the write's transaction, so a change that revoked the
caller's read access to the target, committed while the write was in flight, did not stop
the write from attaching it.

- **Re-checked under locks.** Inside the write's transaction, before the insert or update,
  the relation targets are locked (`FOR SHARE`), then, for an app user, their
  collections, and the readability and delete-rule checks run again on the locked rows. A
  target that has become unreadable is refused exactly like a missing one (`422`, the
  same body); a revocation that comes later waits for the write.
- **Updates start from the committed record.** The record being updated is locked
  (`FOR UPDATE`) and `data` is merged onto it as committed, not onto the copy read before
  the transaction: two concurrent updates of different keys keep both.
- **One lock order.** Records in ascending id (the updated record at its own place), then
  collections. A collection delete locks its records before the collection row. A
  deadlock or serialization failure the database still reports is retried (three
  attempts) instead of answering `500`.

### A write's own permission holds until the write commits

A record write was authorized before its transaction: for an app user, the collection's
app-user `create`, `update` or `delete` permission and, on update and delete, the record's
`write` ACL; for a Dashboard member, the record's `write` ACL as the record policy reads
it. A revocation committed while the write was in flight (the record's creator rewriting
its ACL, the owner turning off the collection permission) did not stop the write.

- **Re-checked under locks.** Inside the write's transaction the record being updated or
  deleted is locked (`FOR UPDATE`) and, for an app user, the written collection is locked
  (`FOR SHARE`) with the relation target collections. The same authorization then runs
  again on the locked rows, before the relation checks. A write whose permission was
  revoked is refused exactly as the same request is refused once the revocation has
  committed (`404` for an app user, `403 FORBIDDEN` for a Dashboard member), and nothing
  is written. A revocation that comes later waits for the write.
- **Revocations lock what they change.** A record ACL change goes through the update path
  and holds the record `FOR UPDATE`. A collection update locks the collection row
  `FOR UPDATE` and applies the change to the row as committed.
- **Not covered.** Authentication happens once per request: a session or key revoked while
  a request is in flight does not stop that request. A Dashboard member's app membership
  and role permissions are read again at the re-check but not locked.

## Documentation corrections

These correct documents shipped with 1.1.1. No behaviour changes with them.

- **Legacy ACL audit: do not run `php artisan cache:clear`.** The 1.1.1 procedure told
  operators to clear the cache after a bulk SQL remediation. That step is unnecessary:
  record reads that depend on an ACL are never served from the query cache. It is also
  harmful: the cache holds the realtime subscription registry, realtime delivery claims and
  rate-limit counters, so clearing it drops live subscriptions, can let an in-flight event
  be sent twice, and resets rate limits. [UPGRADES.md](UPGRADES.md) now says that no cache
  action is needed.
- **Legacy ACL audit scope** ([UPGRADES.md](UPGRADES.md)): the exposure includes
  non-master secret keys and, where granted, public-key holders; the audit SQL is
  PostgreSQL-only; rows whose creator was deleted directly in SQL fall outside its
  criteria; re-run it after restoring a pre-remediation backup. The apply step now says to
  run inside `BEGIN`/`COMMIT`, and the backup table is dropped with `DROP TABLE` once the
  owner has verified the result. The SQL itself is unchanged.
- **Keys** ([APP_KEYS.md](../APP_KEYS.md), new): key types and capabilities;
  `webhook_key` authorizes nothing; `file_key` reaches files only; which records each key
  reads; and that a key which can write records may update or delete any record of its app
  and gets it back in full, so the read rule is not a confidentiality boundary against it.
  Earlier text saying a server "uses a secret key" to read the ACL or every field of
  app-user records was wrong: that needs the master key.
- **Known limitations** ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations),
  new section): open app-user signup, no app-user disable/ban/delete, no app-user roles or
  groups (ACL `roles` are dashboard roles), which records each key reads, no server-only
  fields, no concurrency control, relation delete rules, version history not an audit
  trail, Cloud Code, push and webhooks unavailable, realtime Beta, what search still does
  not do, identifier oracles, the rate-limit plugin, and routes without an SDK rate limit
  (more than the 1.1.1 notes listed).
- **Developer responsibilities and trusted backends**
  ([TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md), new): what Core enforces, what the
  application owns, and the trusted-writer pattern with its limitations. It is a design
  recommendation, not a production-proven pattern.
- **Stale statements corrected:** README no longer advertises version history and roles
  without qualification; FIELD_CONFIDENTIALITY no longer says the roster and push pages
  serve emails to every member, and states what the hidden-field 422 can reveal;
  GETTING_STARTED no longer says Core serves push and functions to server keys;
  IDENTIFIER_DISCLOSURE lists the file-ACL and email-address oracles.

## Behaviour changes at a glance

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Search, with unreadable or hidden-only matches inside the requested window | page cut before filtering: shorter than `limit`, possibly empty | full page over what the caller may read and see | none |
| Search `meta.total` | omitted when more than 1000 records matched, for every caller but the master key | always present: exact count of the matches the caller may read and see | none |
| Search for a value under a top-level key that also holds a field hidden from the caller by a dotted name (`profile.ssn`) | matched if the value is visible | not matched for that caller on that record | none |
| Search term with `%` or `_` | wildcards | literal characters | none |
| Search with a key of another app | `401` | `403 FORBIDDEN`, "API key does not belong to this application." | none |
| Search by a super admin who is not a member of the app | `403` | answered | none |
| Search over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget, shared with the records routes | raise the SDK limits ([RATE_LIMITS.md](RATE_LIMITS.md)) |
| Analytics export with an app-user session | events returned | `403 FORBIDDEN` | none |
| Analytics export by a Dashboard member whose role lacks `analytics.read` | events returned | `403 FORBIDDEN` | grant `analytics.read` to the role |
| Analytics export by a caller 1.1.2 refuses (app user, member without `analytics.read`), plugin not enabled | `403` "Analytics plugin not enabled." | `403` "This action is unauthorized.", the same as with the plugin enabled | none |
| Analytics export with a key of another app | `401` | `403 FORBIDDEN` | none |
| Analytics export by a super admin who is not a member of the app | `403` | answered | none |
| Analytics export over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget | raise the SDK limits |
| Analytics list or summary, or the Dashboard analytics page, by a member whose role lacks `analytics.read` | answered | `403 FORBIDDEN` | grant `analytics.read` to the role |
| Analytics list with `limit` below 1 or above 1000 | below 0: every event; 0: none; above: as asked | clamped to 1–1000, reported in `meta.limit` | page with `skip`, or use the export |
| Payments `create-intent` and `config`, `rate-limit/config` over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget | raise the SDK limits |
| Payments and `rate-limit/config` with a key of another app | `401` | `403 FORBIDDEN` | none |
| `POST /analytics` by a member whose role lacks `analytics.write` (editor, viewer) | recorded | `403 FORBIDDEN` | grant `analytics.write` to the role |
| `POST /analytics` with an invalid body by a caller who may not track | `422` | `403 FORBIDDEN` | none |
| `POST /analytics` with an event name starting with `platform.` | recorded | `422 VALIDATION_ERROR` on `event` | use another name |
| `POST /analytics` with control characters in `event`, or a payload over 100 top-level fields, 5 levels or 16384 bytes | recorded | `422 VALIDATION_ERROR` | shorten the payload |
| DevTools request logs and replay, for a reader without `keys.manage` | bodies returned | `request_body`/`response_body` `null`, `bodies_withheld: true` | grant `keys.manage` (it can create a master key) |
| DevTools `api-logs` with `limit` below 1 or above 200 | below 0: every request; above: as asked | clamped to 1–200 | none |
| DevTools record diagnostics without `records.read`; event log page without `analytics.read` | answered | `403` | grant the permission |
| Payments `create-intent` with an integral float amount (`500.0`), above 99999999, a non-ISO 4217 currency, a three-decimal amount not ending in 0, or metadata over Stripe's limits | sent to the provider | `422 VALIDATION_ERROR` | none |
| Rate-limit plugin `requests_per_minute` | stored, not enforced | lowers the app's per-principal SDK limit | disable the plugin or clear the setting |
| Saving a rate-limit plugin `requests_per_minute` above the server's limit, below 1, or not a whole number | stored | `422 VALIDATION_ERROR` on `config.requests_per_minute` | none |
| `resend-verification` for a verified or an unverified address | "Email is already verified." / "Verification link has been sent." | the same message as for an unknown address | none |
| Dashboard `POST /forgot-password`, `/reset-password`, `/user/confirm-password`, 7th request within a minute | answered | `429` | none |
| Collection create or update with a new or changed non-null `on_delete` | stored | `422` on `schema.fields.N.on_delete` | none; send `null`, leave it out, or send the stored value unchanged |
| Record delete of a record a live record references through a field with a stored `on_delete` (any value) | deleted; references left dangling | `409 RELATION_DELETE_RESTRICTED` | remove the rule (`on_delete` `null` or absent), or remove the references first |
| Collection delete while another collection's live records reference its live records through a stored rule | deleted | `409 RELATION_DELETE_RESTRICTED` | as above |
| Record `data` or `included` map with all-numeric keys, over REST and on the Dashboard | renumbered into a list | object, as stored | none |
| Record update with numeric keys in `data` | appended and renumbered | replaced or added by key | none |
| App-user record write naming a target whose read access is revoked while the write is in flight | relation stored | `422`, as for a missing target | none |
| Record create, update or delete whose own permission (collection app-user permission, record `write` ACL) is revoked while the write is in flight | written | refused as after the revocation: `404` (app user), `403` (Dashboard member); nothing written | none |
| Two concurrent updates of different keys of one record | the later one wrote back the other's keys as it had read them | both changes kept | none |
| Record create or update (`POST`, `PUT`, `PATCH`) of a record the caller may not `GET` afterwards | full record: `data`, `acl`, `created_by` | receipt: `id`, `app_id`, `collection_id`, `readable: false`, timestamps | none; `GET` with a principal that may read it (the master key reads every record) |

Error bodies keep their existing shapes (`{"success": false, "message": …, "code": …}`).
`RELATION_DELETE_RESTRICTED` is a new code; the others are existing ones
(`VALIDATION_ERROR`, `FORBIDDEN`, `RATE_LIMIT`). A JSON request refused by a Dashboard
password-route throttle gets the `RATE_LIMIT` body; a browser form post gets the
framework's 429 page.

## Settings

No new settings, and no default changes. `MOZIA_SEARCH_MAX_EXACT_TOTAL`
(`mozia.search.max_exact_total`) is no longer used by search: there is no scan bound, and
`meta.total` is always exact. The key is kept so existing configuration keeps loading;
setting it has no effect.

## Operator actions

1. **Review relation delete rules before upgrading.** Most apps created from the Dashboard
   have them, and deletes that succeeded on 1.1.1 can now answer `409`. Find them, decide
   per rule, and remove the ones you do not want:
   [UPGRADES.md](UPGRADES.md#relation-delete-rules-on_delete).
2. **Back up, deploy, restart workers**, following
   [UPGRADES.md](UPGRADES.md#upgrading-to-112). No migration is added: `migrate` reports
   nothing to run. If you cache configuration or routes, run `php artisan config:cache` and
   `php artisan route:cache` again after deploying; a route cache built from 1.1.1 lacks
   the new search and analytics-export middleware and the Dashboard password-route
   throttles. No other cache action is needed.
3. **Upgrading from 1.1.0 or earlier:** run the legacy ACL audit first (above).
4. **If you followed the 1.1.1 bulk remediation:** you did not need `cache:clear`. If you ran
   it, there is nothing to undo: it dropped live realtime subscriptions, so clients must
   subscribe again, and it reset rate-limit counters.
5. **Grant `analytics.read`** to any custom Dashboard role whose members need the analytics
   export.
6. **Scripts and tools that send schemas** must not add or change `on_delete`; they now get
   `422`. Sending back a stored value unchanged, `null`, or no key is accepted.
7. **Several operators behind one address** share the 6-a-minute budget for forgot and
   reset password.

## SDK notes

Applies to `@mozia/js` 0.3.0, `@mozia/react-native` 0.2.0, and the Flutter, iOS and
Android SDKs 1.0.0. This release needs no SDK change. Each change reaches a client as a
status code or body shape that already exists in 1.1.1, except the new `409` code and the
write receipt below; they were not re-verified against each SDK for this release:

- Search: `429 RATE_LIMIT` with `Retry-After` and `X-RateLimit-*` headers, as on the
  records routes; `403 FORBIDDEN` instead of `401` for a key of another app; full pages
  and a `meta.total` that is always present; `%` and `_` match literally, so a client that
  relied on them as wildcards gets fewer hits.
- Records: deleting a record can answer `409` with `code: "RELATION_DELETE_RESTRICTED"`
  where the app has a stored relation delete rule. Show the message, or clear the
  references first.
- Records: a `data` or `included` map with all-numeric keys now arrives as a JSON object,
  as realtime already delivered it. A client that read the renumbered list by position
  must read by key.
- Collections: `schema.fields[*].on_delete` is returned as stored, as in 1.1.1; sending a
  new or changed non-null value gets `422 VALIDATION_ERROR` with
  `errors["schema.fields.N.on_delete"]`.
- `resend-verification`: still `200` with `success: true`; only `message` changes. A
  client that showed "Email is already verified." now shows the generic text.
- Analytics export: an app-user session now gets `403`.
- Records: a create or update of a record the caller may not read afterwards resolves with
  a receipt (`id`, `app_id`, `collection_id`, `readable: false`, `created_at`,
  `updated_at`) instead of the record. The SDKs decode it without error: `data` is absent
  (`undefined` in `@mozia/js` and `@mozia/react-native`, an empty map in Flutter and iOS,
  `null` in Android despite the non-null Kotlin type). Code that reads fields from a write
  result must check `readable === false` first, or `GET` the record with a principal
  that may read it. Records the caller may read come back exactly as before.

## Known open issues

The full list is in [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations).

- **F1 and F2 are not fixed.** A record's creator keeps access to it whatever its ACL says,
  and a membership change does not touch the ACLs of existing records (F1). Readers cannot
  see a record's author (F2). No Core change for them is scheduled: parent-derived
  authorization (ADR 0001, #33) is a proposal and has not been approved. Until Core offers
  primitives for these, an application enforces membership and authorship with its own
  backend as the only writer; see [TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md) and its
  limitations.
- **F3 is partly closed**, as in 1.1.1.
- **A backend that reads app-user records needs the master key.** Non-master keys read only
  records with no `read` grant, and there is no least-privilege read credential. The
  master key also manages the app's keys, roles, sessions, settings and billing.
- **The read rule does not hold against a key that can write.** `rest_api_key`, `write` and
  `admin` keys may update or delete any record of their app, whatever its ACL, and may
  rewrite its ACL so that they read it ([APP_KEYS.md](../APP_KEYS.md)). Since 1.1.2 the
  write response itself no longer returns a record the key cannot `GET`.
- **Keys do not read `read.public: true` over REST, but receive it over realtime.** Public
  and non-master keys read a record only when it has no `read` grant, so an explicitly
  public record is hidden from them over REST; their realtime subscriptions still deliver
  it. Apps whose clients read with only a public key must keep those records key-written.
- **The relation readability check runs when the request is authorized, not at commit.** A
  write already in flight can commit after a concurrent revocation of the target's read
  access has returned. The result is the same as if the write had finished first; no other
  state is reachable. Closing it needs ordered locking and is tracked for a later release.
- **App-user identifiers still leak in places.** Relations to `app_users` answer `201` for
  an existing id and `422` for a missing one, and `?include=` returns that user's display
  name; file-upload ACLs check app-user ids the same way; signup answers "This email is
  already registered for this app." Contact details stay hidden.
- **The Dashboard's `POST /forgot-password` tells whether an operator account exists** for
  an email address. It is now limited to 6 requests a minute per address.
- **Some routes have no SDK rate limit:** `POST /apps/{app}/auth/logout`,
  `GET /apps/{app}/auth/me`, the app management API under `/apps`, `GET /api/user`,
  `DELETE /api/cli/token`, and the static plugin catalog `GET /api/plugins`. Put edge rate
  limits in front of them.
- **Search** can hide more than the record body does (dotted or malformed hidden-field
  entries), its timing is not addressed, and only PostgreSQL is certified.
- **Relations are never cascaded or cleared.** Stored delete rules are enforced only as
  restrict, relations to `app_users` are not enforced, and the reference check is not
  indexed.
- **Objects with keys `0` to `n-1`, and `{}`, are stored as lists.** In record `data`, at
  any depth, an object whose keys are exactly `"0"`, `"1"`, … `"n-1"` in that order (in
  any order on PostgreSQL and MySQL) is returned as the list of its values, and `{}` as
  `[]`; every other object
  keeps its keys and no value is dropped. `{"data": {}}` is refused. Use other keys (for
  example `"k0"`), or a list. Details:
  [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations).
- **Authentication is not re-checked at commit.** A session or key revoked while a request
  is in flight does not stop that request; the next request is refused. A Dashboard
  member's app membership and role are re-read, not locked, when a write re-checks its
  permission. The record's `write` ACL and the collection's app-user permissions are
  re-checked under locks (see
  [A write's own permission holds until the write commits](#a-writes-own-permission-holds-until-the-write-commits)).
- **An unknown app id is still distinguishable.** A request to an app id that does not exist
  answers `404 Application not found.` before credentials are checked (pre-existing).
