# Runbook: app keys after upgrading to Core 1.1.0

For an operator upgrading an existing installation from Core 1.0.x. Core 1.1.0 stores the app
keys it issues as a **hash only** and shows each value once. Keys created before the upgrade keep
working, but the database still holds a **plaintext copy** of each of their values until you
remove those copies with `mozia:keys:purge-plaintext`. This runbook covers the upgrade, that
cleanup, and the request-log rows from before 1.1.0.

Nothing here runs by itself. The migration is additive; the cleanup is owner-run.

## What the migration does

`2026_11_26_000001_store_app_keys_as_hash_with_hint`:

1. Adds `app_keys.key_hint` (nullable): the fingerprint shown in listings, the type prefix and
   the last four characters (`mz_rest_…9c1e`).
2. Makes `app_keys.key_value` nullable. New keys leave it empty.
3. For rows that hold a plaintext value, fills `key_hint`, and fills `key_hash` where it was
   empty.

It changes nothing else: ids, app, type, name, scopes, expiry and revocation stay as they were.
No key is rotated, revoked, deleted or cleared, and every existing key keeps authenticating
(keys are looked up by hash, with a fallback for rows that only have a plaintext value).

**Rollback** works only while no hash-only key exists. Once Core 1.1.0 has issued a key, rolling
back refuses with "Cannot roll back: some app keys are stored as a hash only. Restore the
database from the backup taken before this migration." A hash cannot be turned back into a
value. Core's destructive-command guard also blocks `migrate:rollback` outside `local` and
`testing`.

## Upgrade

1. **Back up:** `php artisan down`, `php artisan mozia:backup <dir>`, then
   `php artisan mozia:backup-verify <backup>`; both must succeed. Keep the `APP_KEY` in its
   separate secrets backup ([BACKUP_RESTORE.md](BACKUP_RESTORE.md)).
2. **Deploy** the 1.1.0 code or image.
3. **Migrate:** `php artisan migrate --force`, then `php artisan queue:restart` and
   `php artisan up`.
4. **Verify:**
   - `php artisan mozia:deployment-check` passes;
   - one existing key still authenticates, for example
     `curl -H "X-Mozia-App-Key: $KEY" -H 'Accept: application/json' "$URL/api/apps/<id>/collections"`
     answers `200`;
   - **Settings → Security & Keys** lists every key with a fingerprint. Keys from before the
     upgrade are reported with `hash_only: false` by the API.
5. **Do not purge yet.** Let clients run on the new version for at least one release cycle.

After the upgrade, new apps get one public **Default client key** and no other key unless asked
for, and key listings need `keys.manage`. Keys created by Core 1.0.x, including the set of eight
it issued with every app, stay until you revoke them. Revoke the ones you do not use.

## Removing the plaintext copies

```bash
php artisan mozia:keys:purge-plaintext            # dry run: counts only, changes nothing
```

The dry run prints the environment, connection, host and database name, then counts: all keys,
keys already hash-only, keys with a plaintext value, how many of those can be cleared (their
stored hash matches), and how many are kept for attention (hash missing or wrong). It never
prints a value, hash or fingerprint. It exits non-zero when any row needs attention.

To clear the values, take a new verified backup first, then:

```bash
php artisan mozia:keys:purge-plaintext --force \
  --confirm-database=<exact current database name> \
  --backup=<the mozia:backup directory you just verified>
```

- `--force` alone refuses: `--confirm-database` must name the current database exactly, and
  `--backup` must be a directory that `mozia:backup-verify` accepts. Without
  `--no-interaction` it also asks for confirmation.
- Each row's value is checked against its hash before it is cleared. Rows whose hash is missing
  or does not match are **left untouched** and reported, and the command exits non-zero.
- It works in chunks of 500, each in its own transaction. Running it again is safe.

Keys keep working afterwards, because authentication uses the hash. What is lost is reading a
value back out of the database, which the Dashboard never offered.

**Backups taken before the purge still contain the plaintext values**, and so does every copy of
them. The purge cannot reach them. If such a backup may have been exposed, rotate the secret keys
it contains; expire or delete old backups according to your retention policy.

**When:** after step 4 of the upgrade has held for a release cycle, and before you make the
installation public, if you can.

## Request logs from before 1.1.0

The DevTools API request log (`api_request_logs`) of Core 1.0.x redacted the `X-Mozia-Api-Key`
header and master, REST and admin key values, but not the `X-Mozia-App-Key` header. Rows written
before the upgrade can therefore hold the values of public keys, and of `file_key` and
`webhook_key` keys, sent in that header. Core 1.1.0 redacts the header and every `mz_…` value.

Core has no command that rewrites old log rows. Remove them with retention
([RETENTION.md](RETENTION.md)): set `MOZIA_RETENTION_API_REQUEST_LOGS_DAYS` in the
installation's environment to a period shorter than the time since the upgrade (for example
`7`, which deletes rows older than 7 days), then:

```bash
php artisan mozia:prune --category=api_request_logs --dry-run   # counts only
php artisan mozia:prune --category=api_request_logs             # asks before deleting
```

Keep the setting, and `MOZIA_RETENTION_SCHEDULE=true`, if you want old rows removed every day.
Backups keep the rows they were taken with. If a `file_key` or `webhook_key` was sent in
`X-Mozia-App-Key` before the upgrade, rotate it.

## Later (not in 1.1.0)

A later release can remove the plaintext fallback and then the `key_value` column. It needs this
query to return `0` on every installation:

```sql
select count(*) from app_keys where key_hash is null or key_value is not null;
```

## Recovery

- **Lost value of a key:** rotate it (**Settings → Security & Keys → Rotate**, or
  `POST /api/apps/{app}/keys/{key}/regenerate`). The new value is shown once.
- **Failed migration:** restore the backup from step 1 into a new, empty database.
