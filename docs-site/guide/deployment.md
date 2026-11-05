# Deployment

## Docker

The image is built from source — there is no published image:

```bash
docker build --file Dockerfile --tag mozia-core:local .
```

The build installs production-only dependencies and compiles the dashboard assets. The
runtime image carries no Node toolchain and no development dependencies.

## PostgreSQL 16

PostgreSQL 16 is the certified engine. Point the app at it:

```
DB_CONNECTION=pgsql
DB_HOST=...      DB_PORT=5432
DB_DATABASE=...  DB_USERNAME=...  DB_PASSWORD=...
```

Then migrate:

```bash
php artisan migrate --force
```

## Required vs optional configuration

**Required**

| Variable | Notes |
| --- | --- |
| `APP_KEY` | Generate once and keep it. Losing it makes encrypted values unreadable. |
| `APP_URL` | The URL the app is served on |
| `DB_*` | Connection to PostgreSQL 16 |

**Optional**

| Variable | Default behaviour |
| --- | --- |
| `CACHE_STORE` | `file` works. Redis is faster. |
| `QUEUE_CONNECTION` | `sync` runs jobs inline — no worker needed, slower writes |
| `BROADCAST_CONNECTION` | `log` means **no realtime transport** |
| `FILESYSTEM_DISK` | `local` needs nothing; `s3` needs the `AWS_*` set |

## Checking a deployment

```bash
php artisan mozia:deployment-check
```

Each capability is reported `OK`, `DEGRADED` or `UNAVAILABLE`, with the reason. A
deployment with `queue=sync` and `broadcast=log` reports `DEGRADED` and `UNAVAILABLE`
respectively — both are supported modes, reported rather than hidden.

## Shared hosting

Core can run without Redis and without queue workers: set `CACHE_STORE=file`,
`QUEUE_CONNECTION=sync`, `BROADCAST_CONNECTION=log`, `FILESYSTEM_DISK=local`. Jobs run
inline, which makes writes slower, and there is no realtime.

This mode is exercised in CI. It is not a reason to expect realtime or background
processing.

## Security checklist

- [ ] `APP_DEBUG=false` in production. Debug output can expose configuration.
- [ ] `APP_KEY` generated, stored in a secret manager, never committed.
- [ ] **No secret key type shipped in a client.** `rest_api_key`, `master_key`,
      `webhook_key` and `file_key` are server-side only.
- [ ] Database credentials not reused from an example file.
- [ ] Collection grants reviewed — a collection is closed until you open it, and
      granting read and create does **not** grant delete.
- [ ] HTTPS terminated in front of the app; `APP_URL` matches the public URL.
- [ ] Database reachable only from the application, not the public internet.
- [ ] Backups taken and a restore actually rehearsed, not assumed.
