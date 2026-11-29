# Fresh installation contract (Core 1.0)

The minimum supported way to bring up a new Mozia Core server, and the security defaults it
starts with. [GETTING_STARTED.md](../GETTING_STARTED.md) walks the same path with Docker,
end to end, including a first app, key and client.

**Supported:** PostgreSQL 16, MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 (MySQL and MariaDB
since 1.2.0), on PHP 8.2 or 8.4, on a server or container you control. SQLite and shared
hosting are **not** certified for production. This guide uses PostgreSQL; for MySQL or
MariaDB see [MySQL and MariaDB](#mysql-and-mariadb).

## MySQL and MariaDB

Since 1.2.0. **Fresh installations only:** there is no migration from PostgreSQL, and an
installation that ran an earlier Core on MySQL or MariaDB, which no earlier release supported,
is not converted.

1. Create an empty database. Core sets its session settings itself (`utf8mb4` with a binary
   NO PAD collation, `READ COMMITTED`, time zone `+00:00`, strict mode, InnoDB); leave
   `DB_COLLATION`, `DB_ISOLATION_LEVEL`, `DB_TIMEZONE`, `DB_STRICT` and `DB_ENGINE` unset.
   `mozia:deployment-check` fails other values.
2. In `.env`, set `DB_CONNECTION=mysql` for MySQL or `DB_CONNECTION=mariadb` for MariaDB, and
   `DB_PORT=3306`, with the usual `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`.
   `.env.example` has these lines commented.
3. Run `php artisan migrate`, then `php artisan mozia:deployment-check`, and fix every
   `FAIL` before going live.

Server prerequisites (InnoDB, a binary log in `ROW` or `MIXED` format if enabled,
`max_sort_length` of 1024 or more) and the deployment-check lines are in
[DATABASE_ENGINES.md](DATABASE_ENGINES.md). Backups: MariaDB uses the image's `mariadb-dump`;
MySQL 8.4 needs Oracle's client on the host (`MOZIA_MYSQL_BIN_DIR`) or in a sidecar container
([BACKUP_RESTORE.md](BACKUP_RESTORE.md#mysql-and-mariadb-core-120-not-qualified)). What
behaves differently between engines is listed in the
[1.2.0 release notes](RELEASE_NOTES_1.2.0.md#what-differs-between-engines).

## 1. Requirements

| | |
|---|---|
| PHP | 8.2 or newer (`composer.json`: `^8.2`; the image ships 8.3) |
| PHP extensions | `pdo_pgsql` and `pgsql` (PostgreSQL) or `pdo_mysql` (MySQL, MariaDB), `mbstring`, `zip`, `intl`, `bcmath`, `pcntl`, `opcache`; `redis` when Redis is the cache or queue. The Docker image has all three database extensions |
| Database | PostgreSQL 16, MySQL 8.4, MariaDB 10.11 or MariaDB 11.4 |
| Build tools | Composer 2; Node.js and npm to build the Dashboard assets (`npm ci && npm run build`) |
| Object storage | S3-compatible, for files (see GETTING_STARTED §3 and §7) |

The Docker image (`Dockerfile`) installs all of the above and is the reference build.

## 2. Configure

1. `cp .env.example .env`. Set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL`.
2. Database: `DB_CONNECTION=pgsql` and the `DB_*` settings.
3. `APP_KEY` is generated in §3, once the dependencies are installed (`artisan` needs them).
4. Security switches, all safe by default:

| Variable | Default | Meaning |
|---|---|---|
| `MOZIA_REGISTRATION_ENABLED` | `false` | Public sign-up for **Dashboard** accounts at `/register`. Off: the form and the endpoint answer 404. |
| `MOZIA_REGISTRATION_PER_MINUTE` | `5` | Registration attempts per IP per minute, when enabled. |
| `MOZIA_CORS_ALLOWED_ORIGINS` | `*` | Browser origins that may read app-API responses, comma-separated. Credentials are never allowed cross-origin. |
| `SESSION_SECURE_COOKIE` | unset | Set `true` behind HTTPS. |

## 3. Install

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate          # writes a new APP_KEY into .env -- run it ONCE, ever
npm ci && npm run build
php artisan migrate --force
```

Copy the `APP_KEY` value from `.env` into your **secrets backup** now, separately from the
database backups. It encrypts plugin secrets, two-factor secrets and sessions. A restore
needs the original key, and nothing recovers that data without it
([BACKUP_RESTORE.md](BACKUP_RESTORE.md#the-app_key-and-its-fingerprint)). Never run
`key:generate` again on an installation that has data.

Do **not** run `php artisan db:seed` expecting accounts: outside `local` and `testing` the
seeder creates nothing (it prints why). There is no default login.

## 4. Create the first administrator

```bash
php artisan mozia:bootstrap-admin --name="Your Name" --email=you@your-domain.com
```

It prompts for the password twice without echoing it. For automation, pipe it in instead of
passing it as an argument, so it never reaches shell history or the process list:

```bash
printf '%s\n' "$ADMIN_PASSWORD" | php artisan mozia:bootstrap-admin \
  --name="Your Name" --email=you@your-domain.com --password-stdin
```

What it guarantees:

- It runs **once**. When any platform administrator exists the installation is initialized,
  and the command refuses without changing anything.
- It only **creates** an account. An email that already has a Dashboard account is refused;
  nothing is promoted.
- Concurrent runs are serialized by a database lock; exactly one succeeds, the others say a
  bootstrap is running. The account is written in one transaction, so an interrupted run
  leaves nothing behind.
- The password must be at least 12 characters (production adds the app's full password
  policy). Sample addresses (`example.com`, `.test`, `.localhost`, …) are refused outside
  `local` and `testing`.
- The account is a **platform administrator** (`is_super_admin`): it can see every app.
  That flag cannot be set from any HTTP request.

## 5. Serve

- Web server document root: `public/` (the image's nginx serves `/var/www/html/public`).
- `storage/` and `bootstrap/cache/` must be writable by the PHP user.
- **Uploads: the supported limit is 50 MiB per file (52,428,800 bytes).** Sizes here are
  binary: Laravel's `max:51200` counts KiB, and PHP's `64M` and nginx's `64m` mean MiB. The
  API's own messages say "50MB" and "50 MB"; they mean the same 50 MiB. Every layer must
  admit a 50 MiB file plus multipart framing, and bound the body above it:

  | Layer | Setting | Value |
  |---|---|---|
  | Application | `UploadFileRequest` | `max:51200` (KiB) = 50 MiB per file; larger: 422 `VALIDATION_ERROR` |
  | PHP | `upload_max_filesize`, `post_max_size` | `64M` each = 64 MiB (67,108,864 bytes); the image: `docker/php.ini`. PHP's own defaults (2M/8M) refuse most uploads. |
  | nginx | `client_max_body_size` | `64m` = 64 MiB; the image: `docker/nginx.conf`. nginx's default, 1 MiB, refuses most uploads. |

  - A body over 64 MiB is a JSON 413 `PAYLOAD_TOO_LARGE`. The image's nginx answers it; elsewhere,
    Laravel's post-size check does.
  - REL-09B tested the image's `docker/nginx.conf` and `docker/php.ini` through a real nginx 1.31
    and php-fpm 8.4: 2 MiB, 49 MiB and exactly 52,428,800 bytes → 201; 51 and 60 MiB → 422;
    70 MiB → 413. The Docker image itself was not run, and other web servers (Apache
    `LimitRequestBody`, proxies or load balancers in front) are untested: set the same 64 MiB
    bound there.
- Queue workers are required: `php artisan queue:work --queue=default` and, for realtime,
  `php artisan queue:work --queue=realtime` (the image runs both under supervisord).
  Record version history is written by a queued job, so it stays empty without a worker.
- The image also runs `php artisan schedule:run` every minute. Core 1.0 schedules nothing by
  default (retention is opt-in, see [RETENTION.md](RETENTION.md)); keep the scheduler running
  so it takes effect when enabled.
- Day-to-day operation (workers, scheduler, failed jobs, health):
  [OPERATIONS.md](OPERATIONS.md). Backups: [BACKUP_RESTORE.md](BACKUP_RESTORE.md). Upgrades:
  [UPGRADES.md](UPGRADES.md).

## 6. Sign in and check

1. Sign in at `APP_URL/login` with the administrator, then create your first app in the
   Dashboard.
2. `php artisan mozia:deployment-check` reports which capabilities this deployment can
   actually serve and whether it is configured safely, with a severity for each finding.
   It exits non-zero on a **critical** one: `APP_DEBUG=true` or sample accounts in
   production, a missing `APP_KEY`, unwritable directories, PostgreSQL older than 16, or a
   claimed feature it cannot serve. Push, Cloud Code, payments and billing are not part of
   Core 1.0 and never fail it on their own; see
   [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md).
3. Confirm the safe defaults: `GET /register` answers **404**, and an API response to a
   foreign `Origin` carries no `Access-Control-Allow-Credentials` header.

## Adding more Dashboard users

Dashboard users are the people who operate this server. **App users** (the end users of an
app built on Mozia) are separate: they sign up through each app's API under that app's own
rules, and nothing here changes them.

- **New Dashboard accounts:** enable registration for as long as you need it
  (`MOZIA_REGISTRATION_ENABLED=true`), let the people sign up, then turn it off again.
  Registration never grants administrator. A registered account sees only the apps it
  owns or belongs to.
- **More platform administrators:** `php artisan mozia:make-super-admin` (shell access
  required). It can promote an existing account (`email`), create one (`--create`), or
  `--revoke`.
- **Adding an existing account to an app:** Core 1.0 has **no** Dashboard screen, API
  endpoint or command for this yet (the `members.manage` permission exists, but nothing
  exposes it). Until one does, an app is used by its owner and by platform administrators.

## Upgrading an existing installation

### Records foreign keys (REL-07A)

On PostgreSQL the records table lost its foreign keys when it was partitioned
(`2026_02_14_000007`). Migration `2026_11_09_000001` restores them. A record's app must
exist, its collection must exist **and belong to the same app**, and its `created_by` app
user must exist or be null. Deleting a collection deletes its records (`ON DELETE CASCADE`,
as originally declared), in one transaction with its field indexes. Record version history
is kept.

An installation that deleted collections before this release may still hold their records.
The migration then **refuses** and names the counts; it never deletes or rewrites a row.

1. Back up the database.
2. `php artisan mozia:records-orphans` lists the offending record ids (read-only).
3. Decide, per group, whether those records are deleted or moved to an existing collection
   of the same app, and apply that yourself.
4. Run `php artisan migrate` again.

Adding the keys scans `records` under a lock that blocks writes, so on a large table run
it in a maintenance window. MySQL and MariaDB never lost the original keys and are not
changed.

### Defaults

Logins keep working. Two defaults change:

- Public Dashboard registration is **off** after the upgrade. Set
  `MOZIA_REGISTRATION_ENABLED=true` to keep it.
- `mozia:bootstrap-admin` refuses on an installation that already has a platform
  administrator. On one that does not, an operator with shell access can run it once, or use
  `mozia:make-super-admin` to promote an existing account deliberately.
