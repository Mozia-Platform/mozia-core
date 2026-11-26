# Data retention (REL-07B)

What Mozia Core stores that grows over time, what may be deleted, and how. **Nothing is
deleted automatically by default.** Every period below is unset until an operator sets it,
and nothing runs on a schedule until `MOZIA_RETENTION_SCHEDULE=true`.

## Inventory

| Table | Holds | Category | Pruned by | Default |
|---|---|---|---|---|
| `api_request_logs` | method, path, status, timing, redacted headers and bodies, IP, per app | Operational log | `mozia:prune` (`api_request_logs`) | kept forever |
| `app_sessions` | app-user session tokens (hashed), device info, IP | Expired credential | `mozia:prune` (`app_sessions`); `AppSessionService::cleanExpired()` | kept forever |
| `app_email_verifications`, `app_password_resets` | one-time token hashes | Expired credential | `mozia:prune`; the services' `cleanExpired()` | kept forever |
| `sessions` | Dashboard sessions | Expired credential | Laravel's session lottery (database driver, on requests) | swept by Laravel |
| `password_reset_tokens` | Dashboard password resets | Expired credential | `auth:clear-resets` (Laravel) | scheduled only when enabled |
| `personal_access_tokens` | Sanctum tokens | Credential | `sanctum:prune-expired` (Laravel) | scheduled only when enabled and a period is set |
| `failed_jobs` | failed job payloads (may contain record data) | Operational log | `queue:prune-failed` (Laravel) | scheduled only when enabled and a period is set |
| `record_versions` | full prior copies of record data, per change | **User data / history** | **nothing** | kept forever |
| `analytics` | app analytics events | **Product data** | **nothing** | kept forever |
| `records`, `files`, `collections`, … | application data | User data | never by retention | — |

Request-log rows written by Core 1.0.x can contain app-key values: the `X-Mozia-App-Key`
header was not redacted then. Core 1.1.0 redacts it. Pruning `api_request_logs` is the way to
remove the older rows ([API_KEYS_MIGRATION.md](API_KEYS_MIGRATION.md#request-logs-from-before-110)).

Before REL-07B, `cleanExpired()` existed on the three app-credential services, but nothing
called it, and each was one unbounded `DELETE`. They now delegate to the bounded pruner.
No legal-hold mechanism exists in Core. Pruning therefore has nothing to honour, and an
installation that needs holds must leave the relevant periods unset.

## `php artisan mozia:prune`

```bash
php artisan mozia:prune --dry-run                 # exact candidate counts; deletes nothing
php artisan mozia:prune                           # asks before deleting
php artisan mozia:prune --force --app=12          # one app only, no prompt
php artisan mozia:prune --category=app_sessions --batch=500 --max-batches=20
```

- Only categories with a configured period run. A missing period means the category is
  kept. A period that is not a whole number, or is below its minimum (1 day for logs,
  0 for expired credentials), is refused before anything is deleted.
- **Per app, in bounded batches.** Each batch is one `DELETE … WHERE id IN (SELECT … LIMIT n)`
  scoped to one app, at most `--max-batches` per app and category per run. Tokens are scoped
  through their app user. The cutoff is fixed when the run starts.
- **Interruption-safe and idempotent.** Committed batches stay; nothing is half-deleted; the
  next run continues. A run with nothing eligible changes nothing.
- **No overlap.** A run holds the `mozia:prune` cache lock; a second run refuses. Scheduled
  runs also use `withoutOverlapping()->onOneServer()`, which needs a shared cache store
  (database or Redis).
- **Counts only.** Output and the `mozia:prune finished.` log entry carry counts, never row
  contents.
- Indexes: `api_request_logs (app_id, created_at)`, `app_sessions (app_id, …)` and
  `(expires_at)`, and the token tables' `(expires_at)` already serve these predicates.
  **No new index was added.**

## Settings

| Variable | Meaning | Recommended (awaiting owner approval) |
|---|---|---|
| `MOZIA_RETENTION_SCHEDULE` | Schedule all of the below daily (03:15–03:40) | `true` once periods are approved |
| `MOZIA_RETENTION_API_REQUEST_LOGS_DAYS` | Request logs older than this | **30** (Monitoring reads the last 24 h; the DevTools log view lists the latest 100 by default) |
| `MOZIA_RETENTION_EXPIRED_APP_SESSIONS_GRACE_DAYS` | Sessions this long past expiry | **7** (keeps recent expiries visible for support) |
| `MOZIA_RETENTION_EXPIRED_APP_TOKENS_GRACE_DAYS` | Verification/reset tokens this long past expiry | **1** |
| `MOZIA_RETENTION_FAILED_JOBS_HOURS` | `queue:prune-failed --hours` | **168** (7 days to investigate) |
| `MOZIA_RETENTION_EXPIRED_SANCTUM_TOKENS_HOURS` | `sanctum:prune-expired --hours` | **24** |
| `MOZIA_RETENTION_BATCH_SIZE` / `_MAX_BATCHES` | Rows per statement / batches per app and category per run | 1000 / 100 |

Tradeoffs to decide:
- **Request logs:** shorter periods reduce stored IPs and bodies (privacy, disk) but shorten
  how far back an incident can be investigated. They are not a security audit log; Core has
  none. If audit is a requirement, it needs its own table and policy, not longer request logs.
- **Record versions:** these are users' prior data, used for history and recovery. Pruning
  them is a product decision (per-app setting? keep the last N versions?), and needs an index
  on `(app_id, created_at)` that would be built on what may be a large table. Not
  implemented; needs an owner decision.
- **Analytics:** product data with no `created_at` index. Not pruned.

`mozia:deployment-check` reports the state in its `retention` row: scheduled, configured
but not scheduled, scheduled with nothing configured (WARN), or an invalid period (FAIL).

## Backups and restore (input for REL-08)

- Pruning does not reach backups. A deleted request log, session or token stays in every
  backup taken before the deletion, for as long as that backup is kept. Backup retention is
  therefore the effective upper bound on how long these rows exist.
- Restoring an older backup brings pruned rows back. Restored sessions and tokens are expired
  and refused by their own checks, and the next `mozia:prune` run removes them again.
- REL-07A: since `2026_11_09_000001`, deleting a collection deletes its records in the
  database. The only way back is a restore. Version history (`record_versions`) is kept and
  is not linked by a foreign key.
