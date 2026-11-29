# Getting started with Mozia Core 1.0.0

A first run of the open-source Core, from a clean machine to a working Dashboard, an app,
a collection, records, an app user and a JavaScript client.

Everything below is meant to run verbatim against a fresh PostgreSQL 16. **Only part of it
is exercised by CI, and not automatically:** the manual CircleCI release gate G6
(`scripts/qualification/g6-fresh-install.sh`) runs the `bash quickstart` blocks of §8–§15,
in order, on a production-shaped install without Docker, on PHP 8.2 and 8.4 — substituting
its own URL and `php artisan` for `docker exec mozia-app php artisan`. It passed in the
Core 1.0.0 qualification. The Docker steps (§2–§7) and the JavaScript client (§16) are not run by
any CI job. If an instruction here stops working, please report it.

Core runs **without** the private `mozia-cloud` package. Nothing in this guide installs
it, and the resulting deployment has no billing or quota enforcement.

---

## 1. Prerequisites

Only **Docker** and **git** are needed on your machine. PHP, Composer and Node are used
inside the build and do not have to be installed locally.

You also need, reachable from the container:

| Service | Version | Why |
| --- | --- | --- |
| PostgreSQL | **16** | The engine this guide uses. Since Core 1.2.0, MySQL 8.4 and MariaDB 10.11 and 11.4 are also supported, for fresh installations only, with no migration from PostgreSQL; see [DATABASE_ENGINES.md](operations/DATABASE_ENGINES.md). |
| Redis | 7 | Cache. Optional — a file cache works, more slowly. |
| S3-compatible object storage | any | Only if you set `FILESYSTEM_DISK=s3`. `local` needs nothing. |

> **There is no published Mozia image.** Nothing is available from Docker Hub or GHCR, so
> the image is built from source below. Do not expect `docker pull` to work.

## 2. Get the source and build the image

```bash quickstart
set -euo pipefail

git clone https://github.com/Mozia-Platform/mozia-core.git mozia-core
cd mozia-core

docker build --file Dockerfile --tag mozia-core:local .
```

The build compiles PHP extensions, installs production Composer dependencies and builds
the Dashboard's frontend assets. It takes a few minutes and needs no local toolchain.

## 3. Start PostgreSQL 16, Redis and object storage

```bash quickstart
docker network create mozia-net

docker run -d --name mozia-pg --network mozia-net \
  -e POSTGRES_DB=mozia -e POSTGRES_USER=mozia -e POSTGRES_PASSWORD=change-me-postgres \
  postgres:16-alpine

docker run -d --name mozia-redis --network mozia-net redis:7-alpine

# S3-compatible storage. ENDPOINT must name the host other containers use to reach it,
# or the server answers "InvalidURI: Could not parse the specified URI".
docker run -d --name mozia-s3 --network mozia-net -p 127.0.0.1:8099:8000 \
  -e S3BACKEND=mem -e REMOTE_MANAGEMENT_DISABLE=1 -e ENDPOINT=mozia-s3 \
  -e SCALITY_ACCESS_KEY_ID=mozia-storage-key \
  -e SCALITY_SECRET_ACCESS_KEY=change-me-storage-secret \
  zenko/cloudserver:latest-7.70.10

# Wait for PostgreSQL to accept connections.
for _ in $(seq 1 40); do
  docker exec mozia-pg pg_isready -U mozia -d mozia >/dev/null 2>&1 && break
  sleep 2
done
docker exec mozia-pg psql -U mozia -d mozia -tAc 'SHOW server_version'
```

## 4. Generate an APP_KEY and keep it

`APP_KEY` encrypts data at rest, including plugin configuration. **A database restored
under a different key cannot be decrypted** — it fails with
`DecryptException: The MAC is invalid`.

Generate it once, store it in your secret manager, and back it up **with** every database
backup. A database dump alone is not a complete backup.

```bash quickstart
export MOZIA_APP_KEY="base64:$(openssl rand -base64 32 | tr -d '\n')"
echo "APP_KEY generated. Store it securely; it is not printed again."
```

Never commit it, and never pass it on a shared command line in production — use a secret
manager or an env file with restrictive permissions.

## 5. Run Mozia

```bash quickstart
docker run -d --name mozia-app --network mozia-net -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e APP_DEBUG=false \
  -e "APP_KEY=${MOZIA_APP_KEY}" \
  -e APP_URL=http://127.0.0.1:8080 \
  -e DB_CONNECTION=pgsql -e DB_HOST=mozia-pg -e DB_PORT=5432 \
  -e DB_DATABASE=mozia -e DB_USERNAME=mozia -e DB_PASSWORD=change-me-postgres \
  -e CACHE_STORE=redis -e REDIS_HOST=mozia-redis -e REDIS_PORT=6379 -e REDIS_CLIENT=phpredis \
  -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync \
  -e BROADCAST_CONNECTION=log \
  -e FILESYSTEM_DISK=s3 \
  -e AWS_ACCESS_KEY_ID=mozia-storage-key \
  -e AWS_SECRET_ACCESS_KEY=change-me-storage-secret \
  -e AWS_DEFAULT_REGION=us-east-1 -e AWS_BUCKET=mozia \
  -e AWS_ENDPOINT=http://mozia-s3:8000 -e AWS_USE_PATH_STYLE_ENDPOINT=true \
  mozia-core:local

for _ in $(seq 1 40); do
  curl -fsS -o /dev/null http://127.0.0.1:8080/up && break
  sleep 3
done
curl -fsS -o /dev/null http://127.0.0.1:8080/up
echo "Mozia is serving on http://127.0.0.1:8080"
```

## 6. Run the migrations

```bash quickstart
docker exec mozia-app php artisan migrate --force
```

## 7. Provision the storage bucket

With `FILESYSTEM_DISK=s3` the bucket must exist before any upload.

`php artisan mozia:ensure-bucket` is a **development** convenience and deliberately
refuses when `APP_ENV=production`:

```
mozia:ensure-bucket does not run in production. Provision the bucket deliberately.
```

Create it with your storage provider's own tooling. Against the CloudServer started
above:

```bash quickstart
docker run --rm --network mozia-net \
  -e AWS_ACCESS_KEY_ID=mozia-storage-key \
  -e AWS_SECRET_ACCESS_KEY=change-me-storage-secret \
  -e AWS_DEFAULT_REGION=us-east-1 \
  amazon/aws-cli:2.17.0 \
  --endpoint-url http://mozia-s3:8000 s3api create-bucket --bucket mozia
```

With `FILESYSTEM_DISK=local` no bucket is needed and this step can be skipped.

## 8. Check what this deployment can actually do

```bash quickstart
docker exec mozia-app php artisan mozia:deployment-check
```

It reports each capability and **exits non-zero only when the deployment claims something
it cannot serve**. Expect, for the configuration above:

| State | Meaning |
| --- | --- |
| `OK` | Works. |
| `DEGRADED` | Works, with a caveat. `queue` is DEGRADED under `QUEUE_CONNECTION=sync`: jobs run inline inside the request, so writes are slower, but nothing is lost. |
| `UNAVAILABLE` | Not served, and refused rather than silently ignored. `realtime` is UNAVAILABLE here because `BROADCAST_CONNECTION=log` delivers to no client; `POST /realtime/subscribe` answers **503 `REALTIME_UNAVAILABLE`** with the reason. |
| `FAIL` | The deployment promised something it cannot do. Fix it before using it. |

`DEGRADED` and `UNAVAILABLE` are supported states, not errors.

**Realtime delivery needs a Pusher-protocol server.** To actually receive events, run
Reverb (or Soketi/Pusher), set `BROADCAST_CONNECTION=reverb` with
`REVERB_APP_KEY`/`REVERB_APP_SECRET`/host/port, and run a queue worker. Reverb's defaults
are permissive — bind it to loopback behind your TLS terminator and narrow
`REVERB_APP_ALLOWED_ORIGINS`. Until then, realtime is correctly reported as unavailable.

## 9. Create the first administrator and sign in

Public Dashboard registration is **off** on a new installation (`/register` answers 404),
so nobody who reaches the server can claim an account on it. The first account is created
once, from the server's shell, and is the platform administrator. See
[operations/INSTALL.md](operations/INSTALL.md) for what the command guarantees.

The password is piped in rather than passed as an argument, so it stays out of shell history
and the process list. Production applies the full password policy (12+ characters, mixed
case, a number and a symbol, and not a known-breached password).

```bash quickstart
export DEV_EMAIL="admin@mozia-quickstart.local"
export DEV_PASSWORD="Quickstart-$(openssl rand -hex 8)-A1!"

printf '%s\n' "$DEV_PASSWORD" | docker exec -i mozia-app php artisan mozia:bootstrap-admin \
  --name="Developer" --email="$DEV_EMAIL" --password-stdin
```

Sign in programmatically, keeping the session in a cookie jar for the next steps:

```bash quickstart
export JAR=$(mktemp)

# Read the current CSRF token out of the cookie jar. Call this before every
# state-changing request: signing in regenerates the session, and the token issued
# before that becomes invalid -- reusing it answers 419, not 422.
read_xsrf() {
  awk '/XSRF-TOKEN/{print $7}' "$JAR" | tail -1 \
    | python3 -c 'import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))'
}

curl -s -c "$JAR" -o /dev/null http://127.0.0.1:8080/login -H 'Accept: text/html'

curl -fsS -b "$JAR" -c "$JAR" -X POST http://127.0.0.1:8080/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H "X-XSRF-TOKEN: $(read_xsrf)" -H "Referer: http://127.0.0.1:8080/login" \
  -d "{\"email\":\"${DEV_EMAIL}\",\"password\":\"${DEV_PASSWORD}\"}" \
  -o /dev/null
echo "Signed in as the platform administrator."
```

The cookie jar in `$JAR` now carries an authenticated session into the next step. Signing
in regenerated the session — and therefore the CSRF token — which is why `read_xsrf` is
called fresh each time rather than captured once. In a browser, simply sign in at
**http://127.0.0.1:8080/login**.

## 10. Create an app

```bash quickstart
export APP_ID=$(curl -fsS -b "$JAR" -c "$JAR" -H "X-XSRF-TOKEN: $(read_xsrf)" -H "Referer: http://127.0.0.1:8080/apps" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST http://127.0.0.1:8080/api/apps \
  -d '{"name":"My First App","description":"Created from the getting-started guide"}' \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("id") or d.get("id"))')
echo "App id: ${APP_ID}"
export API="http://127.0.0.1:8080/api/apps/${APP_ID}"
```

## 11. Generate an API key you can actually use

> **A key's value is shown exactly once.** Since Core 1.1.0, creating an app issues one
> public key, the **Default client key**, and returns its value once in
> `data.initial_keys` (the Dashboard shows it on the **App created** screen). Add
> `"with_server_key": true` to also get a secret server key (`rest_api_key`). Core 1.0.0
> instead created a set of keys whose values it never returned.
>
> Mozia stores only a hash of each key it issues. `GET /api/apps/{app}/keys` returns
> **metadata only** — name, type, a fingerprint such as `mz_client_…4f2a`, status,
> timestamps — and no endpoint reveals a value later. Generating or rotating a key returns
> the new value once:
>
> ```json
> { "raw_key": "...", "warning": "Store this key securely. It will not be shown again." }
> ```
>
> The step below generates one server key and one public key, so it gives you usable
> values on either version. Copy them into your secret manager; there is no way to
> retrieve them later. If you lose one, rotate the key
> (`POST /api/apps/{app}/keys/{key}/regenerate`), which issues a new value and invalidates
> the old one.

### Which key type to use

| Key type | Secret? | Use it |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | In browsers and mobile apps. Public by design. |
| `rest_api_key`, `master_key`, `webhook_key`, `file_key` | **yes** | **Server-side only.** `webhook_key` authorizes nothing (Core has no outbound webhooks); `file_key` reaches files only. |

**Never ship a secret key in a browser bundle or a mobile binary.** Anything shipped to a
device can be read out of it, and `rest_api_key` and `master_key` can write every record
in the app; the master key also reads every record and manages the app's keys. What each
type may do: [APP_KEYS.md](APP_KEYS.md). Client applications authenticate with a public
key plus the end user's own session token.

```bash quickstart
mint_key() {
  curl -fsS -b "$JAR" -c "$JAR" -H "X-XSRF-TOKEN: $(read_xsrf)" -H "Referer: http://127.0.0.1:8080/apps" \
    -H 'Accept: application/json' -H 'Content-Type: application/json' \
    -X POST "${API}/keys" -d "{\"key_type\":\"$1\"}" \
    | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("raw_key") or d.get("raw_key") or "")'
}

export REST_KEY=$(mint_key rest_api_key)     # server-side only
export CLIENT_KEY=$(mint_key client_key)     # safe to ship to clients

test -n "$REST_KEY" && test -n "$CLIENT_KEY"
echo "Generated one server key and one public client key. Store both securely."
```

## 12. Create a collection and a record

```bash quickstart
export COLLECTION_ID=$(curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/collections" \
  -d '{"name":"posts","schema":{"fields":[{"name":"title","type":"string"},{"name":"views","type":"number"},{"name":"published","type":"boolean"}]}}' \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("id") or d.get("id"))')
echo "Collection id: ${COLLECTION_ID}"

curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/collections/${COLLECTION_ID}/records" \
  -d '{"data":{"title":"Hello Mozia","views":1,"published":true}}' -o /dev/null
echo "Record created."
```

Fields are declared as a list under `schema.fields`, each with a `name` and a `type`
(`string`, `text`, `number`, `integer`, `boolean`, `array`, `object`, `date` or
`relation`; add `"required": true` to make one mandatory). Records are validated against
them: `{"views":"many"}` is refused with 422. A `schema` without `fields` is accepted but
validates nothing.

## 13. Create an end user

App users are your application's own users, separate from Dashboard accounts. They sign up
through a **public** key.

`password_confirmation` is required and must match `password`:

```bash quickstart
export USER_EMAIL="enduser@example.test"
export USER_PASSWORD="EndUser!$(openssl rand -hex 4)"

curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/auth/signup" \
  -d "{\"name\":\"End User\",\"email\":\"${USER_EMAIL}\",\"password\":\"${USER_PASSWORD}\",\"password_confirmation\":\"${USER_PASSWORD}\"}" \
  -o /dev/null
echo "App user created."

export SESSION_TOKEN=$(curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/auth/login" \
  -d "{\"email\":\"${USER_EMAIL}\",\"password\":\"${USER_PASSWORD}\"}" \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("session_token") or d.get("session_token") or "")')
test -n "$SESSION_TOKEN"
echo "App user signed in."
```

## 14. Collections are closed until you open them

Every collection starts **default-deny**. Until you grant something:

- an app-user session gets **404** on every record route;
- a public key gets **404** as well;
- realtime subscriptions are refused;
- your own server-side `rest_api_key` and `master_key` are **unaffected**.

404 rather than 403 is deliberate: a closed collection does not reveal that it exists.

```bash quickstart
closed_for_user=$(curl -s -o /dev/null -w '%{http_code}' \
  -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' "${API}/collections/${COLLECTION_ID}/records")
test "$closed_for_user" = "404"
echo "Confirmed: a new collection is closed to app users (404)."
```

Grant the narrowest set that works. These two audiences are separate: granting app-user
access does not grant public-key access.

```bash quickstart
# App users may read and create. Not update, not delete.
curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X PUT "${API}/collections/${COLLECTION_ID}" \
  -d '{"app_user_permissions":{"read":true,"create":true}}' -o /dev/null

# Signed-out clients may read.
curl -fsS -H "X-Mozia-App-Key: ${REST_KEY}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X PUT "${API}/collections/${COLLECTION_ID}" \
  -d '{"public_key_permissions":{"read":true}}' -o /dev/null
echo "Grants applied."
```

`Accept: application/json` is not optional: without it a validation failure comes back as
a 302 redirect to the Dashboard instead of a 422 with the reason.

Public keys **cannot** be granted write access. Asking for it returns 422 — refused, not
silently dropped.

### What to expect

| Request | Response |
| --- | --- |
| App user reads a granted collection | `200` |
| App user creates in a granted collection | `201` |
| App user deletes, with only read+create granted | `403` or `404` |
| Any caller on a collection with no grant | `404` |
| Unauthenticated request for a file | `401` |
| Public key writing to a read-only collection | `403` |
| `POST /realtime/subscribe` with no realtime transport | `503` `REALTIME_UNAVAILABLE` |

```bash quickstart
granted=$(curl -s -o /dev/null -w '%{http_code}' \
  -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' "${API}/collections/${COLLECTION_ID}/records")
test "$granted" = "200"

realtime=$(curl -s -o /dev/null -w '%{http_code}' \
  -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST "${API}/realtime/subscribe" -d '{"collection":"posts"}')
test "$realtime" = "503"
echo "Confirmed: granted read is 200, and realtime is refused with 503."
```

## 15. Upload a file

```bash quickstart
head -c 2048 /dev/urandom > /tmp/mozia-example.bin
export FILE_ID=$(curl -fsS -H "X-Mozia-App-Key: ${CLIENT_KEY}" -H "X-Mozia-Session-Token: ${SESSION_TOKEN}" \
  -H 'Accept: application/json' -X POST "${API}/files" -F "file=@/tmp/mozia-example.bin" \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("data",{}).get("id") or d.get("id"))')
test -n "$FILE_ID"

anon=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "${API}/files/${FILE_ID}")
test "$anon" = "401"
echo "File uploaded, and an unauthenticated request for it is refused (401)."
```

## 16. Connect a JavaScript client

### What is actually published

| Package | On npm | Verified against this release |
| --- | --- | --- |
| `@mozia/js` | **0.3.0** (latest) | **0.3.0** |
| `@mozia/react-native` | **0.2.0** | verified against Core 1.0.0; not yet re-run against this release |
| `mozia-cli` | **0.1.0** (older; no `keys`, `collections permissions` or one-time key output) | **0.2.0**, which is *not* published yet; build it from source (see the CLI docs) |

`npm install @mozia/js` installs **0.3.0**, the version the examples below were checked against.

> **Publication status.** `mozia-cli` 0.1.0 on npm declares MIT in its metadata; the
> licence is Apache-2.0, and 0.2.0 will be published under it.
>
> **Client SDKs do not offer push or cloud functions, and Core does not serve them either.**
> Push sending answers `501 PUSH_UNAVAILABLE` even to a server key that holds `push.send`.
> Cloud Code is disabled: no key type may manage or invoke functions or hooks (keys get
> `403`), and Dashboard sessions get `503 CLOUD_CODE_DISABLED`. In `@mozia/js` 0.3.0 and
> `@mozia/react-native` 0.2.0, the client SDKs' `push` and `functions` methods fail locally with
> code `CLIENT_UNSUPPORTED`, without sending a request.
>
> SDK status and references: the [SDK pages](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/sdks/index.md)
> of the Mozia documentation.

### Example

Run against this release on PostgreSQL 16 with `@mozia/js` 0.3.0 built from source
(signup, login, create, query; 2026-11-22). `COLLECTION_ID` is the numeric id from
step 12, not the collection's name:

```js
import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: 'http://127.0.0.1:8080',
  appKey: CLIENT_KEY,            // a PUBLIC key — never a rest_api_key or master_key
});

// Sign the end user in, then work as that user.
const { data } = await mozia.auth.login(APP_ID, {
  email: 'enduser@example.test',
  password: '...',
});
const client = mozia.withSession(data.session_token);

await client.records.create(APP_ID, COLLECTION_ID, { title: 'From the SDK', views: 0 });

const { data: rows } = await client.records.query(APP_ID, COLLECTION_ID, {
  limit: 10,
  includeTotal: false,
});
```

Errors arrive typed rather than as empty results. A collection with no grant raises
`status: 404, code: 'NOT_FOUND'`, and `livequery.subscribe` on a deployment without a
realtime transport raises `status: 503, code: 'REALTIME_UNAVAILABLE'`.

## 17. Clean up

```bash quickstart
docker rm -f mozia-app mozia-pg mozia-redis mozia-s3 >/dev/null 2>&1 || true
docker network rm mozia-net >/dev/null 2>&1 || true
echo "Removed the example containers."
```

---

## Where to go next

- `docs/operations/COLLECTION_PERMISSIONS_MIGRATION.md` — opening collections on an
  existing deployment, where default-deny applies to data you already have.
- `docs/operations/DEPLOYMENT_MODES.md` — the full and shared-hosting profiles.
- `docs/operations/BACKUP_RESTORE_REHEARSAL.md` — backups. Remember `APP_KEY`.
