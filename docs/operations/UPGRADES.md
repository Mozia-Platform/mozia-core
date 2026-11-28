# Upgrades and their limits

## What Core 1.0 supports

**Core 1.0 is qualified for fresh installations.** Upgrading an installation of a pre-1.0
build (alpha or release candidate) to 1.0 is **possible** with the procedure below. It
has been rehearsed on disposable PostgreSQL 18 databases, but it is **not certified**: it
has not run on PostgreSQL 16, and pre-1.0 data can hold states 1.0 refuses, such as
orphaned records. Whether 1.0 also commits to supporting such upgrades is an owner
decision (D-01). Until it is made, treat an upgrade as a migration project with a tested
backup, not a routine deploy.

Downgrades are not supported. Restore the backup taken before the upgrade instead.

## Procedure

1. Read the release notes for migrations that take locks (below).
2. `php artisan down`, stop or pause the workers, then `php artisan mozia:backup …` and
   `mozia:backup-verify` ([BACKUP_RESTORE.md](BACKUP_RESTORE.md)). Copy the backup off the
   host.
3. Deploy the new code. Then:
   - `php artisan migrate --force`;
   - `php artisan queue:restart`;
   - `php artisan mozia:deployment-check`;
   - `php artisan up`.
4. If `migrate` refuses, nothing it refused has been applied. Read its message, and do not
   bring the installation up on a half-migrated schema: either resolve the issue and run
   `migrate` again, or restore the step-2 backup into a new empty database.

## Migrations with operational impact

### `2026_11_09_000001` — records foreign keys (REL-07A)

The migration restores the keys PostgreSQL lost when `records` was partitioned:
`app_id`→apps, `(collection_id, app_id)`→collections, and `created_by`→app_users.

- **It refuses over existing orphans and changes nothing.** That covers records whose
  collection was deleted while the keys were missing, or that name another app's
  collection. `php artisan mozia:records-orphans` lists their ids. Decide per group, after a
  backup, whether to delete those records or move them into an existing collection of the
  same app; apply that yourself, and run `migrate` again. Nothing deletes them
  automatically.
- **Locking:** adding each key validates all of `records` under a lock that blocks writes
  (SHARE ROW EXCLUSIVE). In the REL-08 rehearsal, on PostgreSQL 18 with a local SSD:
  - 600,010 records (311 MB) took **0.69 s**;
  - the whole `migrate` took 1.38 s;
  - one unique key was also added on `collections`.
  
  Time grows roughly with table size and disk speed. Rehearse on a copy of production-sized
  data to size the window, and run it with writes stopped.
- After the upgrade, deleting a collection deletes its records in the database (`ON DELETE
  CASCADE`, as originally declared). Record version history is kept.

### `2026_11_26_000001` — app keys stored as a hash (1.1.0)

Additive: adds the key fingerprint, makes the plaintext column nullable, and keeps every
existing key working. Rollback refuses once a hash-only key exists. Keys created before the
upgrade keep a plaintext copy until the owner runs `mozia:keys:purge-plaintext`. Procedure,
cleanup and old request logs: [API_KEYS_MIGRATION.md](API_KEYS_MIGRATION.md).

### Partitioning

`records` is LIST-partitioned by collection. Up to 1.0 every record is in
`records_default`. From 1.1.0, collections created after the upgrade get their own
partition; existing collections stay in `records_default` and keep working, and
`mozia:deployment-check` reports them as `WARN` (see [PARTITIONS.md](PARTITIONS.md)). No
partition maintenance is needed for an upgrade.

## Upgrading to 1.1.1

From 1.1.0, 1.1.1 adds **no migrations** and changes no dependencies. Follow the procedure
above; `migrate` reports nothing to run. What changes is behaviour and configuration
(full list: [RELEASE_NOTES_1.1.1.md](RELEASE_NOTES_1.1.1.md)).

Before deploying:

- **Settings.** Add `MOZIA_RATE_LIMIT_APP_REQUESTS` (6000),
  `MOZIA_RATE_LIMIT_UNAUTHENTICATED_REQUESTS` (60), `MOZIA_RATE_LIMIT_IPV6_PREFIX` (64) and
  `MOZIA_RECORDS_RELATION_REQUIRE_READABLE` (true) to `.env` if you keep it in step with
  `.env.example`. Unset, each takes that default.
- **`MOZIA_RATE_LIMIT_SDK_REQUESTS` now counts per user or key**, not per app. If you
  raised it to give a whole app room, lower it towards a per-user figure and put the
  app-wide figure in `MOZIA_RATE_LIMIT_APP_REQUESTS` ([RATE_LIMITS.md](RATE_LIMITS.md)).
- **Behind a load balancer or CDN, set `TRUSTED_PROXIES`.** Failed-authentication and
  public-key limits are keyed by client address; without it, all those callers share the
  proxy's bucket.
- **`MOZIA_REALTIME_EVENT_DEDUP_TTL` now defaults to 300 seconds** (was 5). If you set it
  explicitly, keep it above the realtime queue's `retry_after` plus 30 seconds.
- **Cache store.** Rate-limit counters and realtime delivery claims use `CACHE_STORE`.
  Use Redis on internet-facing or multi-host installations.

After deploying:

- `php artisan config:cache` again if you cache configuration, then
  `php artisan queue:restart`. Realtime jobs queued by 1.1.0 still deliver; they are
  de-duplicated by content instead of by event id.
- **Audit stored ACLs.** App-user records written before 1.1.1 may carry an ACL without a
  reader and stay public to app users. Run the read-only query in
  [ACL_PRINCIPAL_SEPARATION.md](ACL_PRINCIPAL_SEPARATION.md#finding-stored-records) and
  review the rows with each app's owner. Nothing is changed automatically.

Rolling back to 1.1.0 needs no database step: no schema changed. Let the realtime queue
drain first, since its jobs were queued by 1.1.1 code. Rate-limit buckets and realtime
claims are cache entries and start empty either way.

## Restoring an older backup into newer code

`mozia:restore` accepts a backup whose schema is older than the code. It reports how many
migrations are newer, and you run `php artisan migrate`. That is the upgrade path above,
applied to a restored copy, and the same refusals apply. A backup from **newer** code is
refused.
