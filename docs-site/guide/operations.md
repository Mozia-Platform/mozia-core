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

### Upgrading to 1.1.0: app keys

Core 1.1.0 stores the keys it issues as a hash only. Its migration is additive: keys created
before the upgrade keep their ids, types, scopes, expiry and revocation, and keep working.
Rolling it back is refused once a hash-only key exists; restore the pre-upgrade backup
instead. The full procedure is the repository's `docs/operations/API_KEYS_MIGRATION.md`.

#### Legacy key values

Keys created before 1.1.0 still have a **plaintext copy** of their value in the database
(the key listing reports `hash_only: false`), and so does every backup that includes them.
Remove the copies once clients have run on 1.1.0 for a release cycle:

```bash
php artisan mozia:keys:purge-plaintext       # dry run: counts only, changes nothing
php artisan mozia:keys:purge-plaintext --force \
  --confirm-database=<current database name> --backup=<verified mozia:backup directory>
```

- The dry run is the default. It prints the database it would change and counts; never a
  value.
- Executing needs all three: `--force`, the exact current database name, and a backup that
  `mozia:backup-verify` accepts. Take that backup just before.
- A row is cleared only when its value matches its stored hash; others are kept and
  reported, and the command exits non-zero.
- Keys keep working afterwards. Backups taken before the purge still hold the values: rotate
  any secret key such a backup may have exposed.

#### Request logs from before 1.1.0

Before 1.1.0 the API request log (DevTools → API logs) stored the `X-Mozia-App-Key` header
unredacted, so old rows can hold the values of public keys and of `file_key` and
`webhook_key` keys sent in it. 1.1.0 redacts that header and every `mz_…` value. Old rows
are not rewritten: remove them with [retention](#retention) by setting
`MOZIA_RETENTION_API_REQUEST_LOGS_DAYS` and running
`php artisan mozia:prune --category=api_request_logs`. Rotate a `file_key` or `webhook_key`
that was sent in that header.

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

The records table is partitioned by collection. Since 1.1.0 a queue worker gives each new
collection its own partition; a collection without one keeps working from the default
partition. Creating a partition briefly locks the records table: it waits at most 3 seconds
for the lock and retries later if the table is busy.

- Collections created before 1.1.0 stay in the default partition. Core does not move them.
- `php artisan mozia:deployment-check` reports `partitions`: `OK`, or `WARN` with the number
  of collections without their own partition (the exit code stays 0).
- Deleting a collection removes its records but leaves its empty partition table.
- Do not create or drop partitions by hand: dropping one waits behind any open query on the
  records table.
