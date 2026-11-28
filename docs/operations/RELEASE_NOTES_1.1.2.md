# Mozia Core 1.1.2 release notes (DRAFT)

> **DRAFT.** Not released and not yet qualified. These notes describe the integrated 1.1.2
> candidate.

<!-- 1.1.2: pending qualification. The backend suite (PHP 8.2 and 8.4 with PostgreSQL 16), the extended release gates and the Mozia Examples security suite have not run on the 1.1.2 candidate. Replace this comment with the PR list and the qualification summary, in the style of the 1.1.1 notes, once they have. Record no result that has not run. -->

<!-- 1.1.2: "Secret keys that may update records read every record" (A7) is pending owner sign-off. The rest of this document is written as if it ships. -->

**Upgrading from 1.1.0 or earlier still requires the legacy ACL audit first:** see
[Required before upgrading](#required-before-upgrading-legacy-acl-audit) below.

1.1.2 is a security and correctness patch on top of 1.1.1. It has **no database
migrations**, no dependency changes and no new settings. Some API answers change on
purpose; each change is listed below with how to keep the old behaviour, where that is
possible.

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

### Search pages and counts cover only what the caller may read

In 1.1.1, search cut each page from all records that matched the term, and only then
removed the records the caller may not read and the records whose only match was in a field
hidden from the caller. Such records still took a slot, so the page came back short. An app
user holding one older matching record could ask for `limit=1` and read an empty page as
"a newer record I cannot read contains my guess": other users' records and hidden fields,
read one guess at a time. `%` and `_` in the term acted as wildcards, which made guesses
cheap, and the route had no rate limit.

- **The record ACL is applied before paging.** The collection gate and the record ACL are
  part of the query, as on the records listing, so pages are full, positions depend only
  on records the caller may read, and `meta.total` is an exact count of them.
- **Hidden-field matches are removed before paging.** For a caller who may have fields
  hidden (app users, public keys, Dashboard members), readable records that carry
  `field_access.hidden_fields` are re-checked before the count and the page, and those
  whose only match is hidden are excluded. The re-check is bounded by
  `mozia.search.max_exact_total` (default 1000), counted over the readable records in the
  searched collections that carry `hidden_fields`, never over the term's matches, so the
  bound says nothing about any value. Above it, those records are left out of that
  caller's search and `meta.total` is omitted. Master and secret keys see every field and
  are not bounded.
- **The term is literal.** `%` and `_` match themselves.
- **Search is rate-limited.** The route runs the same middleware as the records routes:
  the address budget for failed authentication, authentication, then the caller's
  per-principal SDK budget, which search now shares with the records routes. Limits and
  defaults are unchanged.
- **Stable order.** Records created in the same second are ordered by id, newest first,
  so they keep their place from one page to the next.

Search stays on by default and has no switch to turn it off. Details:
[FIELD_CONFIDENTIALITY.md](FIELD_CONFIDENTIALITY.md#hidden-fields-and-public-keys-n4),
[COLLECTION_APP_USER_PERMISSIONS.md](../COLLECTION_APP_USER_PERMISSIONS.md#three-places-that-reached-around-the-gate),
[RATE_LIMITS.md](RATE_LIMITS.md).

### Relation `on_delete` is refused

In 1.1.1, `on_delete` (`restrict`, `nullify`, `cascade`) was accepted, validated and stored,
and the Dashboard saved `restrict` on every relation by default, but deleting a record
never read it: `restrict` did not block the delete, `cascade` deleted nothing and
`nullify` cleared nothing. Related ids were left dangling.

- **Any non-null `on_delete` is refused**, on every field type, when a collection is
  created or its schema updated: `422 VALIDATION_ERROR` on `schema.fields.N.on_delete`,
  "on_delete is not supported in this version: relations are not enforced when a target
  record is deleted. Remove on_delete or set it to null." `null` or no key is accepted.
- **Stored values are left in the database but no longer returned** by the API or the
  Dashboard. A schema read back and saved again (Dashboard, script or CLI) is accepted and
  drops the stored value. Renaming a collection or changing its permissions leaves the
  schema untouched.
- **The Dashboard no longer offers the option.** It says that relations are not enforced
  on delete.
- **Deleting a record still changes nothing that points to it.** An application that relied
  on `restrict`, `cascade` or `nullify` has to check or clear referencing records itself.
- Two places still show stored values: the schema history
  (`GET /api/apps/{app}/collections/{id}/migrations`) returns past schemas as recorded, and
  a schema rollback can restore a schema that holds `on_delete`, which is then stored and
  hidden on read like any other stored value.

### `resend-verification` no longer tells which addresses have an account

`POST /api/apps/{app}/auth/resend-verification` is public. It answered an unknown address,
a verified account and an unverified account with three different messages, so anyone could
list an app's registered addresses and tell verified accounts from unverified ones. Every
address now gets the same `200` body: "If an unverified account with that email exists, a
verification link has been sent." Only an unverified account is sent a link, as before. The
route keeps its limit of 5 requests a minute. Details:
[IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md#still-open).

The other app-user identifier oracles are not changed in 1.1.2: see
[Known open issues](#known-open-issues).

### Secret keys that may update records read every record

In 1.1.1 every key but the master key read only records whose ACL has no `read` grant,
which since F4 excludes every record an app user creates. A `rest_api_key`, `write` or
`admin` key could still overwrite or delete those records, and its update response
returned them in full, but it could not `GET`, list, include, search or subscribe to them.
A backend that had to read them needed the master key, which also manages keys, roles and
the app itself.

A non-public key of the app whose type and `scopes` grant both `records.read` and
`records.update` now reads every record of its app, like the master key: on show, listing
(including `meta.total` and cursors), `?include=`, search and realtime. Trusted backends
can use such a key instead of the master key; it is still a powerful server credential
and belongs on a server you operate.

Unchanged: public keys, the read-only `read` key, keys scoped without `records.update`, and
keys of another app keep the old rule (only records with no `read` grant). To keep a server
key from reading user data, create it with `scopes` that leave out `records.update`, or
use a `read` key. Details: [APP_KEYS.md](../APP_KEYS.md),
[TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md).

### Dashboard password routes are throttled

Laravel Fortify registers three Dashboard routes without a throttle: `POST /forgot-password`
answered at any speed, `POST /reset-password` checked a reset token for any registered
address on every request, and `POST /user/confirm-password` allowed unlimited password
guesses to anyone holding a Dashboard session. Each is now limited to **6 requests a
minute**, with its own bucket: per client address for guests, per Dashboard user once
signed in. Details: [RATE_LIMITS.md](RATE_LIMITS.md#dashboard-password-routes).

### Records with numeric keys keep their keys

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
  criteria; re-run it after restoring a pre-remediation backup.
- **Keys** ([APP_KEYS.md](../APP_KEYS.md), new): key types and capabilities;
  `webhook_key` authorizes nothing; `file_key` reaches files only; which records each key
  reads, including the 1.1.2 change above. Earlier text saying a server "uses a secret key"
  to read the ACL or every field of app-user records was wrong for 1.1.1, where that
  needed the master key.
- **Known limitations** ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations),
  new section): open app-user signup, no app-user disable/ban/delete, no app-user roles or
  groups (ACL `roles` are dashboard roles), which records each key reads, no server-only
  fields, no concurrency control, relations not enforced on delete, version history not an
  audit trail, Cloud Code, push and webhooks unavailable, realtime Beta, what search still
  does not do, identifier oracles, and routes without an SDK rate limit (more than the
  1.1.1 notes listed).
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
| Search, with unreadable or hidden-only matches inside the requested window | page cut before filtering: shorter than `limit`, possibly empty | full page over what the caller may read | none |
| Search `meta.total` when over 1000 records match but fewer are readable | omitted | exact count of readable matches (for example `0`) | none |
| Search by a redacted caller when more than `max_exact_total` readable records carry `hidden_fields` | those records searched and filtered after paging; `meta.total` omitted above 1000 raw matches | those records left out; `meta.total` omitted | raise `MOZIA_SEARCH_MAX_EXACT_TOTAL` (more rows checked per search) |
| Search term with `%` or `_` | wildcards | literal characters | none |
| Search with a key of another app | `401` | `403 FORBIDDEN`, "API key does not belong to this application." | none |
| Search by a super admin who is not a member of the app | `403` | answered | none |
| Search over budget | no limit | `429 RATE_LIMIT`; spends the caller's SDK budget, shared with the records routes | raise the SDK limits ([RATE_LIMITS.md](RATE_LIMITS.md)) |
| Collection create or update with a non-null `on_delete` | stored | `422` on `schema.fields.N.on_delete` | none; remove the key or send `null` |
| Collection read: `schema.fields[*].on_delete` | returned as stored | absent | none |
| `resend-verification` for a verified or an unverified address | "Email is already verified." / "Verification link has been sent." | the same message as for an unknown address | none |
| Secret key holding `records.read` and `records.update`: read of a record with a `read` grant (show, listing, include, search, realtime) | `404` / left out / no event | returned / delivered | scope the key without `records.update`, or use a `read` key |
| Dashboard `POST /forgot-password`, `/reset-password`, `/user/confirm-password`, 7th request within a minute | answered | `429` | none |
| Record `data` or `included` map with all-numeric keys, over REST and on the Dashboard | renumbered into a list | object, as stored | none |
| Record update with numeric keys in `data` | appended and renumbered | replaced or added by key | none |

Error bodies keep their existing shapes and codes (`VALIDATION_ERROR`, `FORBIDDEN`,
`RATE_LIMIT`). A JSON request refused by a Dashboard password-route throttle gets the
`RATE_LIMIT` body; a browser form post gets the framework's 429 page.

## Settings

No new settings, and no default changes. `MOZIA_SEARCH_MAX_EXACT_TOTAL` (default 1000)
keeps its name and value; it now bounds how many readable records carrying `hidden_fields`
a search re-checks for a redacted caller (see
[Search](#search-pages-and-counts-cover-only-what-the-caller-may-read)), where in 1.1.1 it
bounded how many raw matches were counted exactly.

## Operator actions

1. **Back up, deploy, restart workers**, following
   [UPGRADES.md](UPGRADES.md#upgrading-to-112). No migration is added: `migrate` reports
   nothing to run. If you cache configuration or routes, run `php artisan config:cache` and
   `php artisan route:cache` again after deploying; a route cache built from 1.1.1 lacks
   the new search middleware and the Dashboard password-route throttles. No other cache
   action is needed.
2. **Upgrading from 1.1.0 or earlier:** run the legacy ACL audit first (above).
3. **If you followed the 1.1.1 bulk remediation:** you did not need `cache:clear`. If you ran
   it, there is nothing to undo: it dropped live realtime subscriptions, so clients must
   subscribe again, and it reset rate-limit counters.
4. **Review your server keys.** `rest_api_key`, `write` and `admin` keys (any secret key
   holding `records.read` and `records.update`) now read every record of their app. Check
   where they are stored, and replace a key that must not read user data with one scoped
   without `records.update`, or with a `read` key.
5. **Remove `on_delete` from schemas your scripts or tools send.** They now get `422`.
6. **Several operators behind one address** share the 6-a-minute budget for forgot and
   reset password.

## SDK notes

Applies to `@mozia/js` 0.3.0, `@mozia/react-native` 0.2.0, and the Flutter, iOS and
Android SDKs 1.0.0. This release needs no SDK change. Each change reaches a client as a
status code or body shape that already exists in 1.1.1; they were not re-verified against
each SDK for this release:

- Search: `429 RATE_LIMIT` with `Retry-After` and `X-RateLimit-*` headers, as on the
  records routes; `403 FORBIDDEN` instead of `401` for a key of another app; full pages
  and an exact `meta.total` where it used to be omitted; `%` and `_` match literally, so a
  client that relied on them as wildcards gets fewer hits.
- `resend-verification`: still `200` with `success: true`; only `message` changes. A
  client that showed "Email is already verified." now shows the generic text.
- Records: a `data` or `included` map with all-numeric keys now arrives as a JSON object,
  as realtime already delivered it. A client that read the renumbered list by position
  must read by key.
- Collections: `schema.fields[*].on_delete` is absent from responses, and sending a
  non-null value gets `422 VALIDATION_ERROR` with `errors["schema.fields.N.on_delete"]`.
- Server-side code using a `rest_api_key`, `write` or `admin` key sees more records in
  reads, listings, includes, search and realtime.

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
  `DELETE /api/cli/token`, the plugin routes `GET /apps/{app}/analytics/export`,
  `GET /apps/{app}/rate-limit/config` and, when payments are enabled,
  `/apps/{app}/payments/*`, and `GET /api/plugins`. Put edge rate limits in front of them.
- **Some keys do not read `read.public: true` over REST, but receive it over realtime.**
  Public keys, the `read` key and keys scoped without `records.update` read a record only
  when it has no `read` grant, so an explicitly public record is hidden from them over
  REST; their realtime subscriptions still deliver it. Apps whose clients read with only a
  public key must keep those records key-written.
- **Search leaves out records with hidden fields above a bound.** For a redacted caller,
  when more than `mozia.search.max_exact_total` readable records carry `hidden_fields`,
  those records are left out of that caller's search and `meta.total` is omitted.
- **`on_delete` can still appear** in the schema history and after a schema rollback; it
  is never enforced.
- **Sequential numeric keys become a list.** A `data` map whose keys are exactly `0`, `1`,
  `2`, … in order is stored as a list, and `{}` as `[]`, at any depth. Use other keys, or
  nest them under a named field.
- **An unknown app id is still distinguishable.** A request to an app id that does not exist
  answers `404 Application not found.` before credentials are checked (pre-existing).
