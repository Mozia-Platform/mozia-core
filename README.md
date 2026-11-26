<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/mozia-wordmark-panel.png">
    <img src=".github/assets/mozia-wordmark.png" alt="Mozia" width="320">
  </picture>
</p>

<h1 align="center">Mozia Core</h1>

<p align="center">
  <strong>Your Backend. Your Database. Your Hosting.</strong><br>
  A self-hosted Mobile Backend as a Service on PostgreSQL.
</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-Apache--2.0-0157FB" alt="License: Apache-2.0"></a>
  <img src="https://img.shields.io/badge/PHP-%E2%89%A58.2-051A47" alt="PHP 8.2 or newer">
  <img src="https://img.shields.io/badge/PostgreSQL-16-051A47" alt="PostgreSQL 16">
</p>

<p align="center">
  <a href="#quick-start">Quick Start</a> ·
  <a href="#features">Features</a> ·
  <a href="https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/quick-start.md">Documentation</a> ·
  <a href="#sdks-and-cli">SDKs and CLI</a> ·
  <a href="#license">License</a>
</p>

Mozia Core gives your mobile and web apps a ready-made backend — apps, typed collections,
app users, access rules, files and keys — that runs on **your** servers, against **your**
PostgreSQL database. There is no hosted service between your users and their data.

> **Mozia Core 1.1.0.** See [Release status](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/compatibility.md#release-status)
> for what changed since 1.0.0, and [Supported features](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/features.md) for
> exactly what is included.

## Features

| Area | What you get |
| --- | --- |
| **Apps** | Multiple apps per installation, each with its own users, data, keys and settings |
| **Data** | Collections with typed fields and schema validation (`schema.strict` rejects undeclared fields), JSON records, version history |
| **Queries** | Filters, typed equality, null semantics, ordering, offset and cursor pagination, bounded `$regex` |
| **Access control** | Closed by default: collection grants, record ACLs, field-level hiding, roles |
| **App users** | Signup, login, sessions, password reset, email verification, sign out everywhere |
| **Keys** | Typed app keys, stored as hashes and shown once; rotation and revocation; `keys.manage` permission |
| **Files** | Upload, download and delete, up to 50 MiB per file, on local disk or S3-compatible storage |
| **Dashboard** | Manage apps, collections, records, users, keys and sessions; first administrator created from the CLI |
| **Operations** | Backup and restore, `mozia:deployment-check`, retention commands, per-collection partitions of `records` |

**Beta:** [Realtime](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/realtime.md) (best effort, at most once; needs a
Pusher-protocol server such as Laravel Reverb) and search (substring match, not full-text).

**Not included:** push delivery (`501 PUSH_UNAVAILABLE`), Cloud Code (`503
CLOUD_CODE_DISABLED`), payments and billing, team membership on an app, and MySQL,
MariaDB or SQLite in production. **Mozia Cloud**, a hosted service, is coming soon and is
not available. Details: [Supported features](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/features.md).

## Quick Start

You need Docker and git. There is **no published image** (nothing on Docker Hub or GHCR),
so you build it from source; PHP, Composer and Node run inside the build.

```bash
git clone --branch v1.1.0 https://github.com/Mozia-Platform/mozia-core.git
cd mozia-core
docker build --file Dockerfile --tag mozia-core:local .
```

Start PostgreSQL 16 and the app:

```bash
docker network create mozia-net
docker run -d --name mozia-pg --network mozia-net \
  -e POSTGRES_DB=mozia -e POSTGRES_USER=mozia -e POSTGRES_PASSWORD=change-me-postgres \
  postgres:16-alpine

export APP_KEY="base64:$(openssl rand -base64 32)"   # store it in your secrets backup now

docker run -d --name mozia-app --network mozia-net -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e APP_DEBUG=false \
  -e "APP_KEY=${APP_KEY}" -e APP_URL=http://127.0.0.1:8080 \
  -e DB_CONNECTION=pgsql -e DB_HOST=mozia-pg -e DB_PORT=5432 \
  -e DB_DATABASE=mozia -e DB_USERNAME=mozia -e DB_PASSWORD=change-me-postgres \
  -e CACHE_STORE=file -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync \
  -e BROADCAST_CONNECTION=log -e FILESYSTEM_DISK=local \
  mozia-core:local
```

Migrate, then create the first administrator. Run `artisan` as `www-data`, the user the app
runs as, so the files it writes stay writable by the app:

```bash
docker exec -u www-data mozia-app php artisan migrate --force

export ADMIN_EMAIL="you@your-domain.com"
export ADMIN_PASSWORD="Choose-A-Long-One-$(openssl rand -hex 6)!"
printf '%s\n' "$ADMIN_PASSWORD" | docker exec -i -u www-data mozia-app \
  php artisan mozia:bootstrap-admin --name="Your Name" --email="$ADMIN_EMAIL" --password-stdin
```

Sign in at **http://127.0.0.1:8080/login** and create your first app. Its keys are shown
**once**: copy the public client key for your app, and the server key (if you create one)
for your backend only.

From there, the [Quick Start guide](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/quick-start.md) walks through
collections, records, app users, access rules, files and the deployment check. Running it
for real: [Deployment](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/deployment.md),
[Operations](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/operations.md) and
[Backup and restore](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/backup-restore.md).

## SDKs and CLI

| Client | Package | Availability |
| --- | --- | --- |
| JavaScript / TypeScript | `@mozia/js` | **0.3.0 on npm** |
| React Native | `@mozia/react-native` | **0.2.0 on npm** |
| CLI | `mozia-cli` | npm has the older **0.1.0**; 0.2.0 (one-time keys, `keys`, `collections permissions`) is pending |
| Flutter, iOS, Android | — | Not published yet |
| Any HTTP client | REST API | [API reference](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/api/index.md) |

See [SDK status](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/sdks/index.md) before installing.

## Documentation

The developer documentation lives in [**Mozia-Platform/mozia-docs**](https://github.com/Mozia-Platform/mozia-docs),
the single source for guides, API, SDK and CLI reference; its site address will be announced
with the first public release. This repository keeps [`docs/`](docs/): the tested installation
contract ([`GETTING_STARTED.md`](docs/GETTING_STARTED.md)) and the operator runbooks.

| Start here | Reference | Operate |
| --- | --- | --- |
| [Quick Start](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/quick-start.md) | [API reference](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/api/index.md) | [Deployment](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/deployment.md) |
| [Core concepts](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/concepts.md) | [Authentication](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/authentication.md) | [Operations](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/operations.md) |
| [Example app](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/example-app.md) | [Data and queries](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/data.md) | [Backup and restore](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/backup-restore.md) |
| [Supported features](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/features.md) | [Query semantics](docs/operations/QUERY_SEMANTICS_CONTRACT.md) | [Upgrades](docs/operations/UPGRADES.md) |
| [Known limitations](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/limitations.md) | [Security](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/security.md) | [Troubleshooting](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/troubleshooting.md) |

## Compatibility

| Component | Supported |
| --- | --- |
| Database | **PostgreSQL 16**, the only supported engine ([Compatibility](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/compatibility.md)) |
| PHP | 8.2 or newer; tested on 8.2 and 8.4. The Docker image ships 8.3 |
| Framework | Laravel 12 (locked at 12.71.0) |
| Build | Node.js and npm for the Dashboard assets (CI uses Node.js 22); the Docker build brings its own |
| Queue and realtime | Optional: Redis and a queue worker; realtime needs a Pusher-protocol server such as Laravel Reverb |
| Storage | Local disk, or S3-compatible object storage |

**Upgrading from 1.0.0?** Read [Upgrades](docs/operations/UPGRADES.md) and the
[API keys migration](docs/operations/API_KEYS_MIGRATION.md) first: keys issued by 1.0.x
keep working, and backups taken before the upgrade can contain their values.

## Security

- App keys are stored as hashes and shown once. Lost a value? Rotate the key.
- Only the public client key belongs in a browser or mobile app. Server, master, webhook and
  file keys are **server-side only**: anything shipped in an app bundle can be read out of it.
- Keep `APP_KEY` in your secrets backup, apart from database backups: a restore needs it.

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md). Hardening
guidance: [Security](https://github.com/Mozia-Platform/mozia-docs/blob/main/docs/guide/security.md).

## Development

To work on Mozia itself (not to deploy it), run it from your working tree with Laravel
Sail. You need Docker, plus PHP 8.2+, Composer, Node.js and npm on the host.

```bash
cp .env.example .env
composer install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
npm install && npm run build
./vendor/bin/sail artisan mozia:bootstrap-admin --name="Your Name" --email=you@your-domain.dev
```

Tests and checks:

```bash
./vendor/bin/sail test        # PHP test suite (PostgreSQL); build the assets first
./vendor/bin/pint --test      # PHP code style
npm run types && npm run format:check   # TypeScript and Prettier
```

Contributions are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md) and the
[Code of Conduct](CODE_OF_CONDUCT.md).

## License

Mozia Core is licensed under the [Apache License 2.0](LICENSE). See [NOTICE](NOTICE) for
the project's attribution notice. Third-party components keep their own licences.

Mozia Platform is created and maintained by **Mokhlas Hussein**
([@iMokhles](https://github.com/iMokhles)) · [contact@imokhles.com](mailto:contact@imokhles.com).
