# Quick Start

From a clean machine to an authenticated API request, an access-controlled record, an
uploaded file and a deployment check.

You need **Docker**, **git**, `curl` and `python3`. PHP, Composer and Node run inside the
image build, so you do not install them.

::: info Core 1.1.0
This walkthrough describes **Mozia Core 1.1.0**. There is no published image:
`docker pull` will not work; the image is built from source below. `@mozia/js` and
`@mozia/react-native` are on npm at the documented versions; the CLI on npm is the older
0.1.0 (0.2.0 is pending); Flutter, iOS and Android are not published. See
[SDK status](/sdks/) and [Supported features](/guide/features).
:::

The steps follow the repository's `docs/GETTING_STARTED.md`. Its §8–§15 (deployment check
to file upload) were executed in the Core 1.0.0 qualification, on **PostgreSQL 16**
with PHP 8.2 and 8.4, on an install without Docker; the Docker steps and the JavaScript
client were not — see [Compatibility](/guide/compatibility).

## 1. Build the image

```bash
git clone --branch v1.1.0 https://github.com/Mozia-Platform/mozia-core.git mozia-core
cd mozia-core

docker build --file Dockerfile --tag mozia-core:local .
```

This compiles the PHP extensions, installs production dependencies and builds the
dashboard assets. It takes a few minutes. The image runs PHP 8.3 with nginx and php-fpm,
one queue worker per queue (`default`, `realtime`) and the scheduler.

## 2. Start PostgreSQL 16

PostgreSQL 16 is the engine Core 1.0 targets and the one Core 1.0.0 was qualified on.

```bash
docker network create mozia-net

docker run -d --name mozia-pg --network mozia-net \
  -e POSTGRES_DB=mozia -e POSTGRES_USER=mozia -e POSTGRES_PASSWORD=change-me-postgres \
  postgres:16-alpine

# Wait for PostgreSQL to accept connections.
for _ in $(seq 1 40); do
  docker exec mozia-pg pg_isready -U mozia -d mozia >/dev/null 2>&1 && break
  sleep 2
done
```

A new PostgreSQL container needs a few seconds to initialise. The loop waits for it, so
the migration in step 4 does not fail with `Connection refused`.

Redis and S3-compatible storage are **optional**. A file cache and local disk work without
them; see [Deployment](/guide/deployment).

## 3. Generate an APP_KEY and keep it

```bash
export APP_KEY="base64:$(openssl rand -base64 32)"
```

Store this value in your secrets backup **now**, separately from database backups. It
encrypts plugin secrets, two-factor secrets and sessions. A restore needs the original
key, and nothing recovers that data without it. See [Backup and restore](/guide/backup-restore).

## 4. Run Mozia and migrate

```bash
docker run -d --name mozia-app --network mozia-net -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e APP_DEBUG=false \
  -e "APP_KEY=${APP_KEY}" \
  -e APP_URL=http://127.0.0.1:8080 \
  -e DB_CONNECTION=pgsql -e DB_HOST=mozia-pg -e DB_PORT=5432 \
  -e DB_DATABASE=mozia -e DB_USERNAME=mozia -e DB_PASSWORD=change-me-postgres \
  -e CACHE_STORE=file -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync \
  -e BROADCAST_CONNECTION=log -e FILESYSTEM_DISK=local \
  mozia-core:local

docker exec -u www-data mozia-app php artisan migrate --force
```

Run `artisan` as `www-data`, the user the app runs as, so the files it writes stay writable by
the app.

`QUEUE_CONNECTION=sync` runs jobs inline, so this walkthrough needs no worker. Do **not**
run `db:seed` expecting a login: outside `local` and `testing` the seeder creates nothing,
and there is no default account.

## 5. Create the first administrator

Public dashboard registration is **off** on a new installation — `/register` answers
`404`. The first account is created once, from the server's shell, and is the platform
administrator.

```bash
export ADMIN_EMAIL="you@your-domain.com"          # a real address you control
export ADMIN_PASSWORD="Choose-A-Long-One-$(openssl rand -hex 6)!"

printf '%s\n' "$ADMIN_PASSWORD" | docker exec -i -u www-data mozia-app php artisan mozia:bootstrap-admin \
  --name="Your Name" --email="$ADMIN_EMAIL" --password-stdin
```

- The password is piped in, never passed as an argument, so it stays out of shell history
  and the process list. Production requires at least 12 characters with mixed case, a
  number and a symbol, and refuses known-breached passwords.
- Sample addresses (`example.com`, `.test`, `.localhost`, …) are refused outside `local`
  and `testing`.
- The command runs **once**. When a platform administrator exists it refuses and changes
  nothing.

## 6. Sign in and create an app

Sign in at **http://127.0.0.1:8080/login**. This account administers the platform; it is
**not** an app user.

![The Mozia dashboard right after the first sign-in: a welcome heading, an empty Your apps section that prompts you to create your first app, and Create app buttons](/images/dashboard-home.png)

Create an app. Under **Keys**, tick **Also create a server key (secret, for your backend
only)**: step 8 uses it. The **App created** screen then shows two keys, each **once**:

- **Default client key** (`client_key`): public, for browsers and mobile apps. Every new
  app gets exactly one.
- **Server key** (`rest_api_key`): secret, for your backend only. Created only when you
  ask for it.

Copy each value, then choose **I've stored this key**. **Open App** shows the app's
overview, which collects everything it owns — collections, files, app users, keys:

![Overview of a new app, Demo App, with no collections yet: cards for Overview, Collections, Files, Monitoring, Realtime, App users, Query playground, Analytics and Settings, and a REST quick-start snippet](/images/app-overview.png)

Note the app's numeric id from the URL (`/apps/APP_ID`):

```bash
export API="http://127.0.0.1:8080/api/apps/APP_ID"
export CLIENT_KEY="..."   # Default client key: public by design, safe in a client
export REST_KEY="..."     # Server key (rest_api_key): server-side only
```

## 7. Keep the keys

Mozia stores only a hash of each key, so a value is shown once and **cannot be retrieved
later**. There is no reveal button and no API that returns it again. **Settings → Security
& Keys** lists every key by name, with a fingerprint such as `mz_client_…4f2a`, never the
value.

- **Lost a value?** Choose **Rotate** on that key. The new value is shown once, and the old
  one stops working.
- **Need another key?** Choose **Generate New Key**, pick a type and give it a name
  (`iOS app`, `Production server`). Its value is shown once, in the same way.
- **Forgot to tick the server key?** Generate a `rest_api_key` there.
- The [CLI](/sdks/cli#app-keys) and the [API](/api/apps#create) give the same one-time
  values: `mozia apps create` prints them, and `POST /api/apps` returns them in
  `data.initial_keys`.

Only the app owner and members whose role has **`keys.manage`** (the Admin role) can see or
manage keys. See [Keys](/api/keys).

::: danger Never ship a secret key
`rest_api_key`, `master_key`, `webhook_key` and `file_key` are **server-side only**.
Anything shipped in a browser bundle or a mobile binary can be read out of it, and these
types carry write access to every record. See [Keys](/api/keys).
:::

## 8. Create a collection and a record

Server-side, with the secret key:

```bash
export COLLECTION_ID=$(curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/collections" \
  -d '{"name":"posts","schema":{"fields":[
        {"name":"title","type":"string","required":true},
        {"name":"views","type":"number"},
        {"name":"published","type":"boolean"}]}}' \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("id") or d.get("id"))')

curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/collections/${COLLECTION_ID}/records" \
  -d '{"data":{"title":"Hello Mozia","views":1,"published":true}}'
```

A collection is a named schema; each field has a name, a type and whether it is required:

![Schema of the posts collection: title (string, required), views (number) and published (boolean)](/images/collection-schema.png)

## 9. Create an app user

App users are your application's own users, separate from dashboard accounts. They sign up
through a **public** key. The field is **`name`** (not `username`), and
`password_confirmation` must match `password`:

```bash
export USER_EMAIL="ada@your-domain.com"
export USER_PASSWORD="EndUser!$(openssl rand -hex 4)"

curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/auth/signup" \
  -d "{\"name\":\"Ada Lovelace\",\"email\":\"${USER_EMAIL}\",\"password\":\"${USER_PASSWORD}\",\"password_confirmation\":\"${USER_PASSWORD}\"}"

export SESSION_TOKEN=$(curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/auth/login" \
  -d "{\"email\":\"${USER_EMAIL}\",\"password\":\"${USER_PASSWORD}\"}" \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("session_token") or "")')
```

## 10. Test the access rules

Every collection starts **closed**. Until you grant something, an app user and a public
key both get `404` on its records — not `403`, so a closed collection does not reveal that
it exists. Your server-side secret key is unaffected.

```bash
curl -s -o /dev/null -w '%{http_code}\n' \
  -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' "${API}/collections/${COLLECTION_ID}/records"
# 404
```

Grant the narrowest set that works — here, app users may read and create, but not update
or delete:

```bash
curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X PUT "${API}/collections/${COLLECTION_ID}" \
  -d '{"app_user_permissions":{"read":true,"create":true}}' -o /dev/null

curl -s -o /dev/null -w '%{http_code}\n' \
  -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' "${API}/collections/${COLLECTION_ID}/records"
# 200

curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/collections/${COLLECTION_ID}/records" -d '{"data":{"title":"Mine"}}'
```

A record an app user creates without an explicit `acl` is **owner-scoped**: only its
creator reads it back. `Restricted` in the dashboard's ACL column means exactly that:

![Records table for the posts collection: the app user's record Mine marked Restricted, and the server-created record Hello Mozia marked Public](/images/quickstart-records.png)

`Accept: application/json` is not optional: without it a validation failure comes back as
a redirect instead of a `422` with the reason. Public keys can be granted **read** only;
asking for write access is refused with `422`. See [Core concepts](/guide/concepts#acl-and-roles).

## 11. Upload a file

```bash
head -c 2048 /dev/urandom > /tmp/mozia-example.bin

curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' -X POST "${API}/files" -F "file=@/tmp/mozia-example.bin"
```

The supported limit is **50 MiB per file**. An unauthenticated request for a file answers
`401`. See [Files](/guide/files).

## 12. Check the deployment

```bash
docker exec -u www-data mozia-app php artisan mozia:deployment-check
```

It reports each capability as `OK`, `DEGRADED` or `UNAVAILABLE`, with a severity, and
exits non-zero on a **critical** finding — for example `APP_DEBUG=true` in production, a
missing `APP_KEY`, or PostgreSQL older than 16. With the configuration above, expect
`queue` `DEGRADED` (jobs run inline) and `realtime` `UNAVAILABLE` (no transport); both are
supported modes. See [Deployment](/guide/deployment).

## Next

| | |
|---|---|
| [JavaScript / Node](/frameworks/javascript) | a runnable script, start to finish |
| [React](/frameworks/react) | Vite, session, cleanup on unmount |
| [Next.js](/frameworks/nextjs) | Server Components, and the Suspense boundary you need |
| [Vue](/frameworks/vue) | Vue 3 with `<script setup>` |
| [React Native](/sdks/react-native) · [Flutter](/sdks/flutter) · [iOS](/sdks/ios) · [Android](/sdks/android) | native SDKs, and what still blocks each one |

Or keep reading:

- [Core concepts](/guide/concepts) — apps, collections, records, app users, keys
- [Data](/guide/data) — filtering, pagination, cursors, regex limits
- [Supported features](/guide/features) and [Known limitations](/guide/limitations)
- [Backup and restore](/guide/backup-restore) · [Operations](/guide/operations) · [Security](/guide/security)
- [Troubleshooting](/guide/troubleshooting)
