# Developer responsibilities and trusted backends

What Mozia Core 1.1.2 enforces for you, what stays your application's job, and one way to
enforce a policy Core does not express itself: a backend you run that is the only writer of
a collection.

> **Status.** The trusted-writer pattern below is a **design recommendation** derived from
> Core 1.1.2's code. It is **not production-proven**: neither Core's test suite nor the
> Mozia examples exercise it end to end. Test it against your own policy before relying on
> it.

## What Core enforces

- **Who the caller is.** An app user is identified only by their session token
  (`X-Mozia-Session-Token`); no header or body field can name another user. A request has
  exactly one principal.
- **Collection gates.** A collection is closed to app users and to public keys until its
  `app_user_permissions` / `public_key_permissions` grant an action
  ([COLLECTION_APP_USER_PERMISSIONS.md](COLLECTION_APP_USER_PERMISSIONS.md)).
- **Record ACLs.** `read` / `write` grants per app-user id, `read.public`, and the
  creator's own access, on every read surface: show, list, query, search, `?include=` and
  realtime delivery. Decisions are not cached, so a changed ACL applies from the next
  request.
- **Field privacy.** `field_access.hidden_fields` and `readonly_fields`
  ([operations/FIELD_CONFIDENTIALITY.md](operations/FIELD_CONFIDENTIALITY.md)).
- **Relation readability** for app users: a relation to a record the user cannot read is
  refused like a missing one (`MOZIA_RECORDS_RELATION_REQUIRE_READABLE`, on by default).
- **Rate limits** per principal and per app ([operations/RATE_LIMITS.md](operations/RATE_LIMITS.md)).

## What you own

- **Memberships and groups**: who belongs to a team, project, conversation or
  organisation. App users have no roles or groups in Core.
- **Workflows and app policy**: who may post where, moderation, approvals, orders, stock,
  pricing, anything that depends on more than one record.
- **Server-assigned values**: an author, a status, a total. Core stamps only `created_by`,
  `created_at` and `updated_at`, and shows `created_by` only to the creator and to keys.
- **Configuration**: schemas, collection permissions, which key goes where (only public
  keys in clients), and limits for your own backend.

There is no server-side code inside Core to do this for you: Cloud Code functions and
hooks are disabled, and there are no outbound webhooks
([operations/FEATURE_AVAILABILITY.md](operations/FEATURE_AVAILABILITY.md#known-limitations)).

## The trusted-writer pattern

**Idea:** clients read directly from Core; every write to a policy-bearing collection goes
through your backend, which checks the policy and writes with a server key.

1. **Configure the collection** so app users may only read it:
   `app_user_permissions: {"read": true}`, with no `create`, `update` or `delete`.
2. **Clients read** with the public key and the user's session token: show, list, query
   and realtime subscriptions work as usual, filtered by the record ACLs.
3. **Clients send intents to your backend**, with their session token.
4. **Your backend verifies the user** by calling `GET /api/apps/{app}/auth/me` with that
   token in `X-Mozia-Session-Token`. Core answers with the user's `id` (and name and
   email), or an error if the session is not valid. Use that id, never one the client
   sends.
5. **Your backend applies the policy** against its own data (membership table, or a
   collection only your backend can read and write).
6. **Your backend writes with a server key**, setting:
   - the server-assigned fields in `data`, for example the author's id from step 4;
   - the ACL from its membership data, for example
     `{"read": {"app_users": [<member ids>]}, "write": {"app_users": []}}`.

   Because that ACL has a `read` grant, a non-master key cannot read the record it just
   wrote, so Core answers the write with a receipt (`id`, `app_id`, `collection_id`,
   `readable: false`, timestamps) instead of the record. Keep the id and what you sent.

Illustrative pseudocode only (not tested, not an SDK API):

```text
on request "post message" (sessionToken, conversationId, text):
    user = GET /api/apps/{app}/auth/me   [X-Mozia-Session-Token: sessionToken]
    if not ok: reject
    with lock(conversationId):                       # your backend serialises
        members = myDb.members(conversationId)
        if user.id not in members: reject
        POST /api/apps/{app}/collections/{messages}/records   [server key]
            data = { conversation_id, text, sender_id: user.id }
            acl  = { read: { app_users: members }, write: { app_users: [] } }
```

**Why clients cannot bypass it:** records your backend writes have `created_by = null`, so
no app user is their creator, the ACL alone decides who reads them, and only keys and the
Dashboard can change that ACL. A client holding the public key and its own session cannot
create, update or delete in a collection whose `app_user_permissions` grant only `read`, and
public keys never write.

## Limitations

Each limit below is a property of Core 1.1.2; plan for it.

- **The bypass protection holds only while the collection grants app users no `create`,
  `update` or `delete`.** If any of them is granted, clients can write directly, choose
  their own fields and ACLs, and the pattern no longer applies to their records.
- **Records a client created directly can never be revoked from their creator.** The
  creator always keeps read and write access to their own record; nobody, not even the
  master key, can remove it or change `created_by`. Only deleting the record ends it. The
  pattern works only for records your backend writes.
- **Concurrency is yours to serialise.** Core has no record version, `If-Match` or lock,
  and an ACL update replaces the whole ACL (last writer wins). Serialise membership changes
  and the writes that depend on them per group (for example per conversation), and compute
  each ACL from the membership as it is at write time.
- **A membership change rewrites every affected record.** ACLs are per record and there is
  no group grantee, so removing or adding a member means one update per affected record.
  These writes count against the key's rate limit (`MOZIA_RATE_LIMIT_SDK_REQUESTS`, 120 per
  minute per key by default, under the app ceiling of 6000): 10,000 records take about 83
  minutes with one key at the default. Until a record is rewritten, a removed member can
  still read it. A run that stops part-way leaves mixed ACLs, so make the rewrite
  idempotent ("set the ACL to what the current membership says") and resumable.
- **Live subscriptions see one `record.removed` per rewritten record**, if they were
  matching it. Delivery is at most once, so a client can miss it and keep showing data it
  can no longer fetch; have clients re-query after reconnecting and when told their
  membership changed. Enforcement does not depend on delivery: REST, queries and future
  events refuse the removed member as soon as the record is rewritten.
- **Readers cannot see who wrote a record.** `created_by` is shown only to the record's
  creator and to keys, and a key write leaves it null anyway. Your backend must stamp the
  author into `data` from the identity `GET /auth/me` returned. Readers can trust that
  field only because no client can write the collection.
- **Scoped credentials.** A non-master key reads only records with no `read` grant, in
  1.1.2 as in 1.1.1 ([APP_KEYS.md](APP_KEYS.md)). The records this pattern writes carry a
  `read` grant, as does every record an app user creates, so a backend that must **read or
  list** them (for example to find every message of a conversation before rewriting its
  ACLs) needs the **master key**, or must keep its own index of record ids. The master key
  is scoped to the app but also manages its keys, roles, sessions, settings and billing,
  and its `scopes` are ignored: treat it as highly privileged, keep it on your server and
  use it only for the reads that need it. There is no least-privilege read credential in
  1.1.2. Only the app's owner, a member of the system Admin role, a super admin or the
  master key itself can create or rotate a master key; an `admin` key cannot.
- **The read rule does not contain a key that can write.** The `rest_api_key`, `write` and
  `admin` keys (unless scoped without `records.update` and `records.delete`) may update or
  delete any record of the app whatever its ACL, including records they get `404` for on
  `GET`, and may rewrite its ACL. A backend holding such a key can therefore reach every
  record of the app; protect it as you would the data itself. The write response does not
  add to that reach: since 1.1.2 a create or update of a record the key cannot `GET`
  afterwards (for example one written with `read.app_users`) answers with a receipt
  holding the id, `app_id`, `collection_id`, `readable: false` and the timestamps, and no
  `data`, `acl` or `created_by`. Keep what you wrote, or read the record with the master
  key.
- **Keys skip the relation readability check.** Your backend must itself validate any
  parent or related id it writes.
- **Your backend is in the write path.** Core cannot notify it of client writes (no hooks,
  no webhooks), and every write shares the backend key's rate-limit bucket unless you raise
  it or use several keys.
- **`GET /auth/me` has no SDK rate limit** in 1.1.2. Put an edge limit in front of Core.

## Related

- [APP_KEYS.md](APP_KEYS.md): key types and which records each reads.
- [COLLECTION_APP_USER_PERMISSIONS.md](COLLECTION_APP_USER_PERMISSIONS.md): collection gates.
- [operations/ACL_PRINCIPAL_SEPARATION.md](operations/ACL_PRINCIPAL_SEPARATION.md): record
  ACL grants and F4 defaults.
- [operations/FEATURE_AVAILABILITY.md](operations/FEATURE_AVAILABILITY.md#known-limitations):
  known limitations.
