# Records partitions: state and design proposal (REL-08)

## What exists

`2026_02_14_000007` made `records` a LIST-partitioned table on `collection_id`, with a
DEFAULT partition, `records_default`. `PartitionManager` was meant to give each collection
its own partition (`records_collection_<id>`), from the queued `CreateCollectionPartition`
listener and `syncPartitions()`.

**It never succeeds.** `createPartition()` runs
`CREATE TABLE … PARTITION OF records FOR VALUES IN (?)` with a bound parameter. PostgreSQL
rejects parameters in DDL (`42P18 could not determine data type of parameter $1`), the
method catches the exception and logs a warning, and every record stays in
`records_default`. This was measured in REL-08 on PostgreSQL 18; the log line is
`Failed to create partition records_collection_N`.

Consequences today:
- No empty per-collection partitions accumulate. Deleting a collection removes its rows
  from `records_default` (REL-07A cascade), and no partition needs cleanup.
- Partitioning gives no per-collection pruning benefit; queries rely on the
  `(collection_id, created_at)` and `(app_id, collection_id)` indexes.
- Backups and restores contain exactly the partitions that exist, normally only
  `records_default`.

## Why "just fix the parameter" is not a REL-08 change

Making `createPartition()` work changes runtime behaviour and locking:

- `CREATE TABLE … PARTITION OF records FOR VALUES IN (n)` must check that `records_default`
  holds no rows for `n`, and takes a strong lock on `records` while it does. For a new
  collection the default partition has no such rows, but the scan and the lock still
  happen on every collection creation, from a queue worker.
- For an **existing** collection, the rows sit in `records_default`, and creating its
  partition **fails** until they are moved. That is a data migration per collection.
- Removing a partition later, after its collection is deleted, needs a lock on `records`:
  - Measured on PostgreSQL 18: `DROP TABLE records_collection_n` **waits behind any open
    query on `records`**, and timed out after 2 s against one open read.
  - `ALTER TABLE … DETACH PARTITION … CONCURRENTLY` **is not available**: PostgreSQL
    refuses it while a DEFAULT partition exists.
  - With no contention the drop was instant, and reads and writes on other partitions
    were unaffected once the lock was granted.

## Proposal (for owner review; not implemented)

1. **Decide whether per-collection partitions are wanted at all for 1.0.**
   - Recommended: no. Remove the dead path (the listener and `syncPartitions()` call)
     rather than activate it, and document `records` as one partition plus indexes.
     Revisit with measurements once a deployment has collections large enough to
     benefit.
2. If they are wanted:
   - Fix the DDL with a validated integer literal, not a binding.
   - Create partitions only for new, empty collections.
   - Add an operator command that moves an existing collection out of `records_default` in
     a maintenance window: create the partition from a copy, then move rows in batches,
     with a lock timeout.
3. **Cleanup of empty partitions** (only relevant after step 2): a read-only report plus an
   operator command that, per partition:
   - runs `SET lock_timeout = '2s'` and drops the empty partition;
   - retries with backoff, and gives up after N attempts;
   - never runs from a request or automatically.

   Identify candidates with:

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

   Because the lock queues behind running queries and blocks new ones while waiting, the
   timeout is what keeps a cleanup from stalling the API.
4. **Backups:** `pg_dump` captures partitions as they are. A restored database has the same
   partitions; cleanup can run on either side. No change to `mozia:backup` is needed.

Evidence: `release-readiness-01/evidence/rel08/partitions-pg18.txt`.
