# Mozia Core 1.1.2 release notes (DRAFT)

> **DRAFT.** Not released and not yet qualified. These notes describe the final 1.1.2
> candidate: the first candidate and the second round of security fixes on top of it.

<!-- QUALIFICATION SUMMARY: pending. Nothing below has been qualified on the final 1.1.2 candidate. Replace this comment, in the style of the 1.1.1 notes, with the results and pipeline ids once they exist: the backend suite (PHP 8.2 and 8.4 with PostgreSQL 16), the extended release gates, the Mozia Examples security suite, and the automated test of the legacy ACL audit SQL in UPGRADES.md and ACL_PRINCIPAL_SEPARATION.md (#48). Record no result that has not run. -->

**Before you upgrade, read these:**

- **Upgrading from 1.1.0 or earlier still requires the legacy ACL audit first.** See
  [Required before upgrading](#required-before-upgrading-legacy-acl-audit).
- **Most apps should review their relation delete rules.** The Dashboard saved `restrict`
  on every relation it created, and 1.1.2 enforces it: deletes that succeeded on 1.1.1 can
  answer `409`. See [Relation delete rules](#relation-delete-rules-are-enforced-as-restrict-40).
- **Do not run `php artisan cache:clear`** for this upgrade, or for the legacy ACL audit.
  No cache action is needed; see [Operator actions](#operator-actions).
- **Android and Flutter SDK 1.0.0 apps can fail on responses 1.1.2 sends.** A create or
  update can now answer with a receipt that has no `data`. Fixed SDK releases are
  pending. See [Client SDK compatibility](#client-sdk-compatibility).
- **Only the app owner, the system Admin role and super admins manage master keys.**
  Members of a custom role with `keys.manage`, and `admin` API keys, are refused. See
  [Master keys](#master-keys-are-managed-only-by-the-owner-the-system-admin-role-and-super-admins-49).

1.1.2 is a security and correctness patch on top of 1.1.1. It has **no database
migrations**, no dependency changes and no new settings. PostgreSQL 16 is the only
supported database engine, as in 1.1.1. MySQL and MariaDB are not yet supported: support
is planned for 1.2.0 and has not been qualified. Some API answers change on purpose; each
change is listed in [Behaviour changes at a glance](#behaviour-changes-at-a-glance), with
how to keep the old behaviour where that is possible.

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
| #45 | Documentation corrections |
| #49 | API keys cannot issue, rotate or revoke keys above their own privilege; master keys only for the owner, the system Admin role and super admins; derived keys never outlive an expiring issuer |
| #50 | Analytics list, summary, Dashboard page and ingestion authorization; ingestion limits; DevTools bodies and record diagnostics; payments validation and rate limits; the rate-limit plugin enforced, tighten-only |
| #51 | App-user identity privacy: relations to app users, `?include=`, file-upload ACLs, login timing |
| #52 | A write returns the record only to a caller that may read it; otherwise a receipt |
| #53 | Record writes re-check relation targets and the writer's own permission under row locks, with retries; updates merge onto the committed record; the record-data shape boundary pinned by tests. Includes #51 and #52 |
| this PR | Documentation: these notes, and the documents they link to, for the final 1.1.2 |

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
   approves. Do not run `php artisan cache:clear` afterwards (see
   [Documentation corrections](#documentation-corrections)).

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
  the record ACL (as on the records listing) and the term are all part of the query. The
  term is matched against each record's `data` with the fields hidden from that caller on
  that record removed, so hidden values, and whether a hidden field exists, never affect
  the result. Pages are full, positions depend only on records the caller may read and
  values the caller may see, and `meta.total` is always present and exact. There is no
  scan bound.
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

Timing is not addressed: records that carry hidden fields cost more to match. Search stays
on by default and has no switch to turn it off. Details:
[FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md#hidden-fields-and-public-keys-n4),
[COLLECTION_APP_USER_PERMISSIONS.md](../COLLECTION_APP_USER_PERMISSIONS.md#three-places-that-reached-around-the-gate),
[RATE_LIMITS.md](RATE_LIMITS.md).

### API keys cannot issue, rotate or revoke keys above their own privilege (#49)

From 1.0.0 to 1.1.1, the key routes (`/api/apps/{app}/keys`: create, `…/{key}/regenerate`,
`…/{key}/revoke`) checked only that the caller held `keys.manage`. Nothing compared the
calling key with the key it created, rotated or revoked. An `admin` key, even one scoped to
`keys.manage` alone, could create a `master_key`, rotate the app's master key and receive
the new value (cutting off its real holder), revoke the master key, or create unscoped keys
wider than its own scopes. Any `admin` key was therefore equivalent to the master key.

Now, for a request authenticated with an API key:

- **Only a master key** creates, rotates or revokes a master key.
- **Any other key** it creates or rotates must have capabilities that are a **subset of the
  caller's own** (the type's capabilities, narrowed by `scopes` when the list is not
  empty). Rotation copies the old key's type and scopes, so they are checked against the
  caller.
- **A key revokes** only keys whose every capability it holds, so a narrower key cannot cut
  off a wider key or the master key. A key may still revoke itself or an equal key.
- **A derived credential never outlives its issuer.** A key with an expiry, the master key
  included, creates or rotates only keys that expire no later than it does. Omitting
  `expires_at`, or sending `"expires_at": null`, asks for a key that never expires and is
  refused. Rotation copies the old key's expiry and ignores the request body. No route
  edits an existing key's expiry, type or scopes.

Each refusal is `403`, `code: FORBIDDEN`, with one of these messages:
`Only a master key can {create|rotate|revoke} a master key.`,
`This API key cannot {create|rotate|revoke} a key with capabilities it does not hold: a, b.`,
or `This API key expires, so it cannot {create|rotate} a key that outlives it.`. The checks
run after the existing ones, so a key id of another app still gets `404`. Nothing changes
for a master key apart from the expiry rule. Listing keys is unchanged. Details:
[APP_KEYS.md](../APP_KEYS.md#managing-keys-with-a-key).

Core does not record who created a key. See
[Operator actions](#operator-actions) for how to review keys an `admin` key may have issued.

### Master keys are managed only by the owner, the system Admin role and super admins (#49)

Core 1.1.x does not include team membership management; an app is managed by its owner
and platform super admins. The role rules below apply to member records if they exist (for
example, created directly in the database), and are enforced as described.

Dashboard members (the Dashboard, the API with a Dashboard session or Sanctum token, and
the CLI) still need `keys.manage` for every key route. To create, rotate or revoke a
**master key**, they now also need to be one of:

- the app's **owner**;
- a member whose role is the app's **system Admin role** (the role Mozia creates with every
  app, slug `admin`) and still grants `keys.manage`;
- a **super admin** of the instance.

A custom role is never the system Admin role: not one named "Admin", not one that takes the
`admin` slug, and not one that grants every permission. Members of a custom role with
`keys.manage` keep managing every other key type and get `403`, `code: FORBIDDEN`,
`Only the app owner or a member of the system Admin role can {create|rotate|revoke} a master key.`
for a master key. The settings page no longer offers them the master key type, or rotate
and revoke on a master key; the server enforces the rule either way. Details:
[APP_KEYS.md](../APP_KEYS.md#managing-keys-from-the-dashboard-or-the-cli).

### A write returns the record only to a caller that may read it (#52)

Write permission is not read permission, but a record create or update (`POST`, `PUT`,
`PATCH`) answered with the full record whatever the caller could read: every field, the
ACL and the owner id. So a write, including a `PATCH` that changes nothing, was a read of
any record the caller could write:

- an app user named in `acl.write` but not in `acl.read`, who gets `404` on `GET`;
- an app user writing to a collection whose `app_user_permissions` allow `create` or
  `update` but not `read` (a write-only inbox);
- a key scoped without `records.read`, which may not `GET` any record;
- a `rest_api_key`, `write` or `admin` key, for the records with a `read` grant it gets
  `404` for;
- a Dashboard member who may update a record but not view it.

The body of a successful create or update is now decided as `GET` would decide it, on the
record the write produced (with the ACL it now carries). A caller that may read that record
gets exactly the body `GET` returns, with the same field redaction (`field_access`, N4) and
metadata rules (N1), as in 1.1.1. Any other caller gets a **receipt**:

```json
{"success": true, "data": {"id": 42, "app_id": 1, "collection_id": 7, "readable": false,
  "created_at": "…", "updated_at": "…"}}
```

The receipt has exactly these six keys, in this order: `id`, `app_id`, `collection_id`,
`readable` (always `false`), `created_at`, `updated_at`. It has no `data`, `included`,
`acl`, `created_by` or `is_owner`. A readable record's body never carries `readable`. The
status (`201` or `200`) and the write itself are unchanged: every write that succeeded on
1.1.1 still succeeds and stores the same values. `DELETE` answers are unchanged; they never
carried the record. The master key and the app owner read every record, so their answers do
not change.

Clients must check `readable === false` before reading fields from a write result. Some
1.0.0 SDKs do not handle a receipt: see [Client SDK compatibility](#client-sdk-compatibility).

### App-user identities stay private (#51, #41)

Before 1.1.2 an app user could learn which app users exist, and their names, through
relations, `?include=`, file-upload ACLs, `resend-verification` and login timing. The rule
now: **for an app-user principal, no response depends on whether another app user exists**,
and app users and public keys never receive another app user's name. Keys and Dashboard
members are trusted and unchanged. Details:
[IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md#relations-to-app-users-r4-112).

- **Relations to `app_users` (#51).** An app user may name, without an existence check,
  only themselves, the app users the record's ACL grants (`read.app_users` or
  `write.app_users`, as the record will carry it after the write), and, on an update of a
  record they can read, ids already stored in its `app_users` relation fields. Any other id
  is refused with the answer a missing app user gets, whether it exists or not:
  `422 VALIDATION_ERROR` on `data.<field>`, "The <field> relation references missing app
  users.". A relation to an ACL grantee who does not exist is stored, as the ACL grant is.
  Keys and Dashboard members keep the existence check (`201` for an existing id, `422` for
  a missing one). `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false` restores the 1.1.1 rule,
  and with it the oracle.
- **`?include=` on a relation to `app_users` (#51).** App users and public keys get
  `{id, app_id, data: {}, created_at: null, updated_at: null}` for every included app user
  except an app user's own entry, whether that id exists or not. Secret and master keys
  (name and email) and Dashboard members (name; email with `app_users.read`) are unchanged.
  No Mozia SDK sends `include`. To show other users' names, publish them the way the
  examples do: a `profiles` collection in which each user writes their own entry.
- **File-upload ACLs (#51).** An app user's upload ACL ids are no longer checked for
  existence: ids that are not users of the app are left out of the stored ACL, and the
  answer is the same `201`. The file response never carries the ACL. Keys and Dashboard
  members keep the `422`.
- **Login timing (#51).** An unknown address is now checked against a stand-in password
  hash, so it costs as much as a wrong password for a known one. The body was already the
  same for every failure.
- **`resend-verification` (#41).** `POST /api/apps/{app}/auth/resend-verification` is
  public. It answered an unknown address, a verified account and an unverified account with
  three different messages. Every address now gets the same `200` body: "If an unverified
  account with that email exists, a verification link has been sent." Only an unverified
  account is sent a link, as before. The route keeps its limit of 5 requests a minute.
- **Signup is unchanged.** It still answers "This email is already registered for this
  app." for a registered address; see [Known open issues](#known-open-issues).

### Record writes re-check their authorization under row locks (#53)

A record write was authorized before its database transaction: the relation readability
check for app users (F6, 1.1.1) and the writer's own permission (for an app user, the
collection's app-user `create`, `update` or `delete` permission and, on update and delete,
the record's `write` ACL; for a Dashboard member, the record's `write` ACL as the record
policy reads it). A revocation committed while the write was in flight (a target's ACL or
its collection's read permission, the record's `write` ACL rewritten by its creator, the
owner turning off a collection permission) did not stop the write.

- **Re-checked under locks.** Inside the write's transaction, the record being updated or
  deleted is locked `FOR UPDATE`, its relation targets `FOR SHARE`, and then, for an app
  user, the written collection and the target collections `FOR SHARE`. The writer's own
  permission is decided again on the locked rows, then the relation readability and
  delete-rule checks. A write whose permission was revoked is refused exactly as the same
  request is refused once the revocation has committed (`404` for an app user,
  `403 FORBIDDEN` for a Dashboard member), and nothing is written. A target that has become
  unreadable is refused exactly like a missing one (`422`, the same body). A revocation
  that comes later waits for the write.
- **Revocations lock what they change.** A record ACL change goes through the update path
  and holds the record `FOR UPDATE`. A collection update locks the collection row
  `FOR UPDATE` and applies the change to the row as committed.
- **One lock order, and retries.** Records in ascending id (the updated record at its own
  place), then collections in ascending id. A collection delete locks its records before
  the collection row. Record creates and updates, and collection deletes, retry a deadlock
  or serialization failure that the database still reports (three attempts in all) instead
  of answering `500`.
- **Not covered.** Authentication happens once per request: a session or key revoked while
  a request is in flight does not stop that request. A Dashboard member's app membership
  and role permissions are read again at the re-check but not locked.

Cost: every update and every API delete takes one row lock on the record, and app-user
writes one share lock on the collection row; a frequently referenced record serialises its
ACL updates behind in-flight writes that name it.

### Analytics data requires `analytics.read` (#46, #50)

From 1.0.0 to 1.1.1, the analytics routes were authorized on app membership. The analytics
plugin's export, `GET /api/apps/{app}/analytics/export`, checked only that the plugin was
enabled: any app user with a valid session, and any Dashboard member of the app whatever
their role, could download up to 5000 of the app's analytics events, and the route had no
rate limit. The analytics module's list `GET /api/apps/{app}/analytics`, its summary
`GET /api/apps/{app}/analytics/summary` and the Dashboard page `/apps/{app}/analytics` let a
member whose custom role lacks `analytics.read` read the app's events. App keys already
needed `analytics.read` everywhere.

- **Keys** need `analytics.read`, from their type and, when the key has `scopes`, from its
  scopes. Public keys never hold it.
- **Dashboard members** need the `analytics.read` role permission. The owner and the system
  roles (admin, editor, viewer) have it; members of a custom role without it are refused.
- **App-user sessions are refused** with `403 FORBIDDEN`, by principal, even when the
  request also carries a Dashboard login.
- **Export (#46): the plugin state is told only to authorized callers.** "Analytics plugin
  not enabled." goes only to a caller that may read analytics; any other caller gets the
  same `403` whether the plugin is on or off. The response shape, `limit` (default 1000, at
  most 5000) and the plugin-disabled body are unchanged.
- **Export (#46): rate-limited** with the SDK stack, as search is
  ([RATE_LIMITS.md](RATE_LIMITS.md#analytics-export)). A key of another app gets `403`
  instead of `401`, and a super admin who is not a member of the app is admitted.
- **List (#50): `limit` is clamped to 1–1000** (the records listing's maximum) and `skip` to
  0 or more. A negative `limit` used to remove the limit, so `?limit=-1` returned every
  event of the app in one page. `meta.limit` and `meta.skip` report the values applied. The
  default page size (20) is unchanged.

### Analytics ingestion requires `analytics.write` and validates events (#50)

`POST /api/apps/{app}/analytics` is the client ingestion endpoint: keys holding
`analytics.write`, public client keys included, send events. Dashboard members were
admitted on membership, so a viewer could write events into the app's analytics, and a
client could send events named like the ones Core records itself. Now:

- **Dashboard members** need the `analytics.write` role permission. The owner and the admin
  role hold it; the editor and viewer roles do not. Sending grants no read.
- **Authorization runs before validation**, so a refused caller gets `403`, never `422`.
- **Names starting with `platform.` (any case) are refused** (`422`): they are reserved for
  the events Core records itself, whose `app_user_id` comes from the server. A client could
  send one with any `app_user_id` before.
- **Limits** (`422`): `event` is 1–255 printable characters; `payload` has at most 100
  top-level fields, 5 levels of nesting and 16384 bytes of JSON. Until 1.1.1 a payload
  was limited only by the request size.
- Unchanged: keys still need `analytics.write`, app-user sessions are still refused, the
  event's app comes from the route, ingestion runs the SDK rate limits, and nothing records
  who sent an event
  ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#analytics-events-are-not-attributed-to-a-user)).

### DevTools return logged bodies and record data only to readers entitled to them (#50)

DevTools are off by default (`MOZIA_DEVTOOLS_ENABLED=false`); this applies where an operator
turned them on. `devtools.read` alone was enough to read data that the records and
analytics routes refuse the same member:

- **Request logs** (`GET devtools/api-logs`, the API debugger page, replay) returned the
  stored request and response bodies of every caller: an app user's private record, a
  field hidden from the reader. The bodies are now returned only to a reader who may manage
  the app's master keys, by the same rule as master keys themselves (#49): the app's owner,
  a member of the system Admin role that still grants `keys.manage`, and super admins.
  Every other reader with `devtools.read` gets `null` bodies and `bodies_withheld: true`,
  a member of a custom role with `keys.manage` included (member records exist only if
  created outside Core: see
  [Master keys](#master-keys-are-managed-only-by-the-owner-the-system-admin-role-and-super-admins-49)).
  `keys.manage` without `devtools.read` gives no
  DevTools access (`403`). `limit` is clamped to 1–200 (default 100); a negative `limit`
  returned every stored request.
- **Record diagnostics** (record versions, records by collection, query explain) also need
  `records.read`. Record ACL and field privacy were already applied.
- **The event log page** also needs `analytics.read`.

Credentials were already redacted everywhere and still are
([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#devtools-conditional)). The bodies go
only to readers who could already read every record and field of the app through a master
key, so they never show a reader more than that reader could otherwise reach.

### Payments: amounts are validated and the routes are rate-limited (#50)

The payments plugin is off by default (`MOZIA_PAYMENTS_ENABLED`).

- **Validation before the provider.** `create-intent` accepted any integer from 50 up, any
  three-character currency and any metadata, and passed them to the provider. It now
  refuses with `422`, before the provider is called: an amount that is neither a JSON
  integer nor a string of digits only (every JSON float, `1000.0` and `500.0` included,
  signs, exponents, booleans, `null`, arrays and objects are refused), above 99999999
  (Stripe's eight-digit maximum), or not ending in 0 in a three-decimal currency; a
  currency that is not an ISO 4217 code of a circulating currency; metadata over Stripe's
  limits (50 keys with Core's `app_id`, 40-character names, 500-character values, no
  nesting). The currency is sent lowercase. The floor of 50 is unchanged. See
  [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#payments-not-included-opt-in).
- **Rate limits.** `POST /api/apps/{app}/payments/create-intent`,
  `GET /api/apps/{app}/payments/config` and `GET /api/apps/{app}/rate-limit/config` ran
  without any rate limit, so any principal of the app, a public client key included, could
  create PaymentIntents at the provider as fast as it could send requests. They now run the
  SDK stack, as search and the export do ([RATE_LIMITS.md](RATE_LIMITS.md#plugin-routes)).
  Authorization is unchanged (`payments.create`, `payments.read`, `app.read` for keys). A
  refused, invalid or throttled request never reaches the payment provider. A key of
  another app gets `403` instead of `401`, and a super admin who is not a member of the app
  is admitted.

### The rate-limit plugin's setting is enforced, and can only lower the limit (#50)

The "Per-App Rate Limit" plugin stored `requests_per_minute` and reported it, but nothing
enforced it. It now lowers the per-principal SDK limit of its app
([RATE_LIMITS.md](RATE_LIMITS.md#per-app-limit-rate-limit-plugin)); it can never raise it.
Saving a value that is not a whole number from 1 up to the server's
`MOZIA_RATE_LIMIT_SDK_REQUESTS` (120 by default) is refused with `422`. A value stored
before 1.1.2 above the server's limit, or unusable, is ignored: the server's limit applies,
and `GET /rate-limit/config` reports the limit actually enforced.

The setting is read, and decrypted, on every authenticated SDK request of its app. If an
enabled setting can no longer be decrypted, because `APP_KEY` was changed without the old
key in `APP_PREVIOUS_KEYS`, every authenticated SDK request of that app answers `500`: Core
does not run without a limit the owner configured. Before 1.1.2 only the plugin's own
routes failed. See [Operator actions](#operator-actions).

### Dashboard password routes are throttled (#43)

Laravel Fortify registers three Dashboard routes without a throttle: `POST /forgot-password`
answered at any speed, `POST /reset-password` checked a reset token for any registered
address on every request, and `POST /user/confirm-password` allowed unlimited password
guesses to anyone holding a Dashboard session. Each is now limited to **6 requests a
minute**, with its own bucket: per client address for guests, per Dashboard user once
signed in. Details: [RATE_LIMITS.md](RATE_LIMITS.md#dashboard-password-routes).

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
  stale copy cannot write back a reference the delete relied on (#53, see
  [Record writes re-check their authorization](#record-writes-re-check-their-authorization-under-row-locks-53)).
- Renaming the target collection detaches the rules that name it, as it detaches the
  relations. A schema rollback can restore a rule from the schema history; it is then
  enforced.

> **Compatibility: many apps are affected.** The Dashboard saved `restrict` on every
> relation it created before 1.1.2, so in many apps deleting a record that another live
> record references now answers `409 RELATION_DELETE_RESTRICTED` where it succeeded in
> 1.1.1. Review your schemas before upgrading, and remove the rules you do not want:
> removing a rule removes the protection. See
> [UPGRADES.md](UPGRADES.md#relation-delete-rules-on_delete).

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

A map whose keys are exactly `0`, `1`, `2`, … is still stored as a list, and `{}` as `[]`:
this boundary is now pinned by tests (#53) and documented in
[Known open issues](#known-open-issues).

### Concurrent updates of different keys both survive (#53)

An update merged its `data` onto the copy of the record read before its transaction, so of
two concurrent updates of different keys, the later one wrote back the other's keys as it
had read them. The update now merges onto the record as locked and committed: both changes
are kept. Two updates of the same key, or of the ACL (which is replaced whole), still end
with the later one.

## Documentation corrections

These correct documents shipped with 1.1.1, or add documents for 1.1.2. They describe the
behaviour above; they change none.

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
  reads; that a key which can write records may update or delete any record of its app,
  so the read rule is not a confidentiality boundary against it, and what the write
  response returns; managing keys with a key, and from the Dashboard or the CLI. Earlier
  text saying a server "uses a secret key" to read the ACL or every field of app-user
  records was wrong: that needs the master key.
- **Known limitations** ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations),
  new section): what Core 1.1.2 does not do, or does only partly. The open issues below
  are its short form.
- **Developer responsibilities and trusted backends**
  ([TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md), new): what Core enforces, what the
  application owns, and the trusted-writer pattern with its limitations. It is a design
  recommendation, not a production-proven pattern.
- **New sections** for the 1.1.2 fixes: the DevTools access contract, the payments field
  table and analytics ingestion in FEATURE_AVAILABILITY; relations to app users and email
  addresses in [IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md); plugin routes and the
  rate-limit plugin in [RATE_LIMITS.md](RATE_LIMITS.md).
- **Stale statements corrected:** README no longer advertises version history and roles
  without qualification, and no longer says an update returns the full record to any
  writer; FIELD_CONFIDENTIALITY no longer says the roster and push pages serve emails to
  every member, states what the hidden-field 422 can reveal, and states what `?include=`
  gives app users and public keys since #51; GETTING_STARTED no longer
  says Core serves push and functions to server keys; IDENTIFIER_DISCLOSURE lists the
  remaining email-address oracle.

## Behaviour changes at a glance

Every status or body change in 1.1.2. "Opt out" says how to keep the 1.1.1 behaviour where
that is possible.

**Keys (#49)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| An `admin` key (any scopes) creates, rotates or revokes a master key | done; rotation returned the new master key value | `403 FORBIDDEN`, "Only a master key can … a master key." | none; use the master key, or the owner or a system Admin member |
| A key creates or rotates a key with capabilities the caller lacks (for example a scoped key asking for wider scopes, no scopes or `scopes: []`) | done | `403 FORBIDDEN`, "This API key cannot … a key with capabilities it does not hold: …" | none; create it from the Dashboard or with a wider key |
| A key revokes a key with capabilities the caller lacks | done | `403 FORBIDDEN`, same message | as above |
| A key with an expiry (the master key included) creates a key with no expiry, `"expires_at": null` or a later expiry, or rotates such a key | done | `403 FORBIDDEN`, "This API key expires, so it cannot … a key that outlives it." | none; give the new key an earlier expiry, or use a Dashboard member |
| A member of a custom role with `keys.manage` (Dashboard, Sanctum token, CLI) creates, rotates or revokes a master key | done | `403 FORBIDDEN`, "Only the app owner or a member of the system Admin role can … a master key." | none; the owner, a system Admin member or a super admin does it |
| Settings page for a member of a custom role with `keys.manage` | master key type, rotate and revoke offered | not offered for master keys | as above |

**Records (#52, #53, #40, #44)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Record create or update (`POST`, `PUT`, `PATCH`, `PATCH {}` included) of a record the caller may not `GET` afterwards | full record: `data`, `acl`, `created_by` | receipt: `id`, `app_id`, `collection_id`, `readable: false`, `created_at`, `updated_at` | none; `GET` with a principal that may read it (the master key reads every record) |
| App-user record write naming a target whose read access is revoked while the write is in flight | relation stored | `422`, as for a missing target | none |
| Record create, update or delete whose own permission (collection app-user permission, record `write` ACL) is revoked while the write is in flight | written | refused as after the revocation: `404` (app user), `403` (Dashboard member); nothing written | none |
| Record create or update, or collection delete, that hits a database deadlock or serialization failure | `500` | retried, three attempts in all | none |
| Two concurrent updates of different keys of one record | the later one wrote back the other's keys as it had read them | both changes kept | none |
| Collection create or update with a new or changed non-null `on_delete` | stored | `422` on `schema.fields.N.on_delete` | none; send `null`, leave it out, or send the stored value unchanged |
| Record delete of a record a live record references through a field with a stored `on_delete` (any value) | deleted; references left dangling | `409 RELATION_DELETE_RESTRICTED` | remove the rule (`on_delete` `null` or absent), or remove the references first |
| Collection delete while another collection's live records reference its live records through a stored rule | deleted | `409 RELATION_DELETE_RESTRICTED` | as above |
| Record `data` or `included` map with all-numeric keys, over REST and on the Dashboard | renumbered into a list | object, as stored (keys exactly `0`…`n-1`, and `{}`, are still lists) | none |
| Record update with numeric keys in `data` | appended and renumbered | replaced or added by key | none |

**App-user identity (#51, #41)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| App-user record write with a relation to an existing app user who is not the caller, not granted by the record's ACL and not already on the record | `201` / `200` | `422 VALIDATION_ERROR` on `data.<field>`, as for a missing app user | grant the user in the record's ACL, or write with a server key; `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false` (reopens the oracle and the F6 relation check) |
| App-user record write with a relation to a missing app-user id that the record's ACL grants | `422` | stored, as the ACL grant is | as above |
| `?include=` of an `app_users` relation by an app user (other than their own entry) or a public key | display name and timestamps | `{id, app_id, data: {}, created_at: null, updated_at: null}` | none; publish names in a `profiles` collection |
| App-user file upload whose ACL names ids that are not users of the app | `422` | `201`; those ids left out of the stored ACL | none |
| `resend-verification` for a verified or an unverified address | "Email is already verified." / "Verification link has been sent." | the same message as for an unknown address | none |

**Search (#39)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Search, with unreadable or hidden-only matches inside the requested window | page cut before filtering: shorter than `limit`, possibly empty | full page over what the caller may read and see | none |
| Search `meta.total` | omitted when more than 1000 records matched, for every caller but the master key | always present: exact count of the matches the caller may read and see | none |
| Search for a value under a top-level key that also holds a field hidden from the caller by a dotted name (`profile.ssn`) | matched if the value is visible | not matched for that caller on that record | none |
| Search term with `%` or `_` | wildcards | literal characters | none |
| Search with a key of another app | `401` | `403 FORBIDDEN`, "API key does not belong to this application." | none |
| Search by a super admin who is not a member of the app | `403` | answered | none |
| Search over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget, shared with the records routes | raise the SDK limits ([RATE_LIMITS.md](RATE_LIMITS.md)) |

**Analytics and DevTools (#46, #50)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Analytics export with an app-user session | events returned | `403 FORBIDDEN` | none |
| Analytics export, list or summary, or the Dashboard analytics page, by a member whose role lacks `analytics.read` | answered | `403 FORBIDDEN` | grant `analytics.read` to the role |
| Analytics export by a caller 1.1.2 refuses (app user, member without `analytics.read`), plugin not enabled | `403` "Analytics plugin not enabled." | `403` "This action is unauthorized.", the same as with the plugin enabled | none |
| Analytics export with a key of another app | `401` | `403 FORBIDDEN` | none |
| Analytics export by a super admin who is not a member of the app | `403` | answered | none |
| Analytics export over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget | raise the SDK limits |
| Analytics list with `limit` below 1 or above 1000 | below 0: every event; 0: none; above: as asked | clamped to 1–1000, reported in `meta.limit` | page with `skip`, or use the export |
| `POST /analytics` by a member whose role lacks `analytics.write` (editor, viewer) | recorded | `403 FORBIDDEN` | grant `analytics.write` to the role |
| `POST /analytics` with an invalid body by a caller who may not track | `422` | `403 FORBIDDEN` | none |
| `POST /analytics` with an event name starting with `platform.` | recorded | `422 VALIDATION_ERROR` on `event` | use another name |
| `POST /analytics` with control characters in `event`, or a payload over 100 top-level fields, 5 levels or 16384 bytes | recorded | `422 VALIDATION_ERROR` | shorten the payload |
| DevTools request logs, replay and the API debugger page, for a reader who may not manage master keys (anyone but the owner, a system Admin member with `keys.manage` and a super admin; a custom role with `keys.manage` included) | bodies returned | `request_body`/`response_body` `null`, `bodies_withheld: true` | none; the owner, a system Admin member or a super admin reads them |
| DevTools `api-logs` with `limit` below 1 or above 200 | below 0: every request; above: as asked | clamped to 1–200 | none |
| DevTools record diagnostics without `records.read`; event log page without `analytics.read` | answered | `403` | grant the permission |

**Plugins (#50)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Payments `create-intent` with an `amount` that is not a JSON integer or a string of digits (any JSON float, `1000.0` included; a sign, an exponent, a boolean, `null`, an object), above 99999999, a non-ISO 4217 currency, a three-decimal amount not ending in 0, or metadata over Stripe's limits | sent to the provider | `422 VALIDATION_ERROR` | none |
| Payments `create-intent` and `config`, `rate-limit/config` over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget | raise the SDK limits |
| Payments and `rate-limit/config` with a key of another app | `401` | `403 FORBIDDEN` | none |
| Rate-limit plugin `requests_per_minute` | stored, not enforced | lowers the app's per-principal SDK limit | disable the plugin or clear the setting |
| Saving a rate-limit plugin `requests_per_minute` above the server's limit, below 1, or not a whole number | stored | `422 VALIDATION_ERROR` on `config.requests_per_minute` | none |

**Dashboard (#43)**

| Request | 1.1.1 | 1.1.2 | Opt out |
|---|---|---|---|
| Dashboard `POST /forgot-password`, `/reset-password`, `/user/confirm-password`, 7th request within a minute | answered | `429` | none |

Error bodies keep their existing shapes (`{"success": false, "message": …, "code": …}`).
`RELATION_DELETE_RESTRICTED` is a new code; the others are existing ones
(`VALIDATION_ERROR`, `FORBIDDEN`, `RATE_LIMIT`). A JSON request refused by a Dashboard
password-route throttle gets the `RATE_LIMIT` body; a browser form post gets the
framework's 429 page. The write receipt is a new success body.

## Client SDK compatibility

Applies to the published SDKs: `@mozia/js` 0.3.0, `@mozia/react-native` 0.2.0, the Flutter,
iOS and Android SDKs 1.0.0, and the CLI 0.2.0. **Not every SDK handles what 1.1.2 sends.**
Two response shapes matter:

- **The write receipt** (#52): a create or update of a record the caller may not read
  afterwards has no `data`. Who gets it from an SDK: app users with a write-only ACL grant,
  clients writing to write-only inbox collections, and server code that writes records
  with a `read` grant through a non-master key, or uses a key scoped without
  `records.read`.
- **`data` as a JSON list.** Core returns a record's `data` as a list when every field is
  hidden from the caller (`[]`), when its top-level keys are exactly `0` to `n-1` (see
  [Known open issues](#known-open-issues)), and when a field ACL leaves the caller only
  such keys. This is not new in 1.1.2, but 1.1.2 makes it documented behaviour, and
  realtime events carry the same shapes.

| SDK | Write receipt | `data: []` | Non-empty list `data` |
|---|---|---|---|
| Android 1.0.0 | **Crashes.** `data` is decoded as `null` into a non-null Kotlin `Map`; the app throws a `NullPointerException` where it reads `record.data` | decodes as an empty map | **Fails.** The call fails with `MoziaError` `INVALID_RESPONSE`, and one such record fails a whole query page; a realtime event is silently dropped |
| Flutter 1.0.0 | decodes; `data` is an empty map, and nothing tells a receipt from an empty record | **Throws** a Dart `TypeError` (not a `MoziaError`) from `get`, `create`, `update`, `patch`; one such record fails a whole `query()` page; a realtime event is dropped and an error emitted on the subscription | **Throws**, as for `[]` |
| `@mozia/js` 0.3.0, `@mozia/react-native` 0.2.0 | passed through; the types declare `data` as always present and have no `readable`, so `result.data.data.title` throws a `TypeError` in app code with no compiler warning | passed through as an array typed as an object | as for `[]` |
| iOS 1.0.0 | decodes; `data` is `[:]`, with no `readable` flag | decodes as `[:]` | **Silently lost:** decoded as `[:]` |
| CLI 0.2.0 | printed as received | printed as received | printed as received |

The failures on list-shaped `data` exist against 1.1.1 too (1.1.1 turned more maps into
lists); the Android receipt crash is new with 1.1.2. The `409 RELATION_DELETE_RESTRICTED`
error reaches every SDK as an error with that code. Search, analytics and collection schemas are not exposed by any SDK.

**1.1.2 needs SDK changes.** None of the fixed releases below has been published or tested
against 1.1.2 yet; each is **pending**, and its version number is announced with the
release.

- **Android and Flutter must be fixed before the public launch.** Fixed Android and
  Flutter releases (version numbers announced with each release) decode a receipt and
  list-shaped `data`, `acl` and `included`, and add a `readable` flag that tells a receipt
  from an empty record.
- **JS and React Native types:** the next `@mozia/js` release (pending) adds the receipt
  type, `readable` and an `isReadable()` guard, and turns list-shaped `data` into an
  object; the next `@mozia/react-native` release (pending) follows it. These are breaking
  type changes: code that reads `result.data.data` after a create or update must narrow
  the result first.
- **iOS:** lower priority. 1.0.0 does not fail; it decodes non-empty list `data` as an empty
  dictionary. The next iOS release (pending) keeps those values and adds `readable`.
- **CLI 0.2.0:** no change needed; it prints responses as received.

Until the fixed releases are out:

- **Every client:** check `readable === false` (or a missing `data`) before reading fields
  from a create or update result. To get the record, keep what you sent, or `GET` it with a
  principal that may read it.
- **Android 1.0.0:** do not run writes that can return a receipt (write-only ACL grants or
  inbox collections, keys scoped without `records.read`, key writes of records with a
  `read` grant), and do not give a record's `data` top-level keys `0` to `n-1`.
- **Flutter 1.0.0:** do not hide every field of a record from a reader, and do not give a
  record's `data` top-level keys `0` to `n-1`.
- **iOS 1.0.0:** do not give a record's `data` top-level keys `0` to `n-1`.
- In every app, use keys that are not the sequence `0` to `n-1` (for example `"k0"`).

Other changes a client sees, all through status codes and bodies that already exist:

- Search: `429 RATE_LIMIT` with `Retry-After` and `X-RateLimit-*` headers, as on the
  records routes; `403 FORBIDDEN` instead of `401` for a key of another app; full pages
  and a `meta.total` that is always present; `%` and `_` match literally, so a client that
  relied on them as wildcards gets fewer hits.
- Records: deleting a record can answer `409` with `code: "RELATION_DELETE_RESTRICTED"`
  where the app has a stored relation delete rule. Show the message, or clear the
  references first.
- Records: a `data` or `included` map with numeric keys that are not exactly `0` to `n-1`
  now arrives as a JSON object, as realtime already delivered it. A client that read the
  renumbered list by position must read by key.
- Records: an app user's relation to another app user who is not granted by the record's
  ACL gets `422`, as for a missing user; `?include=` gives app users and public keys
  `{id, app_id, data: {}, created_at: null, updated_at: null}` for other app users. Such an
  entry has no `collection_id`, and its timestamps are `null`.
- Collections: `schema.fields[*].on_delete` is returned as stored, as in 1.1.1; sending a
  new or changed non-null value gets `422 VALIDATION_ERROR` with
  `errors["schema.fields.N.on_delete"]`.
- `resend-verification`: still `200` with `success: true`; only `message` changes. A
  client that showed "Email is already verified." now shows the generic text.
- Analytics: the export refuses app-user sessions with `403`; ingestion refuses
  `platform.` names and oversized payloads with `422`.

## Settings

No new settings, and no default changes.

- `MOZIA_SEARCH_MAX_EXACT_TOTAL` (`mozia.search.max_exact_total`) is no longer used by
  search: there is no scan bound, and `meta.total` is always exact. The key is kept so
  existing configuration keeps loading; setting it has no effect.
- `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false` (default `true`), which already turned off
  the F6 relation check, now also restores the 1.1.1 rule for relations to `app_users`,
  and with it the identity oracle (#51).
- `MOZIA_RATE_LIMIT_SDK_REQUESTS` is now also the upper bound of the rate-limit plugin's
  `requests_per_minute` (#50).

## Operator actions

1. **Upgrading from 1.1.0 or earlier:** run the legacy ACL audit first
   ([above](#required-before-upgrading-legacy-acl-audit)).
2. **Review relation delete rules before upgrading.** Most apps created from the Dashboard
   have them, and deletes that succeeded on 1.1.1 can now answer `409`. Find them, decide
   per rule, and remove the ones you do not want:
   [UPGRADES.md](UPGRADES.md#relation-delete-rules-on_delete).
3. **Check your client SDKs** against [Client SDK compatibility](#client-sdk-compatibility)
   before upgrading an app whose clients use the Android or Flutter SDK 1.0.0.
4. **Back up, deploy, restart workers**, following
   [UPGRADES.md](UPGRADES.md#upgrading-to-112). No migration is added: `migrate` reports
   nothing to run. **No cache action is needed; do not run `php artisan cache:clear`.** If
   you cache configuration or routes, run `php artisan config:cache` and
   `php artisan route:cache` again after deploying: a route cache built from 1.1.1 lacks the
   new middleware of the search, analytics export, payments and `rate-limit/config` routes
   and the Dashboard password-route throttles.
5. **If you followed the 1.1.1 bulk remediation:** you did not need `cache:clear`. If you ran
   it, there is nothing to undo: it dropped live realtime subscriptions, so clients must
   subscribe again, and it reset rate-limit counters.
6. **Review keys an `admin` key may have issued** (#49). Until 1.1.2 is deployed, treat
   every `admin` key as equivalent to the master key. Core does not record who created a
   key, and the key routes are not in the request log, so use the key list with your web
   server's access log (`POST /api/apps/{app}/keys`, `…/regenerate`, `…/revoke`). This
   read-only query lists the keys to review:

   ```sql
   SELECT id, app_id, key_type, name, key_hint, scopes, expires_at,
          is_revoked, revoked_at, created_at, last_used_at
   FROM app_keys
   WHERE key_type IN ('admin', 'master_key')
   ORDER BY app_id, created_at;
   ```

   A master key created after an app's first `admin` key, or a master key revoked or rotated
   when nobody on the team did it, needs an explanation. Revoke any master or `admin` key
   nobody can account for, and rotate the master key of any app whose `admin` key may have
   been exposed, as the owner, from the Dashboard (Settings, Keys).
7. **Grant permissions to custom Dashboard roles that need them:** `analytics.read` for the
   analytics export, list, summary and page; `analytics.write` for members who send events;
   `records.read` and `analytics.read` for DevTools diagnostics and the event log.
8. **Master keys** are now created, rotated and revoked only by the owner, members of the
   system Admin role and super admins, and only they see DevTools logged bodies. Move
   those tasks, or those members, accordingly. Both rights follow the system Admin role by
   its slug `admin`: renaming that role's slug removes them from its members (it fails
   closed), while the owner keeps them. Keep the slug `admin`.
9. **Scripts and tools that send schemas** must not add or change `on_delete`; they now get
   `422`. Sending back a stored value unchanged, `null`, or no key is accepted.
10. **Several operators behind one address** share the 6-a-minute budget for forgot and
    reset password.
11. **Rotate `APP_KEY` only with the old key in `APP_PREVIOUS_KEYS`.** An app whose enabled
    rate-limit plugin setting no longer decrypts answers `500` to every authenticated SDK
    request. Run `mozia:deployment-check` after any key change or restore (`encryption:
    FAIL` means stored secrets do not decrypt). To recover, put the old key back in
    `APP_PREVIOUS_KEYS`; if it is lost, delete the app's rate-limit setting
    (`DELETE /api/apps/{app}/plugins/rate-limit`) and enable it again with a new value
    ([RATE_LIMITS.md](RATE_LIMITS.md#a-stored-setting-that-no-longer-decrypts)).

## Known open issues

The full list is in [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations).

- **Android and Flutter SDK 1.0.0** do not handle the write receipt (Android) or
  list-shaped `data` (both). Fixed releases are pending: see
  [Client SDK compatibility](#client-sdk-compatibility).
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
  rewrite its ACL so that they read it ([APP_KEYS.md](../APP_KEYS.md)). The write response
  itself no longer returns a record the key cannot `GET` (#52).
- **Keys do not read `read.public: true` over REST, but receive it over realtime.** Public
  and non-master keys read a record only when it has no `read` grant, so an explicitly
  public record is hidden from them over REST; their realtime subscriptions still deliver
  it. Apps whose clients read with only a public key must keep those records key-written.
- **Signup tells whether an email address has an account.** It answers "This email is
  already registered for this app." A uniform answer would break the contract that signup
  returns a usable session. Signup is limited to 10 requests a minute per client address,
  and 5 per address and app.
- **The Dashboard's `POST /forgot-password` tells whether an operator account exists** for
  an email address. It is limited to 6 requests a minute per address.
- **Response times are not equalised everywhere.** Login is. Search costs more for records
  with hidden fields, including records the caller cannot read; `resend-verification`
  mails a link during the request for an unverified account; an app user's
  forgot-password stores a token for a known address.
- **A member with `roles.manage` can change role permissions**, including their own custom
  role's, as before. That still does not give master-key authority.
- **Some routes have no SDK rate limit:** `POST /apps/{app}/auth/logout`,
  `GET /apps/{app}/auth/me`, the app management API under `/apps`, `GET /api/user`,
  `DELETE /api/cli/token`, and the static plugin catalog `GET /api/plugins`. Put edge rate
  limits in front of them.
- **Search** can hide more than the record body does (dotted or malformed hidden-field
  entries), and has no ranking or full-text index.
- **Relations are never cascaded or cleared.** Stored delete rules are enforced only as
  restrict, relations to `app_users` are not enforced, and the reference check is not
  indexed.
- **Objects with keys `0` to `n-1`, and `{}`, are stored as lists.** In record `data`, at
  any depth, an object whose keys are exactly `"0"`, `"1"`, … `"n-1"` (in any order) is
  stored and returned as the list of its values, and `{}` as `[]`; every other object
  keeps its keys and no value is dropped. `{"data": {}}` is refused. Use other keys (for
  example `"k0"`), or a list. Details:
  [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations).
- **Authentication is not re-checked at commit.** A session or key revoked while a request
  is in flight does not stop that request; the next request is refused. A Dashboard
  member's app membership and role are re-read, not locked, when a write re-checks its
  permission.
- **A schema rollback can lose a deadlock** against app-user writes to, or relation writes
  into, the collection it rolls back. The database detects it; the write is retried, and
  the rollback answers `500` if it was the one cancelled. Run it again.
- **Analytics events are not attributed to a user.** Nothing records who sent an event;
  a `user_id` in the payload is whatever the client sent.
- **An unknown app id is still distinguishable.** A request to an app id that does not exist
  answers `404 Application not found.` before credentials are checked (pre-existing).
