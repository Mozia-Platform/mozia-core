# Identifier disclosure (F6)

A caller who may not see a record must not be able to tell whether its id exists, and an
app user must not be able to tell whether another app user exists.

## Before

| Probe | Existing record the caller cannot read | Missing id |
|---|---|---|
| `PUT`/`PATCH` with an invalid body, app user who may not write | **422** (form request validated first) | 404 |
| `PUT`/`PATCH`/`DELETE`, public client key | **403** | 404 |
| Create or update with a relation to that record, app user | **201** | 422 "references missing records in X" |
| Create or update with a relation to an app user | 201 | 422 "references missing app users" |
| `GET`, `DELETE`, app user | 404 | 404 |

The relation answer also let an app user attach a record to a parent they cannot see
(F3, for parents isolated by read ACL).

## Now

**Writes authorize before they validate.** `StoreRecordRequest::authorize()` and
`UpdateRecordRequest::authorize()` ask `RecordWriteAuthorizer` (the decision
`RecordController` already made) before any rule runs. An app user who may not update
the record gets the same 404 as for a missing id, whatever the body; one who may not
create in a collection gets the same 404 as for a missing collection id. The decision is unchanged: callers who may write keep every 422, and
dashboard members keep their 403, now regardless of the body.

**Public-key writes get the same 403 for an existing record and a missing id.** The
status is unchanged: a public key (`javascript_key`, `client_key`, `dotnet_key`) holds no
`records.update` or `records.delete` capability (`AppKeyCapabilityRegistry`), so
`AuthenticateAppUser` refuses every `PUT`/`PATCH`/`DELETE` it sends with 403 `FORBIDDEN`,
"This API key only has read access.", as FIX-02 documents. That answer depends on the key
type, the route and the method, not on the record. What closes the oracle is the order:
with #31 (F5 M1) authentication runs before route-model binding, so a missing id never
reaches the binding 404 and gets the same 403, the same body and the same
`X-RateLimit-Limit` as an existing record, readable or not. Without #31 a missing id is
still a binding 404. The read-only secret key (`read`) takes the same path. Keys that may
write and dashboard users are unchanged. Creates follow the same rule: no public key holds
`records.create`, so with #31 a create in an existing collection and one in a missing
collection id both get that 403, whatever the body.

**A relation target the app user cannot read answers as missing.** For app-user
principals, `RelationAccessGuard` runs before the record service. "Cannot read" means
what `GET /records/{id}` would answer: the target collection's app-user `read` gate,
then the record's read ACL. The guard swaps those ids for one that cannot exist and asks
the schema validator about that payload, so the response is the one a deleted target
gets, byte for byte: 422 `VALIDATION_ERROR`, key `data.<field>`, message
`The <field> relation references missing records in <target>.`, other fields' errors
included, in the same order. This applies to create, `PUT` and `PATCH`, `mode: one` and
`mode: many`, numeric-string ids, repeated ids, and a list that mixes readable, unreadable
and missing ids. Soft-deleted records, records of another app and records of another
collection were already "missing" to the validator and still are, for every principal.

The two paths also cost the same: an unreadable target and a missing one each take one
target-collection lookup and one record fetch in the guard, then one validator pass. That
is equal work, not a constant-time guarantee.

This is the default since 1.1.1. It is global: there is no per-field or per-collection
switch, and no allow-list. Per-relation policies (for example a `relation_requires_read`
flag on a field) are Core 1.2.0 work, decided in ADR 0001.

Not affected:

- keys and dashboard users: they reference any existing record or app user, as before
- values the validator refuses on type or shape: same type error as before
- relations an update does not send: a stored relation is not re-checked
- `?include=`: it already resolved only what the caller may read, and still does

## What changes for an app

An app user can no longer point a relation at a record they cannot read. A target in a
collection app users may read, with no read ACL on the record (the usual shape of a
catalog such as `products` or `categories`), is readable and keeps working. This hits
three designs:

- the target collection is not readable by app users (`app_user_permissions.read` is not
  `true`), for example `orders.product → products` where products are read through a
  public key or by your own backend
- the target collection lets app users `create` but not `read` (a write-only inbox), and
  a later record relates to an entry the same user created there
- a collaborator re-sends a whole record that holds a relation to a record only the owner
  can read. A partial `PATCH` that leaves the field out is fine

Fix it by granting app users read on the target, or by leaving the relation out of the
write.

### Compatibility override (reopens the vulnerability)

```
MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false
```

(`config('mozia.records.relation_require_readable')`). Only `false`, `0`, `off` or `no`,
in any case, turns it off. Unset, empty, `true` or anything else leaves it on, so a typo
fails safe. Run `php artisan config:clear` (or re-cache) after changing it.

**Turning it off reopens both problems this section closes, for every app on the
server:** any app user can again tell an existing record they cannot read from a missing
one (the identifier oracle), and can again attach a record to a parent they cannot read
(F3). It is a temporary bridge for a deployment whose clients must reference records they
cannot read, not a setting to leave on. Prefer granting `read` on the target collection,
or writing the relation from a server key. Core does not log or display the override
today; check the value as part of a release review.

SDKs see an ordinary 422 field error on `data.<field>`, which `@mozia/js` already
surfaces.

## Relations to app users (R4, 1.1.2)

There is no "readable app user", so before 1.1.2 the existence check stayed: 201 for an
existing app-user id, 422 "references missing app users" for a missing one
(`SEC-ORACLE-03`), and `?include=` on that relation returned the user's display name and
signup time. Any app user could list the app's users by name.

**Who an app user may name.** For an app-user principal, a relation to `app_users` may
name, without an existence check:

- the caller;
- app users the record's own ACL grants, under `read.app_users` or `write.app_users`. The
  ACL that counts is the one the record will carry after the write: the one sent, or on an
  update that sends none, the stored one. ACL grants never had an existence check, so a
  relation to a grantee reveals nothing the ACL does not;
- on an update, ids already stored in the record's `app_users` relation fields, when the
  caller may read the record. Re-sending a whole record keeps working.

Any other id is refused as missing, whether it exists or not, in the F6 way: the guard
swaps it for an id that cannot exist and asks the validator, so the answer is byte for
byte what a missing app user gets: 422 `VALIDATION_ERROR`, key `data.<field>`, message
`The <field> relation references missing app users.`, other fields' errors included. The
decision is a list lookup with no query, and the refusal runs the same validator query for
an existing and a missing id. Nothing an app user sends makes the answer depend on whether
another app user exists.

The cost: a relation to an ACL grantee who does not exist is stored, exactly as the ACL
grant is. `?include=` returns the id only (below), as for any other user.

Keys and dashboard users keep the existence check: 201 for an existing app user, 422 for a
missing one. They may read the roster anyway.

**`?include=` on a relation to `app_users`.** App users and public client keys get, for
every app user other than an app user's own entry, only
`{id, app_id, data: {}, created_at: null, updated_at: null}`, whether that id exists or not.
The id is the one the record already holds, and the others are not even looked up. An app
user resolving a relation to themselves gets their name and timestamps, as before. Secret
and master keys and dashboard members are unchanged (name; email for keys and for members
with `app_users.read`).

What changes for an app: a client that showed another user's display name from
`?include=` now gets the id only. No Mozia SDK exposes `include`. Publish names the way the
examples do: a `profiles` collection in which each user writes their own entry.

**File uploads.** An app user's upload ACL ids (`users` and `app_users`, `read` and
`write`) are no longer checked for existence. Ids that are not users of the app are left
out of the stored ACL, so the response is the same `201` and no grant waits for a future
user to take the id. The file response never carries the ACL. Keys and dashboard members
keep the 422.

**Switching it off.** `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false` also restores the
pre-1.1.2 relation rule for `app_users` (existence check for every principal), and with it
the oracle. The `?include=` and file-upload changes do not depend on it.

## Email addresses

- **`resend-verification`, fixed in 1.1.2.** It used to answer an unknown, a verified and
  an unverified address with three different messages. It now gives every address the
  same `200` body, "If an unverified account with that email exists, a verification link
  has been sent.", and still sends a link only to an unverified account. The response can
  take longer for an unverified account, because the link is mailed during the request.
- **Login** answers every failure with "The provided credentials are incorrect." Since
  1.1.2 an unknown address is also checked against a stand-in password hash, so it is no
  longer answered faster than a known one.
- **Forgot-password, reset-password, verify-email** answer an unknown address like a
  known one.
- **Still open: signup.** "This email is already registered for this app." (422) tells
  whether an address has an account. A uniform answer means either a `201` without a
  session for an existing address or verify-first signup; both break the contract that
  signup returns a usable session (FIX-02C). It is limited by the `app-signup` limiter:
  10 per minute per client IP, and 5 per minute per client IP and app.

## Tests

`tests/Feature/Security/F6AuthorizeBeforeValidationTest.php` and
`tests/Feature/Security/F6RelationTargetReadabilityTest.php`. The examples harness cases
`SEC-ORACLE-01` and `SEC-ORACLE-02` now pass. `SEC-INJECT-01` (F3) passes too, for
conversations the outsider cannot read: the create is refused with 422 on
`data.conversation_id`. `SEC-ORACLE-04` still passes.

R4: `tests/Feature/Security/AppUserIdentityPrivacyTest.php`. `SEC-ORACLE-03` (a relation
to an existing app user the caller does not name in the ACL, against a missing one) is
expected to pass: both get the same 422 on `data.user_ref`.

The public-key test ("a key without write capability gets the same 403 for an existing
record and a missing id") needs #31: on a tree where binding still runs before
authentication, its missing-id request gets 404 and the test fails, as it should.
