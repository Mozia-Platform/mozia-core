# Records partitions

## What exists

`2026_02_14_000007` made `records` a LIST-partitioned table on `collection_id`, with a
DEFAULT partition, `records_default`. Since Core 1.1.0, each **new** collection gets its own
partition, `records_collection_<id>`, from the queued `CreateCollectionPartition` listener.

How a partition is created (`PartitionManager::createPartition()`):
- The collection id is inlined as an integer:
  `CREATE TABLE IF NOT EXISTS records_collection_<id> PARTITION OF records FOR VALUES IN (<id>)`.
- It runs in a transaction on the application's connection with
  `SET LOCAL lock_timeout = '3s'` and `SET LOCAL statement_timeout = '15s'`.
- If `records_default` already holds rows for the collection, the partition is **not**
  created: the rows stay where they are, readable and writable, and the log says
  `Partition records_collection_<id> not created: records of collection <id> are already in records_default`.
- Any other failure is logged as `Failed to create partition records_collection_<id>: …`
  and the queued listener retries it (3 attempts, 10 s apart). A collection without its own
  partition keeps working from `records_default`.

`php artisan mozia:deployment-check` reports `partitions`:
- `OK` when every collection has its own partition;
- `WARN` with the number of collections that do not (exit code stays 0).

Before 1.1.0 the statement bound the id as a parameter, which PostgreSQL refuses in DDL
(`42P18`), so no partition was ever created and every record is in `records_default`.

## Existing installations

- Collections created before the upgrade to 1.1.0 keep their records in `records_default`.
  Core does not move them, and `mozia:deployment-check` reports them as `WARN`.
- Giving such a collection its own partition is a data migration (create the partition from
  a copy, then move rows in batches with a lock timeout, in a maintenance window). No
  command for it exists yet; do not attempt it by hand on a live installation.

## Locking

`CREATE TABLE … PARTITION OF records` takes an `ACCESS EXCLUSIVE` lock on `records` and
scans `records_default` to prove it holds no rows for the new id. While the statement waits
for the lock, other queries on `records` queue behind it.

- Measured in the 1.1.0 qualification (PostgreSQL 16, CI hardware): with another session
  holding a lock on `records`, creation gave up after about 3 s with `failed`, and a record
  read queued behind it waited about 3 s. Next to 500,000 rows in `records_default`,
  creation took about 0.1 s.
- On a busy installation, creating a collection can therefore pause record traffic for up
  to the 3 s lock timeout (15 s statement limit). The listener retries instead of waiting
  longer.

## Deleting a collection

Deleting a collection removes its records (REL-07A cascade). Its now-empty partition table
is **not** dropped: `DROP TABLE records_collection_<id>` needs the same lock on `records`.

- Measured on PostgreSQL 18: the drop waits behind any open query on `records`, and timed
  out after 2 s against one open read.
- `ALTER TABLE … DETACH PARTITION … CONCURRENTLY` is not available: PostgreSQL refuses it
  while a DEFAULT partition exists.
- With no contention the drop is instant, and other partitions are unaffected once the
  lock is granted.

Empty partitions are harmless. A cleanup would be an operator command (not implemented)
that drops one empty partition at a time with `SET lock_timeout = '2s'`, retries with
backoff, and never runs from a request or automatically. Candidates:

```sql
SELECT c.relname
FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
WHERE i.inhparent = 'records'::regclass
  AND c.relname ~ '^records_collection_[0-9]+$'
  AND NOT EXISTS (SELECT 1 FROM collections k
                  WHERE k.id = substring(c.relname FROM '([0-9]+)$')::bigint)
  AND NOT EXISTS (SELECT 1 FROM records r
                  WHERE r.collection_id = substring(c.relname FROM '([0-9]+)$')::bigint);
```

## Backups

`pg_dump` captures the partitions as they are, and `mozia:restore` recreates them. The 1.1.0
qualification restored a database with per-collection partitions and compared every table
and partition.
