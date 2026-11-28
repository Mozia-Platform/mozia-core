# Mozia Core 1.1.1 release notes

1.1.1 combines PRs #30 (F4), #31 (F5), #32 (N3), #34 (F6), #35 (N1, N4), #36 (#26) and #38.
It was qualified on CircleCI:
- the backend suite on PHP 8.2 and 8.4 with PostgreSQL 16;
- the extended release gates: installation, upgrade, backup and restore, queue, realtime, Docker
  and end-to-end;
- the Mozia Examples security suite.

**Upgrading an existing installation requires a legacy ACL audit first:** see
[Required before upgrading](#required-before-upgrading-legacy-acl-audit) below.

1.1.1 is a security and correctness release. It has **no database migrations** and no
dependency changes. Some API answers change on purpose; each change is listed below with
how to keep the old behaviour, where that is possible.

## Required before upgrading: legacy ACL audit

F4 changes what app users may **write**. It does not change records that are already stored.

**Which rows are affected:** rows an app user created or updated before 1.1.1 whose ACL names no
reader. That means no ACL, a JSON `null` ACL, `{}`, only `write` or `field_access`, or `read: null`.
Such rows **stay readable by every app user** of the collection, and by public keys where the
collection allows public reads.

**Before upgrading an existing installation:**
1. Run the read-only audit in [UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading).
2. If it finds rows, review them with each app's owner, and remediate only what the owner approves.

Core never changes stored ACLs automatically, and records that are meant to be public stay
public. A fresh 1.1.1 installation, or an installation whose audit returns no rows, needs
nothing further. Record the audit result with the upgrade.

## Security fixes

### F4: app users can no longer publish a record by accident (#30)

A record ACL without a `read` grant is public to every app user who may read the
collection. An app user could store such an ACL without meaning to, by sending only
`write`, only `field_access`, or `read: null`, on create or update.

- **Create:** an app user's ACL without a reader now gets the owner-only read grant
  (`read.app_users: [creator]`). The rest of the ACL is kept as sent.
- **Update:** an app user who sends `acl: null` or an ACL without `read` gets **422**
  `VALIDATION_ERROR` on `acl` or `acl.read`, and nothing is stored. `acl: {}` still means
  "no ACL change", as in 1.1.0, because the SDKs send `{}` for an empty ACL object. To
  leave the ACL unchanged, omit `acl`.
- To make a record public on purpose, send `read.public: true`.
- Server keys, the master key and dashboard sessions are unchanged.

Records stored before 1.1.1 keep their meaning. See "Operator actions" for the query that
finds them. Details: [ACL_PRINCIPAL_SEPARATION.md](ACL_PRINCIPAL_SEPARATION.md#app-user-acls-must-name-a-reader-f4).

### F5: one caller can no longer rate-limit a whole app (#31)

Up to 1.1.0 every user of an app shared one rate-limit bucket of 120 requests per
minute. The bucket filled before authentication, so a single user, or anyone who knew
the app id and sent no credentials, could get every user of the app `429`.

- Authenticated SDK requests are counted per verified principal: per app user, per server
  key, per dashboard user, and per public client key **and** client address.
- An app-wide ceiling (default 6000 per minute) applies on top.
- Requests that fail authentication are counted per client address (IPv6 per /64) and
  never spend an app's budget.
- Analytics routes are now rate-limited too.
- **Authentication before id lookup.** SDK requests are authenticated, and counted against the
  caller's budget, before Core looks up record, collection or file ids. So:
  - an unauthenticated or wrong-app request answers `401`/`403` whether or not the id exists
    (it used to answer `404` for a missing id);
  - a signed-in caller gets the same `404`, with the same rate-limit headers, for a missing id
    and for an existing record they may not read.

Details, sizing and proxy requirements: [RATE_LIMITS.md](RATE_LIMITS.md).

### F6: record ids no longer leak through error codes (#34)

- **Writes authorize before they validate.** An app user who may not create in a
  collection, or may not update a record, now gets `404` whatever the body. They used to
  get `422` for an invalid body on an existing id and `404` on a missing one.
- **Public keys:** a `PUT`/`PATCH`/`DELETE` with a public client key still gets
  `403 FORBIDDEN` (public keys hold no write capability). With authentication before id
  lookup (#31), a missing id now gets that same `403` and body instead of `404`, so a
  public key can no longer tell which record ids exist by writing to them.
- **Relations:** an app user who points a relation at a record they cannot read gets the
  same `422` as for a missing record: `The <field> relation references missing records
  in <target>.` This also stops an app user attaching a record to a parent they cannot
  read.

Details: [IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md).

### N1: public keys no longer see record owners and ACLs (#35)

A public client key (`javascript_key`, `client_key`, `dotnet_key`) received `created_by`
and the full `acl` of every record it could read. It now receives neither, and no
`is_owner`. Secret keys, the master key, the record's creator and dashboard members who
may change the ACL are unchanged. Which records a public key can read is unchanged.
Details: [FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md).

**The ACL is now returned exactly as stored.** Up to 1.1.0, the API response re-numbered
the id-keyed maps under `acl.field_access` (for example
`hidden_fields.app_users: {"42": ["salary"]}` came back as `[["salary"]]`). This affected
every caller allowed to see the ACL: the creator, server keys and managing dashboard
members. An ACL read and written back unchanged could then hide a field from the wrong
user. The id keys are now kept.

### N4: public keys no longer bypass hidden fields (#35)

A public client key skipped `field_access.hidden_fields` the way server keys do, so any app
user named in a `hidden_fields` entry could drop their session and read the hidden field
with the app's public key. A public key now sees no field that any entry hides from
anyone, on show, list, search, `?include=` and realtime, and `?where=`/`?order=` on such a
field are refused as for any other hidden field. Secret keys and the master key still see
every field. Details: [FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md).

### N3: realtime no longer drops a second write in the same second (#32)

Realtime de-duplication keyed events by the record's `updated_at`, which has whole-second
precision. The second write in one second was dropped as a duplicate, along with any
`record.removed` it owed a subscriber who had just lost access.

- Each write now carries its own event id. Only a repeat of the **same** event is
  suppressed.
- Each subscriber is checked against the record as written **and** as it is now. A
  subscriber who has lost access since the write gets `record.removed`, never the old
  content. Fields hidden since the write stay hidden.
- The de-duplication window is now 300 seconds (was 5), longer than the queue's
  `retry_after` plus the job's backoff.
- Delivery stays best effort, at most once within the window, with no ordering guarantee.
  Clients should re-run a query when a subscription becomes ready and after every
  reconnect.

Details: [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md).

### #26: required fields need a value

A field with `"required": true` accepted `null`, `""` and whitespace and stored `null`.
Now:

- **Create:** a required field that is missing, `null`, empty or whitespace gets `422`.
- **Update (`PUT` and `PATCH`, which both merge):** a required field may be left out; if
  it is sent, it must have a value.
- `0`, `false`, `"0"` and `[]` are values.

Records that already hold `null` in a required field still read and still accept updates
that leave the field out. Details: [SCHEMA_VALIDATION.md](SCHEMA_VALIDATION.md).

## Behaviour changes at a glance

| Request | 1.1.0 | 1.1.1 | Opt out |
|---|---|---|---|
| App-user create, ACL without `read` | stored as is, readable by all app users | owner-only read added | none |
| App-user update, `acl: null` or no `read` | stored | `422` (`acl: {}` still leaves the ACL unchanged) | none; omit `acl` |
| SDK traffic over budget | one bucket per app | per principal + app ceiling; failed auth per address | raise the limits (see below) |
| Over-budget request that fails authentication | `401`/`403`/`404` | `429 RATE_LIMIT` | none |
| App-user write without permission, invalid body | `422` (existing id) | `404` | none |
| Public-key write (`PUT`/`PATCH`/`DELETE`), existing vs missing record id | `403` existing, `404` missing | same `403` for both (#31) | none |
| Unauthenticated (or wrong-app) request for a record, collection or file id | `404` if the id does not exist, `401` if it does | `401`/`403` whatever the id | none |
| Signed-in request for a missing id vs an existing unreadable one | same `404` body, different rate-limit headers | same `404` and the same headers; both count against the caller's budget | none |
| App-user relation to an unreadable record | `201` | `422` as for a missing record | `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false` (reopens the vulnerability) |
| Public-key read: `created_by`, `acl`, `is_owner` | `created_by` and `acl` returned | absent | none |
| Public-key read: hidden fields | all fields | fields hidden from anyone withheld | none |
| Required field `null` / `""` / whitespace | stored as `null` | `422` | none |
| Two writes to one record in the same second | second event dropped | both delivered | none |

Error bodies keep their existing shapes and codes (`VALIDATION_ERROR`, `NOT_FOUND`,
`FORBIDDEN`, `RATE_LIMIT`). A `429` now carries the `RATE_LIMIT` JSON body on every
`/api/*` request, not only on requests that send `Accept: application/json`.

## Settings

| Variable | Default | Change |
|---|---|---|
| `MOZIA_RATE_LIMIT_SDK_REQUESTS` | `120` | **Meaning changed:** per user or key, was per app. Below 1 means the default. |
| `MOZIA_RATE_LIMIT_APP_REQUESTS` | `6000` | New. All authenticated principals of one app together; `0` turns the ceiling off. |
| `MOZIA_RATE_LIMIT_UNAUTHENTICATED_REQUESTS` | `60` | New. Failed-authentication requests per client address; cannot be turned off. |
| `MOZIA_RATE_LIMIT_IPV6_PREFIX` | `64` | New. IPv6 clients share a bucket per network of this prefix length (1–128). |
| `MOZIA_REALTIME_EVENT_DEDUP_TTL` | `300` | **Default changed** from `5` seconds. Not in `.env.example`. |
| `MOZIA_RECORDS_RELATION_REQUIRE_READABLE` | `true` | New. `false`, `0`, `off` or `no` (any case) turns the F6 relation check off and **reopens** the oracle and F3. |

If you run `php artisan config:cache`, run it again after changing any of these.

## Operator actions

1. **Back up, deploy, restart workers.** No migration is added, but follow the normal
   procedure in [UPGRADES.md](UPGRADES.md#upgrading-to-111), including
   `php artisan queue:restart`. Realtime jobs queued before the upgrade still deliver.
2. **Find records that are public because they name no reader.** F4 changes what app
   users may write, not what is stored. Records an app user wrote before 1.1.1 may still
   carry an ACL without a reader and stay readable by every app user of the collection.
   This read-only query lists them:

   ```sql
   SELECT r.id, r.app_id, r.collection_id, r.created_by, r.acl
   FROM records r
   WHERE r.created_by IS NOT NULL
     AND r.deleted_at IS NULL
     AND COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null'
   ORDER BY r.app_id, r.id;
   ```

   Review the rows with each app's owner. How to close one, and why `read.public: true`
   also ends key access to the row, is in
   [ACL_PRINCIPAL_SEPARATION.md](ACL_PRINCIPAL_SEPARATION.md#finding-stored-records).
3. **Set `TRUSTED_PROXIES` if Core sits behind a load balancer or CDN.** Rate limits for
   failed authentication and for public keys are keyed by client address. Unset behind a
   proxy, every such caller shares the proxy's bucket. Do not use `*` unless the origin is
   reachable only through the proxy.
4. **Use Redis for the cache on internet-facing or multi-host installations.** Rate-limit
   counters and realtime delivery claims live in `CACHE_STORE`. The `.env.example` default,
   `database`, is atomic but leaves expired rows in the `cache` table until the same key is
   read again. Each host counts separately with a host-local store (`file`, `array`).
5. **Keep `MOZIA_REALTIME_EVENT_DEDUP_TTL` above the realtime queue's `retry_after` plus
   30 seconds** (the job's backoff, 5 + 10 + 15). The shipped values are 300 and 90. If you
   raise `DB_QUEUE_RETRY_AFTER` or `REDIS_QUEUE_RETRY_AFTER` (or use SQS with a long
   visibility timeout), raise the TTL with it, or a redelivered job can be sent twice.
6. **Re-size rate limits if you raised `MOZIA_RATE_LIMIT_SDK_REQUESTS`** to give a whole
   app room. It is now per user or key; put the app-wide figure in
   `MOZIA_RATE_LIMIT_APP_REQUESTS`.

## SDK notes

Applies to `@mozia/js` 0.3.0, `@mozia/react-native` 0.2.0, and the Flutter, iOS and
Android SDKs 1.0.0. This release includes no SDK change. Each change reaches a client as
a status code and error body that already exist in 1.1.0 (the per-PR documents record
which SDK paths surface them; they were not re-verified against each SDK for this release):

- `422 VALIDATION_ERROR` with `errors["data.<field>"]` for blank required fields (#26) and
  for relations to unreadable records (F6); `errors.acl` or `errors["acl.read"]` for an
  ACL without a reader (F4).
- `404 NOT_FOUND` instead of `422` where an app user may not write (F6). Public-key
  writes keep `403 FORBIDDEN`, now also for a missing id (was `404`; #31).
- `429 RATE_LIMIT` with `Retry-After` and `X-RateLimit-*` headers (F5). A client behind a
  shared address that keeps failing authentication can now see `429` instead of `401`.
- `created_by`, `acl` and `is_owner` are absent for public-key callers (N1); they are
  already optional in `@mozia/js`. Fields hidden from anyone are absent for public-key
  callers (N4).
- Realtime: treat events as hints, apply them idempotently by record id, and re-query on
  subscribe and reconnect (N3).

An app that used `""` or `null` as a placeholder for a required field, sent `acl` without
`read` from a signed-in user, or reads ownership with only a public key, needs a client
change.

## Known open issues

- **F1 and F2 are not fixed in 1.1.1.** Removed members keep read access to history (F1),
  and the author of a record is chosen by the client (F2). Both are planned for 1.2.0 with
  parent-derived authorization (ADR 0001, #33).
- **F3 is partly closed.** F6 refuses an app user who cannot read the parent. A member who
  can read the parent but should not post to it can still attach records to it. With
  `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false`, F3 reopens entirely.
- **App-user relations still disclose user ids.** Relations to `app_users` keep the
  existence check: `201` for an existing user id, `422` for a missing one, and
  `?include=` returns that user's display name. Contact details stay hidden.
- **Some authenticated routes have no SDK rate limit:** `POST /apps/{app}/auth/logout`,
  `GET /apps/{app}/auth/me`, the app management API under `/apps` (keys, roles, sessions,
  installations, plugins), `GET /api/user` and `DELETE /api/cli/token`. Put edge rate
  limits in front of them.
- **Keys do not read `read.public: true`.** A public or non-master server key reads a record
  only when it has no `read` grant at all, so an explicitly public record is hidden from
  keys. After F4, an app user can no longer create such a "no reader" record, so apps
  whose clients read with only a public key must keep those records key-written.
  Tracked for ADR 0001 section 6.
- **An unknown app id is still distinguishable.** A request to an app id that does not exist
  answers `404 Application not found.` before credentials are checked (pre-existing). Record,
  collection and file ids no longer leak this way: see "Authentication before id lookup".
- **Record `data` maps with only numeric keys are returned as lists.** A `data` object whose
  keys are all numeric (for example `{"2024": …}`) comes back from the API as a JSON list
  (pre-existing; Laravel resource filtering). The ACL is no longer affected (see N1). Avoid
  all-numeric keys in record data until this is fixed.
