# Collection permissions

**Applies from FIX-02B and FIX-02B.1.** Read this before upgrading an existing Mozia deployment:
it changes what your app's end users *and* its client keys can reach, and the change is
deliberate.

## What changed

A collection is **closed to your app's end users until you say otherwise**. Before FIX-02B, any
end user holding a valid session token could read and write records in *every* collection in the
app — including the ones you only ever meant your own backend to touch: prices, entitlements,
audit logs, feature flags. There was no way to express "this table is not for clients", because
collections had no permission model at all.

There are **two separate grants**, because they are two different audiences:

| Column | Who it opens the collection to |
|---|---|
| `app_user_permissions` | signed-in end users, via `X-Mozia-Session-Token` |
| `public_key_permissions` | anyone holding a public app key — effectively, the public |

Opting a collection in for signed-in users does **not** open it to anonymous client-key reads, and
vice versa. "Members can read their own orders" and "anyone who opens the app can read this" are
different statements, so they are different settings.

Collections now carry two permission maps:

```json
{
  "app_user_permissions":   { "create": true, "read": true, "update": false, "delete": false },
  "public_key_permissions": { "read": true }
}
```

Each action is granted independently, and only the boolean `true` grants it. A missing column, a
missing action, `null`, `"true"`, or `1` all deny. This is checked **before** the record ACL and
the field ACL — an ACL naming a user, or that user owning the record, does not open a collection
that was never opened.

**Secret** key and dashboard principals are unaffected. A `rest_api_key` or `master_key` reaches
every collection exactly as before, which is the point: these are your server's credentials.
Reaching a collection is not reading every record in it: a secret key other than the master key
still reads only records whose ACL has no `read` grant, which excludes every record an app user
creates ([APP_KEYS.md](APP_KEYS.md)).

**Public** key types — `javascript_key`, `client_key`, `dotnet_key` — are not. They ship inside a
browser bundle or an app binary, so anyone can extract one, and they are now gated the same way:
a public key reads a collection only where `public_key_permissions.read` is `true`. Writes are
unaffected, because no public key type has ever held a write capability; asking for one in
`public_key_permissions` is rejected with a 422 rather than silently ignored.

The permission map is not returned to callers that cannot change it: a public key reading
`GET /collections` no longer gets `app_user_permissions` back, so it cannot be used to enumerate
which collections are open and what they allow.

## There is no backfill, on purpose

Both migrations add a nullable column and leave every existing collection at `null`, which is
default-deny. **After upgrading, app users and public app keys both lose record access until you
grant it.** For a client-only app — one that reads with just its `javascript_key` and never signs
anyone in — this is the change you will notice first: lists come back empty or 404 until you set
`public_key_permissions`.

Backfilling a permissive default would have been the quiet option and the wrong one: it would
hand end users write access to every table in every existing app, which is the exact defect this
closes. The silent failure mode — a deployment that looks fine while exposing its pricing table —
is far worse than the loud one you get here.

## Upgrading an existing app

1. **List your collections** and decide, for each, whether end users should touch it at all.
   Most apps have a handful of client-facing collections and several server-only ones.
2. **Grant the narrowest set that works.** `read` alone for reference data; `create` + `read` for
   an append-only log; all four only where users genuinely manage their own rows.
3. **Leave everything else alone.** `null` is the correct, safe answer for a server-only
   collection — you do not need to write `false` everywhere.

Through the API, with a server-side key:

```bash
# Signed-in users manage their own rows here
curl -X PUT "$MOZIA_URL/api/apps/$APP_ID/collections/$COLLECTION_ID" \
  -H "X-Mozia-App-Key: $MOZIA_REST_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"app_user_permissions":{"create":true,"read":true,"update":true,"delete":true}}'

# ...and this one is genuinely public: anyone with the client key may read it
curl -X PUT "$MOZIA_URL/api/apps/$APP_ID/collections/$COLLECTION_ID" \
  -H "X-Mozia-App-Key: $MOZIA_REST_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"public_key_permissions":{"read":true}}'
```

Or when creating one:

```bash
curl -X POST "$MOZIA_URL/api/apps/$APP_ID/collections" \
  -H "X-Mozia-App-Key: $MOZIA_REST_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"name":"notes","app_user_permissions":{"create":true,"read":true,"update":true,"delete":true}}'
```

To close a collection again, set the map back to `null`.

Before setting `public_key_permissions.read`, ask the one question that matters: **would you be
comfortable with this collection's contents on a public web page?** That is what the grant means.
The record ACL still applies on top, so rows carrying a read ACL stay hidden — but a collection of
un-ACL'd rows becomes world-readable to anyone who extracts the key from your client.

## What a denied request looks like

**404, not 403.** A 403 would confirm that a collection or record exists, which is exactly what a
server-only collection should not confirm. A client that cannot reach a collection cannot tell
whether it is closed, empty, or absent.

The same reasoning applies where a 404 is not available. `GET /collections` omits collections you
cannot reach and pages over what remains, so there are no gaps to count. `/search` treats a
`collection_id` you cannot reach exactly as it treats one that does not exist — an empty result,
not a validation error.

This applies to all five record routes — list, show, create, update/patch, delete. Clients that
branch on 403 to mean "forbidden, retry as someone else" will see 404 instead.

## Three places that reached around the gate

All fixed, and all worth knowing about if you have built on them:

- **Search** (`GET /api/apps/{app}/search`) spans every collection in an app. It now applies the
  collection gate and the record ACL. It previously returned every matching record to anyone who
  could call it, including holders of a public app key — that was an ACL bypass independent of
  collections, and it is closed. `meta.total` now counts the records *you* may see rather than
  everything that matched. Since 1.1.2 the record ACL, and the fields hidden from you on each
  record, are applied in the query before counting and paging, so pages are full, positions
  depend only on records you may read and values you may see, and `meta.total` is always present
  and exact (see [FIELD_CONFIDENTIALITY](operations/FIELD_CONFIDENTIALITY.md)). The term is a
  literal, case-insensitive substring: `%` and `_` are ordinary characters, not wildcards.
- **Relation includes** (`?include=field`) skip a target collection the app user may not read, so
  a relation field pointing at a server-only collection no longer pulls its rows in.
- **Realtime** subscribes by collection *name*, not id, so it needed the gate most of all: an app
  user could name a server-only collection and receive its events without ever discovering an id.
  `realtime/subscribe` now answers the same 404 it gives for a collection that does not exist, and
  the broadcast job re-checks at emission — closing a collection stops delivery to subscriptions
  that are already open. Subscribing requires the `read` permission specifically; `create` alone
  does not make a collection subscribable.
- **Schema migration history** (`GET /collections/{id}/migrations`) returns every field name and
  type a collection has ever had. It takes the same `collections.read` capability as the rest, so
  it is gated the same way — otherwise the shape of a `prices` table stayed readable after `show`
  started hiding it.

**Revoking a grant does not notify live clients.** Delivery stops immediately, but an existing
subscription stays connected and its heartbeat keeps reporting `active`. The client simply stops
receiving events. If you need connected clients to notice, revoke their sessions or keys as well.

## Layering

Three independent checks, in order. Each can only narrow what the previous one allowed:

1. **Capability** — does this credential type hold `records.create` at all? Public keys never do.
2. **Collection** — may this audience take this action on this collection? Default-deny, and
   app-user sessions and public keys are judged against their own map.
3. **Record and field ACL** — may *this* caller touch *this* row, and which fields?

A secret key skips step 2: it is your server, and it reaches every collection. Step 3 still
applies to its reads: a non-master secret key reads only records with no `read` grant, while
the master key reads every record ([APP_KEYS.md](APP_KEYS.md)).

## Known gap: the CLI cannot opt a collection in yet

`mozia collections create` does not accept permissions and there is no
`mozia collections update`, so today the only way to grant them is the REST call above. If your
onboarding follows the CLI quick-start, you will reach a working record write only after making
that call by hand. Teaching the CLI these flags is tracked separately.
