<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/mozia-wordmark-panel.png">
    <img src=".github/assets/mozia-wordmark.png" alt="Mozia" width="320">
  </picture>
</p>

<h1 align="center">Mozia Core</h1>

<p align="center">
  <strong>Your Backend. Your Database. Your Hosting.</strong><br>
  A self-hosted Mobile Backend as a Service on PostgreSQL, MySQL or MariaDB.
</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-Apache--2.0-0157FB" alt="License: Apache-2.0"></a>
  <img src="https://img.shields.io/badge/PHP-%E2%89%A58.2-051A47" alt="PHP 8.2 or newer">
  <img src="https://img.shields.io/badge/PostgreSQL-16-051A47" alt="PostgreSQL 16">
  <img src="https://img.shields.io/badge/MySQL%208.4%20%7C%20MariaDB-051A47" alt="MySQL 8.4 and MariaDB">
</p>

<p align="center">
  <a href="#quick-start">Quick Start</a> ·
  <a href="#features">Features</a> ·
  <a href="https://mozia.zossia.com/docs/guide/quick-start">Documentation</a> ·
  <a href="#sdks-and-cli">SDKs and CLI</a> ·
  <a href="#license">License</a>
</p>

Mozia Core gives your mobile and web apps a ready-made backend — apps, typed collections,
app users, access rules, files and keys — that runs on **your** servers, against **your**
PostgreSQL, MySQL or MariaDB database. There is no hosted service between your users and their data.

> **Mozia Core 1.7.1.** See [Release status](https://mozia.zossia.com/docs/guide/compatibility#release-status)
> for what changed since 1.0.0, [Known limitations](docs/operations/FEATURE_AVAILABILITY.md#known-limitations)
> for what Core does not do, and [Supported features](https://mozia.zossia.com/docs/guide/features) for
> exactly what is included.

## Features

| Area | What you get |
| --- | --- |
| **Apps** | Multiple apps per installation, each with its own users, data, keys and settings |
| **Data** | Collections with typed fields and schema validation (`schema.strict` rejects undeclared fields), JSON records; version history for DevTools only (not an audit trail) |
| **Queries** | Filters, typed equality, null semantics, ordering, offset and cursor pagination, bounded `$regex` |
| **Access control** | Closed by default: collection grants, record ACLs, field-level hiding; roles for Dashboard members (app users have no roles or groups) |
| **App users** | Signup, login, sessions, password reset, email verification, sign out everywhere |
| **Keys** | Typed app keys, stored as hashes and shown once; rotation and revocation; `keys.manage` permission |
| **Files** | Upload, download and delete, up to 50 MiB per file, on local disk or S3-compatible storage |
| **Dashboard** | Manage apps, collections, records, users, keys and sessions; first administrator created from the CLI |
| **Operations** | Backup and restore, `mozia:deployment-check`, retention commands, per-collection partitions of `records` |
| **Advanced authorization** _(Beta)_ | Per-collection `access_policy` narrowing record reads beyond ACLs, with a Dashboard editor (since 1.7.1) |
| **Webhooks** _(Beta)_ | Outbound webhooks on record and lifecycle events, with signed delivery and retries |
| **Lifecycle Hooks** _(Beta)_ | Server-side hooks that run on record create, update and delete |
| **Functions** _(Beta)_ | External OSS Functions Runtime for sandboxed custom code, distinct from legacy Cloud Code |
| **Push** _(Beta)_ | Push notification delivery to app users' devices |
| **Realtime** _(Beta)_ | Best-effort change streams over a Pusher-protocol server such as Laravel Reverb |

**Beta:** [Realtime](https://mozia.zossia.com/docs/guide/realtime) 1.0.0 (best effort, at most
once; needs a Pusher-protocol server such as Laravel Reverb), search (substring match, not
full-text), [Push](https://mozia.zossia.com/docs/guide/push) delivery 1.3.0, outbound
[Webhooks](https://mozia.zossia.com/docs/guide/webhooks) 1.4.0, [Lifecycle
Hooks](https://mozia.zossia.com/docs/guide/lifecycle-hooks) 1.5.0, the external [OSS Functions
Runtime](https://mozia.zossia.com/docs/guide/functions) 1.6.0, and [Advanced Record
Authorization](https://mozia.zossia.com/docs/guide/authorization) (`access_policy`) 1.7.0 (with
a Dashboard editor since 1.7.1).

**Not included:** legacy in-process Cloud Code (`503 CLOUD_CODE_DISABLED`) — this is distinct
from the external OSS Functions Runtime and Lifecycle Hooks, which **do** ship (both Beta);
payments and billing, team membership on an app, app-user roles or groups, disabling or
deleting app users, and SQLite in production. App-user signup is always open. **Mozia Cloud**,
a hosted service, is coming soon and is not available. Details: [Supported
features](https://mozia.zossia.com/docs/guide/features).

## Quick Start

You need Docker and git. There is **no published image** (nothing on Docker Hub or GHCR),
so you build it from source; PHP, Composer and Node run inside the build.

```bash
git clone --branch v1.7.1 https://github.com/Mozia-Platform/mozia-core.git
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

From there, the [Quick Start guide](https://mozia.zossia.com/docs/guide/quick-start) walks through
collections, records, app users, access rules, files and the deployment check. Running it
for real: [Deployment](https://mozia.zossia.com/docs/guide/deployment),
[Operations](https://mozia.zossia.com/docs/guide/operations) and
[Backup and restore](https://mozia.zossia.com/docs/guide/backup-restore).

## SDKs and CLI

| Client | Package | Availability |
| --- | --- | --- |
| JavaScript / TypeScript | `@mozia/js` | **0.9.0 on npm** |
| React Native | `@mozia/react-native` | **0.4.0 on npm** |
| CLI | `mozia-cli` | **0.7.0 on npm** (`npm install -g mozia-cli@0.7.0`) |
| Flutter | `mozia_flutter` | **1.2.1 on pub.dev** |
| iOS | `mozia-ios` | **1.2.0 via Swift Package Manager** (`from: "1.2.0"`) |
| Android | `io.github.mozia-platform:mozia-android` | **1.2.0 on Maven Central** |
| Any HTTP client | REST API | [API reference](https://mozia.zossia.com/docs/api/) |

See [SDK status](https://mozia.zossia.com/docs/sdks/) before installing.

## Documentation

The developer documentation is at [**mozia.zossia.com/docs**](https://mozia.zossia.com/docs/), the
single source for guides, API, SDK and CLI reference (source: [Mozia-Platform/mozia-docs](https://github.com/Mozia-Platform/mozia-docs)). This repository keeps [`docs/`](docs/): the tested installation
contract ([`GETTING_STARTED.md`](docs/GETTING_STARTED.md)) and the operator runbooks.

| Start here | Reference | Operate |
| --- | --- | --- |
| [Quick Start](https://mozia.zossia.com/docs/guide/quick-start) | [API reference](https://mozia.zossia.com/docs/api/) | [Deployment](https://mozia.zossia.com/docs/guide/deployment) |
| [Core concepts](https://mozia.zossia.com/docs/guide/concepts) | [Authentication](https://mozia.zossia.com/docs/guide/authentication) | [Operations](https://mozia.zossia.com/docs/guide/operations) |
| [Example app](https://mozia.zossia.com/docs/guide/example-app) | [Data and queries](https://mozia.zossia.com/docs/guide/data) | [Backup and restore](https://mozia.zossia.com/docs/guide/backup-restore) |
| [Supported features](https://mozia.zossia.com/docs/guide/features) | [Query semantics](docs/operations/QUERY_SEMANTICS_CONTRACT.md) | [Upgrades](docs/operations/UPGRADES.md) |
| [Known limitations](https://mozia.zossia.com/docs/guide/limitations) | [Security](https://mozia.zossia.com/docs/guide/security) | [Troubleshooting](https://mozia.zossia.com/docs/guide/troubleshooting) |

## Compatibility

| Component | Supported |
| --- | --- |
| Database | **PostgreSQL 16**, **MySQL 8.4**, **MariaDB 10.11** and **11.4** (since 1.2.0). MySQL and MariaDB are for fresh installations only, with no migration from PostgreSQL. See [DATABASE_ENGINES.md](docs/operations/DATABASE_ENGINES.md) and the [differences between engines](docs/operations/RELEASE_NOTES_1.2.0.md#what-differs-between-engines) |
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
- What each key type may read and write: [App keys](docs/APP_KEYS.md). A non-master server
  key cannot read records created by app users, but a server key that can write records may
  update or delete any record of its app. A create or update returns the record only to a
  caller that may read it; any other caller gets a receipt without the record's data.
- Core enforces collection grants, record ACLs and field privacy. Memberships, workflows and
  other app policy are yours: see [Developer responsibilities and trusted backends](docs/TRUSTED_BACKEND.md).

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md). Hardening
guidance: [Security](https://mozia.zossia.com/docs/guide/security).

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
