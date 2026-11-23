# Operations

Running a Core 1.0 installation day to day.

## Workers and scheduler

| Process | Command | Needed for |
| --- | --- | --- |
| Default queue worker | `php artisan queue:work --queue=default` | Record version history and other background jobs |
| Realtime queue worker | `php artisan queue:work --queue=realtime` | [Realtime](/guide/realtime) delivery, when a transport is configured |
| Scheduler | `php artisan schedule:run` every minute | Retention, once enabled |

- The Docker image runs all three under supervisord.
- With `QUEUE_CONNECTION=sync`, jobs run inline and no worker is needed, at the cost of
  slower writes.
- Restart workers after every deploy (`php artisan queue:restart`) so they load the new
  code.
- Core 1.0 schedules **nothing** by default. Keep the scheduler running anyway, so retention
  takes effect when you enable it.
- Failed jobs are kept in `failed_jobs`. Inspect them with `php artisan queue:failed`.

## Health

- `GET /up` answers `200` when the application boots.
- `php artisan mozia:deployment-check` reports what the deployment can serve and whether it
  is configured safely; see [Deployment](/guide/deployment#checking-a-deployment).

## Retention

**Nothing is deleted automatically by default.** Every retention period is unset until you
set it, and nothing runs on a schedule until `MOZIA_RETENTION_SCHEDULE=true`.

| Data | Setting | Default |
| --- | --- | --- |
| API request logs | `MOZIA_RETENTION_API_REQUEST_LOGS_DAYS` | kept |
| Expired app-user sessions | `MOZIA_RETENTION_EXPIRED_APP_SESSIONS_GRACE_DAYS` | kept |
| Expired verification and reset tokens | `MOZIA_RETENTION_EXPIRED_APP_TOKENS_GRACE_DAYS` | kept |
| Record version history | — | **kept; never pruned by Core** |
| Records, files, collections | — | never touched by retention |

```bash
php artisan mozia:prune --dry-run         # exact counts; deletes nothing
php artisan mozia:prune                   # asks before deleting
php artisan mozia:prune --force --app=12  # one app, no prompt
```

Pruning runs per app in bounded batches, is safe to interrupt and re-run, never overlaps
itself, and logs counts only. Choose the periods to suit your obligations: Core has no
legal-hold mechanism, so leave a period unset for any data you must keep.

## Upgrades

Core 1.0 is qualified for **fresh installations**. Upgrading an installation of an earlier
build is possible but **not certified**:

1. Take and verify a backup ([Backup and restore](/guide/backup-restore)).
2. Deploy the new code and run `php artisan migrate --force`.
3. Run `php artisan mozia:deployment-check`.

One migration restores the records table's foreign keys. If an older installation still
holds records of deleted collections, that migration **refuses** and changes nothing.
`php artisan mozia:records-orphans` lists the records concerned (read-only). You then decide
what happens to them, and run `migrate` again. Adding the keys locks the records table
against writes while it scans, so run it in a maintenance window on a large table.

Builds before the 1.0.0 release candidate wrote **two** record-version rows for every record
write (a listener was registered twice). Core 1.0.0 writes one. Existing
duplicate rows are kept: Core does not delete version history.

After an upgrade, public dashboard registration is **off**; set
`MOZIA_REGISTRATION_ENABLED=true` to keep it.

**CLI tokens.** Earlier builds issued `mozia-cli` tokens that never expired, and did not ask
accounts with two-factor authentication for a code. The upgrade migration gives each
existing CLI token an expiry of `MOZIA_CLI_TOKEN_TTL_DAYS` days (default `30`), counted from
the upgrade. CLI users stay logged in on upgrade day and must log in again, with their
second factor, once the token expires. Other API tokens are not changed.

Core refuses any CLI token that has no expiry. Run the migration as part of the deploy:
between deploying the code and migrating, existing CLI tokens are refused.

To end the older CLI sessions sooner, run
`php artisan mozia:cli-tokens:expire --days=N`. Every CLI token then expires within `N` days;
`--days=0` expires them all immediately. You might do this because those tokens could have
been obtained with a password alone.

## Dashboard accounts

- **More platform administrators:** `php artisan mozia:make-super-admin` (shell access
  required) promotes an existing account, creates one with `--create`, or revokes with
  `--revoke`.
- **New dashboard accounts:** enable registration (`MOZIA_REGISTRATION_ENABLED=true`) for as
  long as you need it, then turn it off. Registration never grants administrator. A
  registered account sees only the apps it owns.
- **Adding an existing account to an app** is not available in Core 1.0.
- **CLI tokens** follow the account. When its password is changed or reset, its `mozia-cli`
  tokens are revoked. When it has two-factor authentication, CLI login asks for a code too
  ([CLI](/sdks/cli#login-and-tokens)).

## Partitioning

The records table is declared partitioned, but Core keeps every record in its single
default partition and does not create per-collection partitions. Queries rely on indexes.
Do not create partitions by hand: removing one later waits behind any open query on the
records table.
