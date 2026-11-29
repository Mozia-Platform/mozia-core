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

## Upgrading to 1.1.2

From 1.1.1, 1.1.2 adds **no migrations**, changes no dependencies and adds no settings.
Follow the procedure above; `migrate` reports nothing to run. What changes is behaviour
(full list: [RELEASE_NOTES_1.1.2.md](RELEASE_NOTES_1.1.2.md)).

- **From 1.1.0 or earlier:** follow [Upgrading to 1.1.1](#upgrading-to-111) too. The
  [legacy ACL audit](#legacy-acl-audit-required-before-upgrading) stays mandatory for any
  installation that has run 1.1.0 or earlier. An installation whose audit was run and
  recorded on the way to 1.1.1 does not run it again, unless a backup taken before
  remediation has been restored since.
- **No cache action.** Do not run `php artisan cache:clear` for this upgrade. If you cache
  configuration or routes, run `php artisan config:cache` and `php artisan route:cache`
  again after deploying, as for any code change: the rate limits of the search route, the
  analytics export, the payments routes and `rate-limit/config`, and the Dashboard
  password-route throttles, are attached to routes, and a route cache built from 1.1.1
  does not have them.
- **Review relation delete rules before upgrading** (below). Many apps have them, and
  deletes that succeeded on 1.1.1 can now answer `409`.
- **Analytics needs `analytics.read`, ingestion `analytics.write`.** Members of a custom
  role without `analytics.read` can no longer export, list or summarise events or open the
  analytics page; grant it to the roles that need them. App-user sessions are refused. The
  owner and the system roles keep read access. Sending events as a member needs
  `analytics.write` (the owner and the admin role); the editor and viewer roles lose it.
- **Master keys are managed by the owner, the system Admin role and super admins only.**
  Members of a custom role with `keys.manage` and `admin` API keys get `403` for a master
  key, and an expiring key cannot create or rotate a key that outlives it
  ([APP_KEYS.md](../APP_KEYS.md#managing-keys-with-a-key)). Where DevTools are on, the
  same rule decides who sees logged request and response bodies: members of a custom role
  with `keys.manage` get `bodies_withheld: true`. Review the keys an `admin` key
  may have issued ([RELEASE_NOTES_1.1.2.md](RELEASE_NOTES_1.1.2.md#operator-actions)).
- **Writes can answer with a receipt.** A create or update of a record the caller may not
  read returns `readable: false` and no `data`. The Android SDK 1.0.0 does not handle it,
  and the Flutter SDK 1.0.0 fails on list-shaped `data`: check
  [Client SDK compatibility](RELEASE_NOTES_1.1.2.md#client-sdk-compatibility) before
  upgrading.
- **Keys read what they read in 1.1.1.** A non-master key still reads only records with no
  `read` grant, so a backend that reads records created by app users still needs the
  master key ([APP_KEYS.md](../APP_KEYS.md)).

### Relation delete rules (`on_delete`)

**Most apps are affected.** Up to 1.1.1 a relation field could store `on_delete`
(`restrict`, `nullify` or `cascade`), nothing enforced it, and the Dashboard saved
`restrict` on every relation it created. In 1.1.2 **every stored rule is enforced as
restrict**, whatever its value: deleting a record that a live record still references
through a ruled field answers `409 RELATION_DELETE_RESTRICTED`, and deleting a collection is
refused the same way while live records of another collection reference its live records.
`nullify` and `cascade` are never performed: nothing is cleared or deleted for you. The
`409` message names no collection, field or record, so find the rule in your schemas. The
upgrade itself rewrites nothing.

1. **Find the rules.** `GET /api/apps/{app}/collections` (or `…/collections/{id}`) returns
   each relation field with its stored `on_delete`. The Dashboard collection page lists
   them under "Legacy delete rules".
2. **Decide per rule** with the app's owner whether deleting a referenced record should be
   refused. Clients that delete a parent before its children now get `409` until they
   change the order, clear the references, or the rule is removed.
3. **To keep a rule,** do nothing. A schema read back from the API and saved unchanged
   keeps it. While the rule is present you cannot change its value, point the field at
   another collection, rename the field or change its type (`422`); remove the rule first.
   New rules cannot be added.
4. **To remove a rule,** save the collection schema with that field's `on_delete` set to
   `null` or left out (`PUT /api/apps/{app}/collections/{id}`), or choose **Remove rule** in
   the Dashboard schema editor and save. Removing a rule removes the protection: later
   deletes leave the referencing ids in place, as for every relation without a rule.
5. **To delete one protected record,** update or delete the live records that reference it
   first, or remove the rule.

Soft-deleted referencing records and a record's references to itself do not block a
delete. Relations to `app_users` are not enforced. Renaming the target collection detaches
the rules that name it; a schema rollback (`…/migrations/rollback`) can restore a rule from
history, and it is then enforced.

**Performance.** A delete of a record that a rule targets locks that record and checks the
referencing collection's live records; the check cannot use an index, so deleting an
unreferenced target reads the whole referencing collection. A collection delete locks
every live record of the collection before it checks the referencing collections. A write that sets a ruled field locks the target
records it names until it commits. On large referencing collections, remove the rules you
do not need.

## Upgrading to 1.1.1

From 1.1.0, 1.1.1 adds **no migrations** and changes no dependencies. Follow the procedure
above; `migrate` reports nothing to run. What changes is behaviour and configuration
(full list: [RELEASE_NOTES_1.1.1.md](RELEASE_NOTES_1.1.1.md)).

Before deploying:

- **Legacy ACL audit (required).** Run the audit below on the installation's database and
  record the result. If it returns rows, have each app's owner review them and apply only
  the remediation they approve, before or right after the upgrade. Do not upgrade an
  installation whose audit has not been run.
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
- **Re-run the legacy ACL audit** if any app was written to between the audit and the
  upgrade, and after restoring any backup taken before remediation. Nothing is changed
  automatically.

### Legacy ACL audit (required before upgrading)

**What counts as affected.** A record that:
- an **app user** created or updated (`created_by` is set);
- is not deleted;
- has an ACL that names **no reader**: no ACL, JSON `null`, `{}`, or no `read` key (for example
  `write` or `field_access` only), or `read: null`.

Core 1.1.0, 1.1.1 and 1.1.2 treat such a record as public by omission. It is readable by:
- every app user the collection lets read (`app_user_permissions.read`);
- every non-master secret key of the app (`rest_api_key` and the `admin`, `read` and
  `write` API keys), which read exactly the records that carry no `read` grant;
- where the collection grants public-key read (`public_key_permissions.read`), anyone
  holding the app's public client key, without signing in.

Records written by keys or the dashboard without a `read` grant are public by design and
are not part of this audit.

**Limits of the audit:**
- **One block per engine.** Each step has a PostgreSQL block and a MySQL 8.4 / MariaDB
  block. They select and change exactly the same rows; run the one for your engine. The
  `read` test in each is the clause the record listing itself uses on that engine. The
  MySQL/MariaDB blocks compare JSON-function results as `CAST(… AS BINARY)`, because the
  client's default collation differs from that text's; keep the casts.
- **Deleted creators drop out.** `records.created_by` is `ON DELETE SET NULL`. If an app
  user row was deleted directly in SQL (there is no API for it), their records now have
  `created_by` null. They fall outside the `created_by IS NOT NULL` criterion but stay
  public by omission. To review them too, run the count without that condition and decide
  with the owner which rows were meant to be public.
- **Restores bring rows back.** Restoring a backup taken before remediation
  (`mozia:restore`) restores the old ACLs. Re-run the audit after any restore.

**1. Count (read-only)**, per app and collection. PostgreSQL:

```sql
SELECT r.app_id, r.collection_id, count(*) AS public_by_omission
FROM records r
WHERE r.created_by IS NOT NULL
  AND r.deleted_at IS NULL
  AND COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null'
GROUP BY r.app_id, r.collection_id
ORDER BY r.app_id, r.collection_id;
```

MySQL 8.4 and MariaDB:

```sql mysql
SELECT r.app_id, r.collection_id, COUNT(*) AS public_by_omission
FROM records r
WHERE r.created_by IS NOT NULL
  AND r.deleted_at IS NULL
  AND COALESCE(CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."read"')) AS BINARY), 'NULL') = 'NULL'
GROUP BY r.app_id, r.collection_id
ORDER BY r.app_id, r.collection_id;
```

The detail query, one row per record, is in
[ACL_PRINCIPAL_SEPARATION.md](ACL_PRINCIPAL_SEPARATION.md#finding-stored-records).

**Zero rows:** nothing to do. Record the result and upgrade.

**2. Decide with each app's owner.** The data alone cannot tell whether a record was meant to be
public. Signals that it was:
- the collection grants public-key read;
- the content is a shared catalogue.

Per-user content suggests the opposite. For each collection, the owner chooses one of:
- **Keep it public on purpose.** Leave the row as it is, and note the decision. Changing it to
  `read.public: true` keeps it public to app users, but also ends public-key and secret-key
  reads of that row.
- **Make it private to its creator.** Use one of the two options below.

**3a. Remediate through the API** (preferred for small numbers). The record's creator, or the
master key, sets an explicit ACL, for example
`{"read": {"app_users": [<creator>]}, "write": {"app_users": [<creator>]}}`. This keeps record
versions, cache invalidation and realtime events.

**3b. Remediate in bulk with SQL.** Do this only after the owner approves the exact app and
collection list.

1. **Back up first.** Take a full backup (see [BACKUP_RESTORE.md](BACKUP_RESTORE.md)), then save
   the rows to change. `:app_id` and `:approved_collection_ids` are psql variables; with the
   `mysql` or `mariadb` client, type the ids in their place. On MySQL and MariaDB,
   `CREATE TABLE … AS SELECT` commits any open transaction, so run it on its own, before
   step 3. PostgreSQL:
   ```sql
   CREATE TABLE acl_audit_backup_111 AS
   SELECT r.id, r.collection_id, r.app_id, r.acl, now() AS saved_at
   FROM records r
   WHERE r.created_by IS NOT NULL AND r.deleted_at IS NULL
     AND COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null'
     AND r.app_id = :app_id AND r.collection_id IN (:approved_collection_ids);
   ```
   MySQL 8.4 and MariaDB:
   ```sql mysql
   CREATE TABLE acl_audit_backup_111 AS
   SELECT r.id, r.collection_id, r.app_id, r.acl, NOW() AS saved_at
   FROM records r
   WHERE r.created_by IS NOT NULL AND r.deleted_at IS NULL
     AND COALESCE(CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."read"')) AS BINARY), 'NULL') = 'NULL'
     AND r.app_id = :app_id AND r.collection_id IN (:approved_collection_ids);
   ```
2. **Dry run.** Compare `acl` with the proposed value. Nothing is written. PostgreSQL:
   ```sql
   SELECT r.id, r.collection_id, r.acl AS current_acl,
          jsonb_set(CASE WHEN jsonb_typeof(r.acl) = 'object' THEN r.acl ELSE '{}'::jsonb END,
                    '{read}', jsonb_build_object('app_users', jsonb_build_array(r.created_by))) AS proposed_acl
   FROM records r
   JOIN acl_audit_backup_111 b ON b.id = r.id AND b.collection_id = r.collection_id;
   ```
   MySQL 8.4 and MariaDB:
   ```sql mysql
   SELECT r.id, r.collection_id, r.acl AS current_acl,
          JSON_SET(CASE WHEN CAST(JSON_TYPE(r.acl) AS BINARY) = 'OBJECT' THEN r.acl ELSE JSON_OBJECT() END,
                   '$."read"', JSON_OBJECT('app_users', JSON_ARRAY(r.created_by))) AS proposed_acl
   FROM records r
   JOIN acl_audit_backup_111 b ON b.id = r.id AND b.collection_id = r.collection_id;
   ```
3. **Apply**, in one transaction: run `BEGIN;` (`START TRANSACTION;` on MySQL and MariaDB),
   then the statement for your engine, check that the number of rows it reports updated
   matches the dry run, then `COMMIT;` (or `ROLLBACK;` if it does not). PostgreSQL:
   ```sql
   UPDATE records r
   SET acl = jsonb_set(CASE WHEN jsonb_typeof(r.acl) = 'object' THEN r.acl ELSE '{}'::jsonb END,
                       '{read}', jsonb_build_object('app_users', jsonb_build_array(r.created_by)))
   FROM acl_audit_backup_111 b
   WHERE b.id = r.id AND b.collection_id = r.collection_id
     AND COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null';
   ```
   MySQL 8.4 and MariaDB:
   ```sql mysql
   UPDATE records r
   JOIN acl_audit_backup_111 b ON b.id = r.id AND b.collection_id = r.collection_id
   SET r.acl = JSON_SET(CASE WHEN CAST(JSON_TYPE(r.acl) AS BINARY) = 'OBJECT' THEN r.acl ELSE JSON_OBJECT() END,
                        '$."read"', JSON_OBJECT('app_users', JSON_ARRAY(r.created_by)))
   WHERE COALESCE(CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."read"')) AS BINARY), 'NULL') = 'NULL';
   ```
   **Idempotent:** a row that already has a `read` grant is never changed, so running it again
   changes nothing. `write` and `field_access` are kept.
4. **After applying:**
   - **No cache action is needed.** Record reads by app users, public keys, non-master
     secret keys and dashboard members without full access are never served from the
     query cache: their results depend on the ACL, so Core computes them on every request.
     Only results for callers that read every record whatever the ACL (the master key, the
     app owner, a super admin) are cached, for at most 60 seconds, and only on a cache
     store that supports tags. For those callers a listing can show
     the previous `acl` value for up to a minute; which records they see does not change.
   - **Do not run `php artisan cache:clear` for this.** The cache also holds the realtime
     subscription registry, realtime delivery claims and rate-limit counters. Clearing it
     drops live subscriptions, can let an in-flight realtime event be sent twice, and
     resets every rate-limit bucket.
   - Direct SQL bypasses record versions and realtime events. Clients see the change on
     their next query.
5. **Roll back** if needed. PostgreSQL:
   ```sql
   UPDATE records r SET acl = b.acl
   FROM acl_audit_backup_111 b
   WHERE b.id = r.id AND b.collection_id = r.collection_id;
   ```
   MySQL 8.4 and MariaDB:
   ```sql mysql
   UPDATE records r
   JOIN acl_audit_backup_111 b ON b.id = r.id AND b.collection_id = r.collection_id
   SET r.acl = b.acl;
   ```
   Keep `acl_audit_backup_111` until the owner has verified the result and signed off, then
   drop it with `DROP TABLE acl_audit_backup_111;`.

Rolling back to 1.1.0 needs no database step: no schema changed. Let the realtime queue
drain first, since its jobs were queued by 1.1.1 code. Rate-limit buckets and realtime
claims are cache entries and start empty either way.

## Restoring an older backup into newer code

`mozia:restore` accepts a backup whose schema is older than the code. It reports how many
migrations are newer, and you run `php artisan migrate`. That is the upgrade path above,
applied to a restored copy, and the same refusals apply. A backup from **newer** code is
refused.
