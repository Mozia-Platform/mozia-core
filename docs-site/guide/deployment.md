# Deployment

## Requirements

| | |
| --- | --- |
| Database | **PostgreSQL 16** — the Core 1.0 target, on which Core 1.0.0 was qualified; see [Compatibility](/guide/compatibility). |
| PHP | **8.2 or newer** (`composer.json`: `^8.2`). The Docker image ships 8.3. The Core 1.0.0 test suite passes on 8.2 and 8.4. |
| PHP extensions | `pdo_pgsql`, `pgsql`, `mbstring`, `zip`, `intl`, `bcmath`, `pcntl`, `opcache`; `redis` when Redis is the cache or queue |
| Build tools | Composer 2; Node.js and npm to build the dashboard assets |
| Installation | **Fresh installations only** for 1.0. Upgrading an earlier build is possible but not certified; see [Operations](/guide/operations#upgrades). |

## Docker

The image is built from source — there is no published image:

```bash
docker build --file Dockerfile --tag mozia-core:local .
```

The build installs production-only dependencies and compiles the dashboard assets. The
runtime image carries no Node toolchain and no development dependencies. It runs nginx,
php-fpm, one queue worker for `default` and one for `realtime`, and the scheduler, and it
ships the PHP and nginx upload limits described under [Files](/guide/files#size-limit).

You can build from a working checkout. `.dockerignore` keeps `.env` files, keys,
`storage/` contents, `bootstrap/cache` files, `node_modules`, docs and tests out of the
build, and the build fails if any of them reach the runtime image. The image holds no
`.env` or `.env.example`, so pass configuration as environment variables.

The Quick Start walks through it end to end: [Quick Start](/guide/quick-start).

## Without Docker

1. `cp .env.example .env`; set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` and the
   `DB_*` settings.
2. Install and build:

   ```bash
   composer install --no-dev --optimize-autoloader
   php artisan key:generate          # ONCE, ever -- then copy APP_KEY to your secrets backup
   npm ci && npm run build
   php artisan migrate --force
   php artisan mozia:bootstrap-admin --name="Your Name" --email=you@your-domain.com
   ```

3. Serve `public/` as the document root; make `storage/` and `bootstrap/cache/` writable
   by the PHP user; set the upload limits in [Files](/guide/files#size-limit).
4. Run the [workers and the scheduler](/guide/operations#workers-and-scheduler).

Never run `key:generate` again on an installation that has data.

## Required vs optional configuration

**Required**

| Variable | Notes |
| --- | --- |
| `APP_KEY` | Generate once and keep it, separately from database backups. Losing it makes encrypted values unreadable. |
| `APP_URL` | The URL the app is served on |
| `DB_*` | Connection to PostgreSQL |

**Optional**

| Variable | Default behaviour |
| --- | --- |
| `CACHE_STORE` | `file` works. Redis is faster. |
| `QUEUE_CONNECTION` | `sync` runs jobs inline — no worker needed, slower writes |
| `BROADCAST_CONNECTION` | `log` means **no realtime transport** |
| `FILESYSTEM_DISK` | `local` needs nothing; `s3` needs the `AWS_*` set |
| `MOZIA_REGISTRATION_ENABLED` | `false`: public dashboard sign-up at `/register` is off (`404`) |
| `MOZIA_CLI_TOKEN_TTL_DAYS` | `30`: days a `mozia-cli` login token lives. Whole days, at least `1`; any other value makes CLI login answer `503` ([CLI](/sdks/cli#login-and-tokens)) |
| `MOZIA_CORS_ALLOWED_ORIGINS` | `*`; browser origins that may read app-API responses. Credentials are never allowed cross-origin. |
| `SESSION_SECURE_COOKIE` | Set `true` behind HTTPS |
| `MOZIA_QUERY_REGEX_MAX_LENGTH`, `MOZIA_QUERY_REGEX_TIMEOUT_MS` | `256`, `2000`: `$regex` bounds ([Data](/guide/data#regular-expressions)) |
| `MOZIA_RETENTION_*` | Unset: nothing is pruned ([Operations](/guide/operations#retention)) |

## Checking a deployment

```bash
php artisan mozia:deployment-check
```

Each capability is reported `OK`, `DEGRADED` or `UNAVAILABLE`, with the reason and a
severity. The command exits non-zero on a **critical** finding:

- `APP_DEBUG=true` or sample accounts in production;
- a missing `APP_KEY`, or stored secrets that do not decrypt with it (`encryption`);
- unwritable directories;
- PostgreSQL older than 16;
- an invalid `MOZIA_CLI_TOKEN_TTL_DAYS` (`cli_tokens`);
- a feature the deployment claims but cannot serve.

A deployment with `queue=sync` and `broadcast=log` reports `DEGRADED` and `UNAVAILABLE`
respectively; both are supported modes, reported rather than hidden. Push, Cloud Code,
payments and billing are not part of Core 1.0 and never fail the check on their own.

Then confirm the safe defaults: `GET /register` answers `404`, and an API response to a
foreign `Origin` carries no `Access-Control-Allow-Credentials` header.

## Shared hosting

Core can run without Redis and without queue workers: set `CACHE_STORE=file`,
`QUEUE_CONNECTION=sync`, `BROADCAST_CONNECTION=log`, `FILESYSTEM_DISK=local`. Jobs run
inline, which makes writes slower, and there is no realtime.

Shared hosting is **not certified** for Core 1.0. It is not a reason to expect realtime or
background processing.

## Next

- [Security checklist](/guide/security)
- [Operations](/guide/operations) — workers, scheduler, retention, upgrades
- [Backup and restore](/guide/backup-restore)
- [Troubleshooting](/guide/troubleshooting)
