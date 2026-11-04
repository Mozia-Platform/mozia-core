# Runbook: opening collections after the permissions migration

For an operator upgrading an existing Mozia deployment past FIX-02B / FIX-02B.1. It assumes
nothing about your app and grants nothing on your behalf.

**Budget:** 10 minutes of downtime-equivalent per app for a small app, plus however long your own
review of each collection takes. The review is the work; the commands are quick.

## What is about to happen

Two migrations add `app_user_permissions` and `public_key_permissions` to `collections`, both
nullable, **both left empty on every existing row**. Default-deny.

The moment they run:

- Signed-in end users (`X-Mozia-Session-Token`) get **404** on every record route.
- Public app keys (`javascript_key`, `client_key`, `dotnet_key`) get **404** on record reads, and
  server-only collections vanish from `GET /collections`.
- Realtime subscribes return **404**; existing subscriptions stop delivering.
- `/search` returns only what the caller may see — for an un-opted app, nothing.
- Your own backend, using `rest_api_key` or `master_key`, is **unaffected**. Nothing you run
  server-side changes.

**There is no permissive backfill and you should not write one.** Granting everything to restore
the old behaviour re-creates the defect: end users able to read and write your prices,
entitlements and audit tables.

## Before you start

1. Know which key type your clients ship. `mozia keys list --app <id>` — anything that is not
   `rest_api_key`/`master_key`/`webhook_key`/`file_key` is a public key and is now gated.
2. Know whether your app signs users in. An app that reads with a client key and never logs anyone
   in needs `public_key_permissions`, not `app_user_permissions`. Many apps need both, on
   different collections.
3. Have a dashboard login for the CLI (`mozia login`) or a server-side key for the REST call.

## Step 1 — inventory, before migrating

```bash
mozia collections list --app <id>
```

Before the migration the two permission columns do not exist yet, so they print `(hidden)` — that
is expected, not a fault. You are here for the collection names and ids.

Write down, for each collection, which of these it is:

| Kind | Example | What to grant |
|---|---|---|
| Private to each user | notes, orders, messages | `--app-user create,read,update,delete` |
| Readable by everyone | announcements, products | `--public-read`, plus app-user read if users also sign in |
| Append-only from clients | feedback, telemetry | `--app-user create,read` |
| Server-only | prices, entitlements, audit logs, feature flags | **nothing — leave it closed** |

If you are unsure about a collection, leave it closed. A 404 is a bug report; a published pricing
table is an incident.

## Step 2 — migrate

```bash
php artisan migrate
```

Both migrations are additive and reversible (`migrate:rollback` drops the columns). At this point
your clients are broken and your backend is not. That is expected.

## Step 3 — open what you decided to open

```bash
# see where a collection stands
mozia collections permissions --app 1 --collection 7

# signed-in users manage their own rows
mozia collections permissions --app 1 --collection 7 --app-user create,read,update,delete

# genuinely public reference data (prompts for confirmation)
mozia collections permissions --app 1 --collection 9 --public-read
```

Or, without the CLI, with any server-side key:

```bash
curl -X PUT "$MOZIA_URL/api/apps/$APP_ID/collections/$COLLECTION_ID" \
  -H "X-Mozia-App-Key: $MOZIA_REST_API_KEY" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"app_user_permissions":{"create":true,"read":true,"update":true,"delete":true}}'
```

`Accept: application/json` is not optional: without it a validation failure comes back as a 302
redirect to the dashboard instead of a 422 with the reason.

Grant the narrowest set that works. `read` alone for reference data; `create` + `read` for an
append-only log; all four only where users genuinely manage their own rows. Granting `read` does
not grant `create`, and granting app-user access does not grant public-key access.

Public keys cannot be granted write access at all. Asking for it returns 422 — it is refused, not
quietly dropped.

## Step 4 — verify, as each audience

```bash
# every collection and what it allows
mozia collections list --app <id>

# as a public key: should succeed only where you granted public read
curl -s -o /dev/null -w '%{http_code}\n' \
  "$MOZIA_URL/api/apps/$APP_ID/collections/$OPEN_ID/records" \
  -H "X-Mozia-App-Key: $PUBLIC_KEY"     # expect 200

curl -s -o /dev/null -w '%{http_code}\n' \
  "$MOZIA_URL/api/apps/$APP_ID/collections/$SERVER_ONLY_ID/records" \
  -H "X-Mozia-App-Key: $PUBLIC_KEY"     # expect 404
```

Then exercise the app itself as a signed-in user and as a signed-out one. The signed-out path is
the one that breaks silently if you forget `public_key_permissions`.

## Step 5 — closing something again

```bash
mozia collections permissions --app 1 --collection 9 --revoke-public
```

Reads stop immediately. **Live realtime clients are not told**: delivery stops, but the connection
stays up and its heartbeat keeps reporting healthy, so a subscribed client goes quiet rather than
receiving an error. If you need connected clients to notice, revoke their sessions or rotate the
key as well.

## If something is wrong

Rolling the migrations back restores the previous behaviour, including the defect — end users
reaching every collection. Prefer granting the missing permission over rolling back.

A client reporting "not found" for a collection that plainly exists is almost always a missing
grant. The 404 is deliberate: a 403 would confirm the collection exists to a caller who should not
learn that.

## Client-side follow-up

Older clients surface the denial as a thrown error, which is what you want. Two known exceptions,
fixed in the SDKs but only once you upgrade them:

- **React Native** — `useLiveQuery` used to swallow a failed subscription and return an empty list
  forever. Pass `onError`, or use `useLiveQueryState` to render the failure.
- **Flutter** — a denied subscription used to be retried forever, and one denial aborted the
  restoration of every other subscription after a reconnect.
