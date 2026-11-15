<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs-site/public/brand/mozia-wordmark-panel.png">
    <img src="docs-site/public/brand/mozia-wordmark.png" alt="Mozia" width="360">
  </picture>
</p>

<p align="center">
  <strong>Your Backend. Your Database. Your Hosting.</strong>
</p>

<p align="center">
  Build freely. Deploy on your terms.<br />
  An open-source, self-hosted Backend-as-a-Service.
</p>

<p align="center">
  Apps · Collections · Typed records · App users · API keys · File storage
</p>

<p align="center">
  <a href="docs-site/">📚 Documentation</a> ·
  <a href="#-quick-start">Quick Start</a> ·
  <a href="#-features">Features</a> ·
  <a href="#-license">License</a>
</p>

<p align="center">
  Inspired by Parse, Firebase, Supabase & Appwrite
</p>

---

> Status: OSS alpha. Mozia is self-hostable and actively evolving.

## Quick Start

There are two different things people mean by "install Mozia". They need different
instructions, so they are kept apart here.

### Run a release

Use this to run Mozia as software. Full guide:
**[docs/GETTING_STARTED.md](docs/GETTING_STARTED.md)** — it covers PostgreSQL 16, Redis,
object storage, `APP_KEY`, migrations, bucket provisioning, your first app and API key,
and a JavaScript client, and it is executed end to end by CI.

**There is no published Mozia image.** Nothing exists on Docker Hub or GHCR, so the
image is built from source:

```bash
git clone https://github.com/Mozia-Platform/mozia-core.git && cd mozia-core
docker build --file Dockerfile --tag mozia-core:local .
```

Only Docker and git are needed; PHP, Composer and Node are used inside the build.
Then follow [the guide](docs/GETTING_STARTED.md) from step 3.

### Work on Mozia itself

Use this to develop Mozia. It runs the application from your working tree with Laravel
Sail, and it is **not** how a release is deployed.

**Requirements:** Docker, plus PHP 8.2+ and Composer on the host — `composer install` runs
before the containers exist.

```bash
git clone https://github.com/Mozia-Platform/mozia-core.git
cd mozia-core
cp .env.example .env
composer install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
npm install && npm run build
./vendor/bin/sail artisan queue:work
```

Create the first account from the shell, then sign in at **http://localhost/login**:

```bash
./vendor/bin/sail artisan mozia:bootstrap-admin --name="Your Name" --email=you@your-domain.dev
```

Public registration is off by default; see [docs/operations/INSTALL.md](docs/operations/INSTALL.md).

### The CLI

```bash
npm install -g mozia-cli
```

installs **0.1.0**, the only published version. The current source is 0.2.0 and is not
published, and the CLI has no automated runtime verification against a server. Everything
it does can be done through the REST API shown in
[the guide](docs/GETTING_STARTED.md).

<details>
<summary>Install without Docker</summary>

Requires PHP 8.2+, Node.js, PostgreSQL 16, Redis. Set `DB_HOST=127.0.0.1`,
`REDIS_HOST=127.0.0.1` in `.env`.

```bash
composer install && php artisan key:generate && php artisan migrate
npm install && npm run build
php artisan serve
php artisan queue:work
```

</details>

---

## Features

What Core 1.0 serves, conditionally serves, and refuses is in
[docs/operations/FEATURE_AVAILABILITY.md](docs/operations/FEATURE_AVAILABILITY.md).

| Area | Capabilities |
|------|--------------|
| **Data** | Collections, JSON documents, schema validation, indexing, cursor pagination, version history |
| **Queries** | Parse-style: `$eq`, `$ne`, `$gt`, `$gte`, `$lt`, `$lte`, `$in`, `$nin`, `$regex`, `$exists`, `$or`, `$and`, nested fields |
| **Auth** | App-scoped users, sessions, RBAC, record ACL, field permissions, API keys |
| **Realtime** | *Conditional.* Subscription registry, query matching, and broadcast hooks; websocket delivery requires a compatible broadcaster |
| **Cloud Code** | *Disabled in Core 1.0* (503 `CLOUD_CODE_DISABLED`): no isolated runtime yet. Existing hooks fail their collection's writes closed |
| **Storage** | File uploads, metadata, S3 / local |
| **Push** | *Disabled in Core 1.0* (501 `PUSH_UNAVAILABLE`). Device installations are stored |
| **DevTools** | *Opt-in* (`MOZIA_DEVTOOLS_ENABLED`). Query Playground · Query Analyzer · Realtime Tester · Event Inspector · API Debugger · Time Travel · Subscription Visualizer · Event Logs |

---

## API Example

```http
GET /api/apps/{app}/collections/posts/records?where={"likes":{"$gt":100}}&order=-createdAt&limit=20
```

---

## Stack

Laravel · React · Inertia.js · PostgreSQL · Redis · Queue Workers

**PostgreSQL 16 is the only supported engine**: the Core 1.0 target, and the engine release-candidate testing runs on. That is not a certification; see the release notes for what was qualified. MySQL and MariaDB are exercised in CI so that a divergence in record query semantics is caught rather than discovered later — that is regression coverage, not production support. [docs/operations/QUERY_SEMANTICS_CONTRACT.md](docs/operations/QUERY_SEMANTICS_CONTRACT.md) records which clauses are implemented and enforced on every engine and which remain proposals.

---

## Documentation

Full documentation: **[mozia-platform.github.io/mozia-docs](https://mozia-platform.github.io/mozia-docs/)**

- [Getting Started](https://mozia-platform.github.io/mozia-docs/getting-started/quick-start)
- [API Reference](https://mozia-platform.github.io/mozia-docs/api/authentication)
- [Query Engine](https://mozia-platform.github.io/mozia-docs/architecture/query-engine)
- [Authentication](https://mozia-platform.github.io/mozia-docs/sdk/authentication)

---

## Testing

```bash
# With Sail (Docker)
./vendor/bin/sail test

# Without Docker — ensure PostgreSQL `testing` database exists:
createdb testing  # or: psql -c "CREATE DATABASE testing;"
php artisan test
```

---

## Contributing

1. Fork → create feature branch → make changes → run tests → open PR

## Security

Report vulnerabilities to **moziaplatform@gmail.com**

## License

Mozia Platform is the project name, created and owned by **Mokhlas Hussein**.

Copyright © 2026 Mokhlas Hussein.

Mozia Core is licensed under the Apache License, Version 2.0. See [LICENSE](LICENSE) for the full text and [NOTICE](NOTICE) for the project's attribution notice.

Third-party components retain their own copyright notices and licences.
