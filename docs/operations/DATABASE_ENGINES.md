# Database engines (DRAFT for Core 1.2.0, not qualified)

> **DRAFT. Not qualified.** This page describes Core 1.2.0, which is not released. Until the
> 1.2.0 qualification summary records an engine, **PostgreSQL 16 is the only supported engine**
> (Core 1.1.2) and nothing here about MySQL or MariaDB is a supported configuration.

| Engine | Versions | `DB_CONNECTION` | Status |
|---|---|---|---|
| PostgreSQL | 16 | `pgsql` | supported since 1.0; 1.2.0 not yet qualified |
| MySQL | 8.4.x | `mysql` | **not qualified**; fresh installations only |
| MariaDB | 10.11.x, 11.4.x | `mariadb` | **not qualified**; fresh installations only |

Use `DB_CONNECTION=mariadb` for MariaDB. The `mysql` driver against a MariaDB server is a
`mozia:deployment-check` warning.

## Fresh installations only on MySQL and MariaDB

Core never supported MySQL or MariaDB before 1.2.0. An installation that ran on one of them
anyway is not migrated: 1.2.0 does not convert its tables, columns or data, and running it
against such a database is not supported. Install fresh and move the data through the API.

## PostgreSQL: Unicode search prerequisite

Case-insensitive search folds Unicode letters only when the database was created with a UTF-8
`LC_CTYPE` (for example `en_US.UTF-8`; not `C` or `POSIX`) or with the ICU locale
provider. ICU merely installed on the server does not count. Otherwise search folds only ASCII
letters, and `mozia:deployment-check` reports `database_unicode` as WARN. Choose the ctype or
provider when you create the database; it cannot be changed in place.

## Session settings Core applies (MySQL and MariaDB)

Core sets these on every connection of its `mysql` and `mariadb` drivers, so the server needs
no configuration for them. They can be overridden through the environment, but any other value
fails `mozia:deployment-check`.

| Setting | Environment | MySQL 8.4 | MariaDB 10.11 / 11.4 |
|---|---|---|---|
| Character set | — | `utf8mb4` | `utf8mb4` |
| Collation (session and every Core table) | `DB_COLLATION` | `utf8mb4_0900_bin` | `utf8mb4_nopad_bin` |
| Transaction isolation | `DB_ISOLATION_LEVEL` | `READ COMMITTED` | `READ COMMITTED` |
| Session time zone | `DB_TIMEZONE` | `+00:00` | `+00:00` |
| Strict SQL mode | `DB_STRICT` | on | on |
| Storage engine of new tables | `DB_ENGINE` | InnoDB | InnoDB |

The collations are binary and NO PAD: case, accents and trailing spaces are significant in
keys, emails and other identifiers, exactly as on PostgreSQL. `utf8mb4_bin` pads trailing
spaces and is refused.

## Server prerequisites (MySQL and MariaDB)

| Setting | Required |
|---|---|
| Version | MySQL 8.4.x; MariaDB 10.11.x or 11.4.x |
| Storage engine | InnoDB for every Core table |
| Binary log | off, or `binlog_format` `ROW` or `MIXED` (READ COMMITTED needs it) |
| `max_sort_length` | 1024 or more (the server default) |
| Database user | `ALL` on the Mozia database; `PROCESS` is not needed |

## What differs between engines

Capability differences, not defects. `mozia:deployment-check` reports them, and signed-in
Dashboard users see the engine name and capabilities; no public API reports them.

| Capability | PostgreSQL | MySQL / MariaDB |
|---|---|---|
| Per-collection partitions of `records` | yes | no; records stay in one table |
| `indexed: true` on a schema field | builds an index | accepted and stored, not applied; queries work without an index |
| Timestamp columns | `timestamp` | `DATETIME`, in UTC |
| Ordering strings longer than 1024 bytes | whole string | strings equal over their first 1024 bytes are ordered by id |
| Object key order in stored `data` | sorted | MySQL sorts; MariaDB keeps insertion order. Do not depend on key order |
| Search beyond case pairs (fullwidth letters, zero-width characters, `ß`/`ss`) | kept distinct | can match or be ignored ([release notes](RELEASE_NOTES_1.2.0.md#search-matches-field-names-and-string-values-d1-pgc-1)) |
| Backup client | `pg_dump`, in the image | MariaDB: `mariadb-dump`, in the image; MySQL 8.4: Oracle's client, on the host or in a sidecar ([BACKUP_RESTORE.md](BACKUP_RESTORE.md#mysql-and-mariadb-core-120-not-qualified)) |
| `mozia:backup --online` | yes | no; maintenance mode only |
| Restore | one transaction | not atomic: recreate the database after a failed restore |

Search, record ACLs, hidden fields and the relation reference check run in SQL on every
engine. The query semantics are the same on every engine except where this table says
otherwise ([QUERY_SEMANTICS_CONTRACT.md](QUERY_SEMANTICS_CONTRACT.md)).

## `mozia:deployment-check` engine lines

| Line | Engines | States |
|---|---|---|
| `database` | all | version; FAIL in production on an unsupported series (WARN elsewhere) |
| `database_driver` | MySQL family | WARN when `DB_CONNECTION=mysql` points at MariaDB |
| `database_isolation`, `database_time_zone`, `database_collation`, `database_strict_mode`, `database_storage_engine`, `database_binlog` | MySQL family | FAIL when the session or server does not meet the settings above |
| `database_sort_length` | MySQL family | FAIL when `max_sort_length` is below 1024 |
| `database_temporal_columns` | MySQL family | FAIL when a Core table has a `TIMESTAMP` column |
| `database_composite_key` | MySQL family | FAIL when the `records(collection_id, app_id)` foreign key is missing |
| `database_field_indexes` | MySQL family | INFO: `indexed: true` is not applied |
| `partitions` | all | PostgreSQL: the partition check; MySQL family: INFO, not partitioned |
| `database_unicode` | PostgreSQL | OK when the database was created with a UTF-8 `LC_CTYPE` (not `C`/`POSIX`) or the ICU locale provider; WARN otherwise. ICU merely installed on the server does not count |
| `database_security_paths` | all (shown only when failing) | FAIL in every environment if an engine would filter records in PHP |
| `record_shapes` | all | OK, or WARN with the count of records stored as a top-level list and the command `mozia:records:canonicalize-shapes`; a full scan of `records` |
| `backup_tool` | all | OK with the client and version, or WARN with the reason `mozia:backup` would refuse; never FAIL |

A setting that cannot be read is reported in its failure state. No line shows a driver error
message.
