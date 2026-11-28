# Identifier disclosure (F6)

A caller who may not see a record must not be able to tell whether its id exists. Two
paths let them, and a third still does.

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

**Writes authorize before they validate.** `UpdateRecordRequest::authorize()` asks
`RecordWriteAuthorizer` (the decision `RecordController` already made) before any rule
runs. An app user who may not update the record gets the same 404 as for a missing id,
whatever the body. The decision is unchanged: callers who may write keep every 422, and
dashboard members keep their 403, now regardless of the body.

**Public keys get 404 for writes to records they cannot read.** A public key never writes.
Refused a `PUT`/`PATCH`/`DELETE` on a record it could not `GET` either, it now gets the
404 a missing id gets. On a record it can read the 403 stays: it learns nothing it could
not learn from `GET`. Secret keys are server credentials and are unchanged.

**A relation target the app user cannot read answers as missing.** For app-user
principals, `RelationAccessGuard` runs before the record service. "Cannot read" means
what `GET /records/{id}` would answer: the target collection's app-user `read` gate,
then the record's read ACL. The guard swaps those ids for one that cannot exist and asks
the schema validator about that payload, so the response is the one a deleted target
gets, byte for byte: 422 `VALIDATION_ERROR`, key `data.<field>`, message
`The <field> relation references missing records in <target>.`, other fields' errors
included, in the same order. This applies to create, `PUT` and `PATCH`, `mode: one` and
`mode: many`.

Not affected:

- keys and dashboard users: they reference any existing record, as before
- values the validator refuses on type or shape: same type error as before
- relations an update does not send: a stored relation is not re-checked
- `?include=`: it already resolved only what the caller may read, and still does

## What changes for an app

An app user can no longer point a relation at a record they cannot read. This hits two
designs:

- the target collection is not readable by app users (`app_user_permissions.read` is not
  `true`), for example `orders.product → products` where products are read through a
  public key or a function
- a collaborator re-sends a whole record that holds a relation to a record only the owner
  can read. A partial `PATCH` that leaves the field out is fine

Fix it by granting app users read on the target, or by leaving the relation out of the
write. To restore the old contract, and the oracle with it:

```
MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false
```

(`config('mozia.records.relation_require_readable')`). Only `false`, `0`, `off` or `no`
turns it off. Unset, empty or anything else leaves it on.

SDKs see an ordinary 422 field error on `data.<field>`, which `@mozia/js` already
surfaces.

## Still open

**Creating a record.** `StoreRecordRequest` still validates before the collection gate is
asked, so an app user who may not create in a collection gets 422 for an invalid body
and 404 for a missing collection id. Closing it takes the same `authorize()` as the
update request. The same holds for public keys on create: 403 for an existing
collection, 404 for a missing one.

**Relations to app users.** There is no "readable app user", so the existence check
stays: 201 for an existing user id, 422 "references missing app users" for a missing one.
Any app user can probe app-user ids in their own app. They learn whether an id exists
(roughly, how many users the app has), and through `?include=` on that relation, the
user's display name. Contact details stay hidden (AUTH-04). The options:

1. **Keep it, and rely on F5** (per-principal SDK rate limits). Sequential ids make the
   count cheap to estimate anyway, so the existence bit is low value. The display-name
   read-out is the part that matters.
2. **Accept any positive id from app users** (no existence check for that principal).
   No oracle. The cost: dangling ids are stored, and `?include=` resolves them to
   `null`, which is already what a deleted user resolves to.
3. **Only allow "known" users**: the caller, and users named on records the caller can
   read (owner or ACL). It closes both the oracle and the name read-out. The cost: it
   refuses valid relations to users the app learned about some other way (invites,
   functions).

Recommendation: option 1 for 1.1.x, plus a separate decision on whether `?include=` should
name an app user to another app user who shares no readable record with them. Option 3,
if wanted, belongs with the parent-derived authorization work (ADR 0001, D7).

## Tests

`tests/Feature/Security/F6AuthorizeBeforeValidationTest.php` and
`tests/Feature/Security/F6RelationTargetReadabilityTest.php`. The examples harness cases
`SEC-ORACLE-01` and `SEC-ORACLE-02` now pass. `SEC-INJECT-01` (F3) passes too, for
conversations the outsider cannot read: the create is refused with 422 on
`data.conversation_id`. `SEC-ORACLE-03` (app users) is unchanged. `SEC-ORACLE-04` still
passes.
