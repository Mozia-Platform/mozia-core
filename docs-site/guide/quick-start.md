# Quick Start

From a clean machine to your first authenticated API request.

You need **Docker** and **git**. PHP, Composer and Node run inside the build, so you do not
install them. Everything below is drawn from the repository's own getting-started guide,
which is executed verbatim by CI against PostgreSQL 16.

::: warning No published image or package
There is no Mozia image on Docker Hub or GHCR, and the SDKs are not on their registries.
`docker pull` will not work; the image is built from source below. See
[SDK status](/sdks/).
:::

## 1. Build the image

```bash
git clone https://github.com/Mozia-Platform/mozia-core.git mozia-core
cd mozia-core

docker build --file Dockerfile --tag mozia-core:local .
```

This compiles the PHP extensions, installs production dependencies and builds the
dashboard assets. It takes a few minutes.

## 2. Start PostgreSQL 16

PostgreSQL 16 is the certified engine — see [Compatibility](/guide/compatibility).

```bash
docker network create mozia-net

docker run -d --name mozia-pg --network mozia-net \
  -e POSTGRES_DB=mozia -e POSTGRES_USER=mozia -e POSTGRES_PASSWORD=change-me-postgres \
  postgres:16-alpine
```

Redis and S3-compatible storage are **optional**. A file cache and local disk work without
them; see [Deployment](/guide/deployment).

## 3. Run Mozia

```bash
docker run -d --name mozia-app --network mozia-net -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e APP_DEBUG=false \
  -e "APP_KEY=base64:$(openssl rand -base64 32)" \
  -e APP_URL=http://127.0.0.1:8080 \
  -e DB_CONNECTION=pgsql -e DB_HOST=mozia-pg -e DB_PORT=5432 \
  -e DB_DATABASE=mozia -e DB_USERNAME=mozia -e DB_PASSWORD=change-me-postgres \
  -e CACHE_STORE=file -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync \
  -e BROADCAST_CONNECTION=log -e FILESYSTEM_DISK=local \
  mozia-core:local
```

Keep `APP_KEY`. Losing it makes previously encrypted values unreadable.

## 4. Migrate and check

```bash
docker exec mozia-app php artisan migrate --force
docker exec mozia-app php artisan mozia:deployment-check
```

`deployment-check` reports each capability as `OK`, `DEGRADED` or `UNAVAILABLE`. With the
configuration above, `realtime` is reported `UNAVAILABLE` — expected, because
`BROADCAST_CONNECTION=log` has no transport. See [Realtime](/guide/realtime).

Confirm the app answers:

```bash
curl -i http://127.0.0.1:8080/up
```

## 5. Open the dashboard

Visit **http://127.0.0.1:8080** and register the first account. That account administers
the platform; it is **not** an app user.

![The Mozia dashboard after signing in, showing the platform navigation and the apps section](/images/dashboard-home.png)

## 6. Create an app, a key and a collection

Do this in the dashboard: create an app, then a collection with the fields you need, then
generate an API key.

An app's overview collects everything it owns — collections, files, app users, keys:

![App overview for a demo app, with cards for Collections, Files, Realtime, App Users and Settings](/images/app-overview.png)

Collections live under the app you created:

![Collections list for the demo app showing a single notes collection](/images/collections-list.png)

A collection is a named schema. Each field has a name, a type and whether it is required:

![Collection schema view listing the title, body, done and priority fields with their types](/images/collection-schema.png)

::: tip A key's value is shown once
Creating an app also creates keys, but `GET /api/apps/{app}/keys` returns **metadata
only** — the secret is never in that list. Generate a key and copy `raw_key` immediately:

```json
{ "raw_key": "...", "warning": "Store this key securely. It will not be shown again." }
```

Use a **public** key type (`client_key`, `javascript_key`, `dotnet_key`) in client apps.
Never ship `rest_api_key`, `master_key`, `webhook_key` or `file_key` in a binary — they
carry write access to every record.
:::

## 7. Your first authenticated request

Replace `APP_ID` and `KEY`:

```bash
curl -s http://127.0.0.1:8080/api/apps/APP_ID/collections \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Accept: application/json'
```

A successful response is shaped like this:

```json
{
  "success": true,
  "data": [ { "id": 1, "name": "notes" } ],
  "meta": { "total": 1, "limit": 20, "skip": 0 }
}
```

## 8. Write and read a record

Record writes need an **app-user session**, not a public key alone. Sign a user up, then
use the returned token:

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/auth/signup \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Ada Lovelace","email":"ada@example.com",
       "password":"Password123!","password_confirmation":"Password123!"}'
```

The field is **`name`**, not `username`, and the confirmation is sent as
`password_confirmation`. The response carries `data.session_token`.

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/collections/COLLECTION_ID/records \
  -H "X-Mozia-App-Key: KEY" \
  -H "X-Mozia-Session-Token: SESSION_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"data":{"title":"Hello"}}'
```

Records you write show up in the dashboard immediately. `Restricted` in the ACL column
means the record is owner-scoped — only its creator can read it back:

![Records table listing three note records with their fields and a Restricted ACL badge on each](/images/records-table.png)

::: warning A new collection is closed
If this returns `404`, that is the default: a new collection grants nothing to app users
or to public keys. Grant access on the collection first — see
[Core concepts](/guide/concepts#acl-and-roles). A `404` rather than `403` is deliberate,
so a collection's existence is not revealed to someone who cannot read it.
:::

## Next: pick your framework

| | |
|---|---|
| [JavaScript / Node](/frameworks/javascript) | a runnable script, start to finish |
| [React](/frameworks/react) | Vite, session, cleanup on unmount |
| [Next.js](/frameworks/nextjs) | Server Components, and the Suspense boundary you need |
| [Vue](/frameworks/vue) | Vue 3 with `<script setup>` |
| [React Native](/sdks/react-native) · [Flutter](/sdks/flutter) · [iOS](/sdks/ios) · [Android](/sdks/android) | native SDKs, and what still blocks each one |

Or keep reading:

- [Core concepts](/guide/concepts) — apps, collections, records, app users, keys
- [Data](/guide/data) — filtering, JSON queries, pagination
- [API reference](/api/) — the endpoints that exist
- [Troubleshooting](/guide/troubleshooting) — when the list comes back empty
