# Mozia Core 1.2.0 release notes (DRAFT, not qualified)

> **DRAFT. Not released and not qualified.** These notes describe the planned 1.2.0. Nothing
> here is supported until 1.2.0 is released with the qualification summary below filled in.
> Until then **Core 1.1.2 is the current release, and PostgreSQL 16 is the only supported
> database engine.** Statements below about MySQL and MariaDB describe what 1.2.0 is built to
> do, not a qualified result.

<!-- QUALIFICATION SUMMARY: pending. Nothing below has been qualified. Replace this comment, in the style of the 1.1.2 notes, with the results and pipeline ids once they exist. Planned matrix (owner decision): the backend suite on all 8 combinations (PostgreSQL 16, MySQL 8.4, MariaDB 10.11, MariaDB 11.4, each on PHP 8.2 and 8.4); the engine-dependent extended gates on PHP 8.4 only for MySQL and MariaDB, and on both PHP versions for PostgreSQL; the Mozia Examples security suite. Record no result that has not run. -->

<!-- SEMVER REVIEW: pending. D1–D4 and Q11 (PGC-1..9) change PostgreSQL behaviour for existing installations. The owner is asked whether "1.2.0" represents these changes fairly. Remove this comment once decided. -->

**Before you upgrade, read these:**

- **Upgrading an existing PostgreSQL installation changes some answers on purpose.** Search,
  role grants in record ACLs, `$regex`, string ordering and record JSON shapes behave
  differently: see [Behaviour changes on PostgreSQL](#behaviour-changes-on-postgresql).
- **The legacy ACL audit still comes first** for installations that have run 1.1.0 or
  earlier ([UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading)).
- **The upgrade rebuilds the text field indexes** of every collection field with
  `indexed: true`, which blocks writes to `records` while each index builds. Plan a
  maintenance window ([Upgrading a PostgreSQL installation](#upgrading-a-postgresql-installation)).
- **MySQL 8.4 and MariaDB 10.11 and 11.4 are for fresh installations only.** An existing
  installation running on MySQL or MariaDB, which no release ever supported, cannot be
  migrated to 1.2.0 ([Database engines](#database-engines)).
- **Records stored as a top-level JSON list** before 1.2.0 are served as objects but are
  not found by search or field filters until they are converted
  ([Legacy list-shaped records](#legacy-list-shaped-records)).

## Database engines

1.2.0 is built to run on four engines. Each line becomes supported only when the
qualification summary records it.

| Engine | Versions | Status in this draft |
|---|---|---|
| PostgreSQL | 16 | supported since 1.0; 1.2.0 not yet qualified |
| MySQL | 8.4.x | **not qualified**; fresh installations only |
| MariaDB | 10.11.x, 11.4.x | **not qualified**; fresh installations only |

**Fresh installations only on MySQL and MariaDB.** Core never supported MySQL or MariaDB
before 1.2.0. An installation that was run on one of them anyway is not migrated: 1.2.0 does
not convert its tables, columns or data, and running 1.2.0 against it is not supported.
Install fresh and move the data through the API.

### Requirements on MySQL and MariaDB

Use `DB_CONNECTION=mysql` for MySQL and `DB_CONNECTION=mariadb` for MariaDB;
`mozia:deployment-check` warns when the `mysql` driver points at a MariaDB server.

**Session settings Core applies.** Core sets these on every connection of its `mysql` and
`mariadb` drivers, so the server needs no configuration for them. Overriding them through
`DB_COLLATION`, `DB_ISOLATION_LEVEL`, `DB_TIMEZONE`, `DB_STRICT` or `DB_ENGINE` to other values
fails `mozia:deployment-check`.

| Setting | MySQL 8.4 | MariaDB 10.11 / 11.4 |
|---|---|---|
| Character set | `utf8mb4` | `utf8mb4` |
| Collation, session and every Core table | `utf8mb4_0900_bin` (binary, NO PAD) | `utf8mb4_nopad_bin` (`utf8mb4_bin` pads and is refused) |
| Transaction isolation | `READ COMMITTED` | `READ COMMITTED` |
| Session time zone | `+00:00` (UTC) | `+00:00` (UTC) |
| SQL mode | strict (`STRICT_TRANS_TABLES`) | strict |
| Storage engine of new tables | InnoDB | InnoDB |

**Server prerequisites.** These are server settings, checked by `mozia:deployment-check`:

| Setting | Required | deployment-check |
|---|---|---|
| Server version | MySQL 8.4.x; MariaDB 10.11.x or 11.4.x | FAIL in production on another series (WARN elsewhere) |
| Storage engine | every Core table InnoDB | FAIL |
| Binary log | off, or `binlog_format` `ROW` or `MIXED` | FAIL |
| `max_sort_length` | 1024 or more (the server default) | FAIL (`database_sort_length`): below 1024, paging through long strings can skip or repeat records |
| Timestamp columns | no `TIMESTAMP` column in Core tables (Core creates `DATETIME`) | FAIL |
| Composite key | `records(collection_id, app_id)` foreign key present | FAIL |

### What differs between engines

These are capability differences, reported by `mozia:deployment-check` and, for signed-in
Dashboard users, in the Dashboard. They are not defects.

| Capability | PostgreSQL | MySQL / MariaDB |
|---|---|---|
| Per-collection partitions of `records` | yes | **no**: records stay in one table (deployment-check INFO) |
| `indexed: true` on a schema field | builds an index | **accepted and stored, not applied**: queries work without an index (deployment-check INFO, notice in the schema editor) |
| Timestamp columns | `timestamp` | `DATETIME`, in UTC (no 2038 limit) |
| Ordering of strings longer than 1024 bytes | whole string | strings equal over their first 1024 bytes are ordered by id |
| Object key order in stored `data` | sorted | MySQL sorts; MariaDB keeps insertion order. Clients must not depend on key order on any engine |
| Backup client | `pg_dump` (in the Docker image) | MySQL 8.4: the official Oracle client, outside the image ([Backups](#backups-on-mysql-84)); MariaDB: `mariadb-dump` (in the image) |

The engine name and its capabilities are shown to every signed-in Dashboard user; no public
API reports them.

### Backups on MySQL 8.4

The Docker image is Alpine-based and cannot run Oracle's MySQL 8.4 client, so `mozia:backup`
inside the image refuses on MySQL 8.4 and names two routes:

- **Host and VM installations (glibc):** set `MOZIA_MYSQL_BIN_DIR` to the directory of the
  Oracle `mysqldump` and `mysql` clients, or put them on `PATH`, and run the usual commands.
  Core refuses a missing, older or unrunnable client, and a MariaDB client.
- **Docker deployments:** a sidecar container from the official `mysql:8.4.13` image (any
  8.4.x from 8.4.3 on also works) makes the dump and restores the database; Core adopts the
  dump with
  `mozia:backup --database-dump=<file>` and finishes a restore with
  `mozia:restore --database-restored-externally`, checking each step
  ([BACKUP_RESTORE.md](BACKUP_RESTORE.md#mysql-84-from-a-sidecar-or-another-host)).
  - **Window token.** On MySQL and MariaDB, `php artisan down` records a window with a random
    token in the new `maintenance_windows` table (PostgreSQL writes nothing). A dump is
    adopted only if it holds the current window's token, which proves it began after
    `down`, whatever the client's time zone.
  - **Required dump options:** `--single-transaction` (the proof relies on it),
    `--skip-add-drop-table`, one database by name (never `--databases`), and no
    `--no-data`, `--where`, `--ignore-table` or `--skip-dump-date`.
  - **Run `down` only after the 1.2.0 migrations**; before them no window is recorded and
    the dump is refused. Run `down` once per backup: running it again issues a new token
    and invalidates dumps taken earlier in that window. Wait a few seconds after `down`
    for in-flight requests before dumping.
  - **After a restore**, adopted dumps are refused until `php artisan up` and then
    `php artisan down`: the restore closes the windows the source had open.
  - **UTC is required** for the dump client (`TZ=UTC` if it is not the official image):
    secondary checks refuse a completion time before the window or more than 5 minutes
    ahead of now (UTC), with a message to use `TZ=UTC`.
  - Restore into an empty database with the official client (`mysql` 8.4.3 or newer),
    using `--binary-mode --system-command=OFF`, so the client runs none of its own commands
    (such as `\!`) found in the dump, `--default-character-set=utf8mb4`, and the
    `--init-command` that sets `NAMES utf8mb4` and
    pins `sql_mode`, as Core's own restore does; this keeps a server that ignores the
    character-set handshake, or defaults to `NO_BACKSLASH_ESCAPES`, from reading the dump's
    strings differently from Core's inspection. The option file's password must not contain
    `"` or `\`.

The database user needs `ALL` on the Mozia database; no `PROCESS` privilege.

MariaDB backs up with `mariadb-dump` of the server's series or newer
(`MOZIA_MARIADB_BIN_DIR`, or `PATH`). The Docker image ships a MariaDB 11.4 or newer client,
which serves both 10.11 and 11.4 servers. PostgreSQL is unchanged.

### Backup and restore on MySQL and MariaDB

Details: [BACKUP_RESTORE.md](BACKUP_RESTORE.md#mysql-and-mariadb-core-120-not-qualified).

- **Maintenance mode only:** `mozia:backup --online` is refused on MySQL and MariaDB. During
  the backup window, stop queue workers and the scheduler, or make sure none runs with
  `--force` or `evenInMaintenanceMode`, so that nothing writes.
- **Not atomic:** a failed or interrupted restore can leave partial data. Drop and recreate
  the target database, empty, and restore again; `mozia:restore` never drops anything.
- **Same engine only, and not into an older server series.** Manifests from before 1.2.0
  count as PostgreSQL.
- **Dumps are inspected in full.** Core refuses a dump containing `USE`, `CREATE` or `DROP`
  `DATABASE`/`SCHEMA`, or `DROP TABLE` (also inside `/*!…*/` comments), one that does not
  create exactly this database's tables, a table without a data section, and row counts that
  differ from a consistent snapshot taken with the dump. Every line must read, as MySQL would
  read it, as complete statements: a `"`, `#` or backslash outside a string, or any comment
  other than a complete one-line `/*!…*/` executable comment, is refused, so hand-edited
  dumps are refused. Only the exact `SET` lines the official clients write are accepted; a
  `SET` such as `SQL_MODE='NO_BACKSLASH_ESCAPES'` or another character set is refused. The accepted line forms come from the official clients' documented
  output and are confirmed by the first qualification runs; an unrecognised line is refused,
  never accepted. Core's own dump uses `--skip-add-drop-table` and never `--databases`.
- **The restore client runs no client commands.** `mozia:restore` runs it with
  `--binary-mode` plus `--system-command=OFF` (MySQL) or `--sandbox` (MariaDB), and refuses,
  naming the option and the minimum version, a client whose `--help` lacks one: MySQL needs
  `mysql` 8.4.3 or newer, MariaDB a client from 10.11.8 (10.11 line) or 11.4.2 (11.4 line)
  or newer. There is no override; install a newer client. The Docker image's MariaDB client
  is checked at build time.
- **Row counts are checked on restore.** The manifest records each table's row count, and
  `mozia:restore` refuses a restored database that does not hold them.
- **`mozia:backup-verify`** refuses a truncated MySQL or MariaDB dump.
- **The manifest** records the engine, the server and client versions, and whether the dump
  was made by Core or adopted from outside.
- **`mozia:deployment-check`** gains a `backup_tool` line on every engine, PostgreSQL
  included: OK with the client and version, or WARN with the reason a backup would be
  refused; never FAIL. On PostgreSQL it warns when `pg_dump` is older than the server.

## Behaviour changes on PostgreSQL

These apply to every engine. On PostgreSQL they change answers an existing installation
gave on 1.1.2. Each was decided so that all four engines answer alike.

### Search matches field names and string values (PGC-1)

Search used to match the term against the JSON text of a record's visible `data`. It now
matches a **literal, case-insensitive substring** of:

- the name of a top-level key of `data` visible to the caller; or
- a JSON **string** value at any depth under such a key.

Numbers, booleans and `null`, nested key names, JSON punctuation and text spanning two fields
no longer match. A record whose `data` is not an object matches nothing.

| Record `data` | Term | 1.1.2 | 1.2.0 |
|---|---|---|---|
| `{"count": 42}` | `42` | match | no match (a number) |
| `{"count": 42}` | `count` | match | match (a top-level name) |
| `{"meta": {"tag": "red"}}` | `tag` | match | no match (a nested name) |
| `{"meta": {"tag": "red"}}` | `red` | match | match |
| `{"a": "x", "b": "y"}` | `x", "b` | match | no match (spans fields) |

**What is guaranteed on every engine:** case-insensitive matching of **case pairs** (simple
lowercase mapping, one code point to one) in Basic Latin, Latin-1 Supplement, Latin
Extended-A, Greek and Coptic, and Cyrillic. Caseless scripts and emoji match literally.
Matching is accent-sensitive.

**Not guaranteed, and different between engines:**

| Characters | PostgreSQL | MySQL / MariaDB |
|---|---|---|
| Fullwidth letters (`Ａ` vs `A`) and compatibility forms (`ª º ¹ ² ³ µ`) | distinct | can match their base letters |
| Zero-width and other default-ignorable characters (ZWJ, soft hyphen) | literal: they must be in the term | ignored |
| `ß` vs `ss`, `Œ` vs `OE` (expansions) | distinct | can match |
| Precomposed `é` vs `e` + combining accent | distinct (no normalisation) | to be confirmed by the engine probes |
| `ß`/`ẞ`, Turkic `İ`/`ı`, Greek final sigma, titlecase digraphs, mappings changed after Unicode 9.0 | engine-dependent | engine-dependent |

The PostgreSQL behaviour in this table is PostgreSQL-only; do not rely on it if your
installation may move to MySQL or MariaDB.

<!-- PGC-1/PGC-7 WORDING, pending PRB-24. Keep exactly one of the two paragraphs below when the probe result is known, and adjust the PGC-7 section and upgrade step 4 to match.
(A) No ICU (current code): On PostgreSQL, Unicode case-insensitive search needs a database created with a UTF-8 `LC_CTYPE` (not `C` or `POSIX`) or with the ICU locale provider. ICU merely installed on the server does not count. `mozia:deployment-check` reports `database_unicode` as OK in those cases and WARN otherwise; with a `C` or `POSIX` ctype, search folds only ASCII letters (PGC-7).
(B) ICU adopted: On PostgreSQL, case folding uses the ICU root collation (`und-x-icu`) when the server provides it, so it no longer depends on `LC_CTYPE`; `mozia:deployment-check` warns only when neither ICU nor a UTF-8 `LC_CTYPE` is available (PGC-7).
-->
On PostgreSQL, Unicode case-insensitive search needs a database created with a UTF-8
`LC_CTYPE` (not `C` or `POSIX`) or with the ICU locale provider. ICU merely installed on the
server does not count. `mozia:deployment-check` reports `database_unicode` as OK in those
cases and WARN otherwise; with a `C` or `POSIX` ctype, search folds only ASCII letters (PGC-7).

**Migration advice:** to find records by a number or boolean, use a field filter
(`where`) instead of search. Search for top-level names or string values only.

### Role grants in record ACLs are strict (PGC-2)

Role entries in a record ACL (`read.roles`, `write.roles`, `field_access.*.roles`) now match a
Dashboard role slug only when both are the same string:

- `roles: [true]` no longer grants every role;
- numbers never match a slug: `7`, `7.0`, `"07"` and `"0.7e1"` no longer grant the role `"7"`;
- the same strict rule applies to reads, writes and deletes;
- a malformed grant (a scalar `roles`, `read`, `write` or id list) denies that clause instead
  of answering `500`; another clause, for example `public: true`, can still grant. The app
  owner and the record's creator can now read a record whose `read` is a scalar.

**Migration advice:** list role slugs as strings (`"roles": ["editor"]`). Find ACLs that
relied on `true` or numeric role entries before upgrading, and rewrite them.

### `$regex` accepts a portable subset, on strings only (PGC-3)

`$regex` patterns are validated before any SQL. Allowed: literal characters, `\` before one of
`. ^ $ | ( ) [ ] { } * + ? \ / -`, `.`, bracket expressions with literals and the ranges
`0-9`, `a-z`, `A-Z`, `^` and `$`, `|`, groups, and greedy quantifiers `* + ? {m} {m,} {m,n}`
with `n` at most 255. The 256-character limit stays.

Refused with `422`: backreferences (as before), lookaround, lazy and possessive quantifiers,
the escapes `\b \B \y \m \M \d \D \w \W \s \S \A \Z \z`, `\p{..}`, octal and hex escapes,
POSIX classes such as `[[:alpha:]]`, and inline flags such as `(?i)`.

Matching is case-sensitive; `.` matches any character, line terminators included; `^` and `$`
match only at the start and end of the string. `$regex` now matches **JSON strings only**: a
number or boolean no longer matches its text form. Realtime subscription filters use the same
pattern language.

**Migration advice:** replace `\d` with `[0-9]`, `\w` with `[a-zA-Z0-9_]`, `\s` with a space
or an explicit bracket of the characters you need, and `(?i)` with explicit alternatives or
brackets (`[Hh]ello`). Filter numbers with comparison operators instead of `$regex`.

### Strings compare and sort in byte order (PGC-4, PGC-5)

String range comparisons (`$gt`, `$gte`, `$lt`, `$lte`) and ordering by a field use byte
order of the UTF-8 text (PostgreSQL `COLLATE "C"`), on every engine. Uppercase letters sort
before lowercase, and accented letters after ASCII: `["B", "a", "é"]` sorts as `B`, `a`, `é`,
where a locale collation gave `a`, `B`, `é`.

When ordering by a field, numbers come first in numeric order, then strings and booleans in
byte order, then objects, lists, JSON `null` and missing values, by id. Objects and lists no
longer sort among strings by their text. Cursors follow the same order.

Cursor fixes that change PostgreSQL results:

- **Boolean cursor values.** A page ending on a boolean now carries `'true'`/`'false'` as
  its cursor value, as the sort key holds it. It carried `"1"`/`""`, which repeated or skipped
  rows at page edges.
- **Pages ending on an object or list.** The cursor value is now null (the missing group).
  The next page used to be refused with `422 CURSOR_INVALID`.
- **NUL in a query.** A NUL character in a `where` value answers `422` under `errors.where`,
  and a cursor value containing NUL is refused as `CURSOR_INVALID`, before any SQL runs.
  PostgreSQL answered `500`.

**Migration advice:** sort case-insensitively in the client if you need it, or store a
lowercased copy of the field to sort on. Credentials and identities (emails, keys) are not
affected: they keep exact comparison.

### Text field indexes are rebuilt (PGC-6)

Indexes that Core builds for `indexed: true` text fields are rebuilt with `COLLATE "C"` so
they serve the new order. The rebuild happens on upgrade (migration
`2026_12_01_000040`): see [Upgrading a PostgreSQL installation](#upgrading-a-postgresql-installation).

### deployment-check warns about a `C` ctype (PGC-7)

`mozia:deployment-check` has a `database_unicode` line on PostgreSQL. It is OK when the
database was created with a UTF-8 `LC_CTYPE` (not `C` or `POSIX`) or with the ICU locale
provider, and WARN otherwise, because case-insensitive search then folds only ASCII. ICU
merely installed on the server does not make it OK. The fix is a database created with a
UTF-8 ctype or the ICU provider; an existing database's ctype cannot be changed in place.

### Record `data` and `included` are always JSON objects (PGC-8)

The top-level `data` of every record payload is a JSON object, `{}` when empty: REST show,
list items, create and update responses, each `included` entry's `data`, realtime events,
Dashboard pages, and DevTools record views and record versions. `included`, when present, is
always an object keyed by relation field name. On 1.1.2 both could arrive as lists (`[]`
when every field was hidden, or a list when the keys were exactly `"0"` … `"n-1"`). Receipts
still carry no `data`, and `acl` keeps its stored shape (it can be `null` or `[]`).

New writes also **store** top-level `data` as an object, so keys `"0"` … `"n-1"` are fields
that search and field filters see (`where: {"0": …}` matches them). Records stored before
1.2.0 as a top-level list are described under
[Legacy list-shaped records](#legacy-list-shaped-records).

SDKs need no change for this: decoding an object where a list was possible is already
handled, and it removes the top-level list cases that the 1.1.2
[client SDK compatibility](RELEASE_NOTES_1.1.2.md#client-sdk-compatibility) section lists.

### Nested `0`…`n-1` maps and negative zero are canonicalised on write (PGC-9)

Below the top level, a map whose keys are exactly `"0"` … `"n-1"`, **in any order**, is stored,
returned by the write and returned by every later read as the list of its values. On 1.1.2 a
map written out of order (`{"1": "b", "0": "a"}`) came back as an object in the create response
and as a list afterwards. Nested `{}` is still stored as `[]`. `-0.0` is stored as `0.0`.
Integers and floats otherwise keep their type.

**Migration advice:** as before, use keys that are not the sequence `"0"` … `"n-1"` (for
example `"k0"`) when you need an object.

### A NUL character is refused with `422` (PGC-10)

A NUL character (U+0000) answers `422` where PostgreSQL answered `500`, on every engine. The
value is never echoed. A literal six-character `\u0000` text is stored as sent.

| Input | 1.2.0 answer |
|---|---|
| Record `data`, a value or key at any depth, or a field name | `422 VALIDATION_ERROR` on `data.<field>` (or `data` for a field name) |
| Record ACL, a key or value at any depth (`field_access` included) | `422 VALIDATION_ERROR` naming the location |
| A `where` value | `422` under `errors.where` |
| A cursor value | `422 CURSOR_INVALID` |
| Every other validated text input: names, emails, signup and login fields, the search term | `422 VALIDATION_ERROR` on that field |
| The analytics `payload`, and `device_info` on signup, login and session creation | `422 VALIDATION_ERROR`, at any depth |

### Relation delete rules read `0`…`n-1` objects as lists (PGC-11)

A relation field with a stored `on_delete` rule whose stored value is an object with keys
exactly `"0"` … `"n-1"`, in any order (for example `{"1": 12, "0": 7}`, as records written
before 1.2.0 can hold), is now read as the list of ids it represents, on every engine. Deleting a record such a value points at is refused with
`409 RELATION_DELETE_RESTRICTED`, like any other referenced record. On 1.1.2 the check did not
see those ids, and the delete went through, leaving the reference dangling.

**Migration advice:** if a delete that used to succeed now answers `409`, remove the
references or the rule first, as for any restricted delete.

### Unicode spaces in relation values no longer cause a 500 (PGC-12)

A relation value that is a numeric-looking string with Unicode spaces (for example a
non-breaking space around the digits) no longer makes deleting the record it points at answer
`500`. The value is read with an explicit ASCII whitespace rule on every engine, and the
delete gets its normal answer.

## Legacy list-shaped records

A record written on PostgreSQL before 1.2.0 whose top-level `data` is stored as a JSON list
(keys `"0"` … `"n-1"`, or empty) is served as an object, and becomes an object on its next
update. Until then search and field filters do not see its fields: `where: {"0": …}` and a
search for one of its values do not match it. No data is migrated automatically.

To convert such records:

```bash
php artisan mozia:records:canonicalize-shapes            # dry run: counts only
php artisan mozia:records:canonicalize-shapes --apply    # after a backup
```

`--app=<id>` limits it to one app and `--batch=<n>` sets the batch size. It is idempotent and
does not change `updated_at`, version history or realtime. Stored record versions are not
rewritten. `mozia:deployment-check` reports the exact number of such records (a full scan) as
a warning, and names the command.

## Upgrading a PostgreSQL installation

1. **From 1.1.0 or earlier:** run the legacy ACL audit first
   ([UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading)).
2. **Review the behaviour changes** above against your app: search terms, ACL role entries,
   `$regex` patterns and sort expectations.
3. **Back up**, deploy and run `php artisan migrate`. The migration `2026_12_01_000040`
   rebuilds every text field index Core built for `indexed: true`: one `CREATE INDEX` per
   such field, each blocking writes to `records` while it builds. Data is not changed. Run it
   in a maintenance window on a large `records` table.
4. **Run `mozia:deployment-check`.** Expect the ctype warning if it applies (PGC-7), and a
   `record_shapes` count. On a large installation that line scans the whole `records` table
   when there are no legacy rows.
5. **Convert legacy list-shaped records** if the count is not 0
   ([above](#legacy-list-shaped-records)).
6. Do not run `php artisan cache:clear`; re-run `config:cache` and `route:cache` if you use
   them.

## Installing on MySQL or MariaDB

Fresh installations only. Create the database with the settings in
[Requirements on MySQL and MariaDB](#requirements-on-mysql-and-mariadb), set `DB_CONNECTION`
to `mysql` or `mariadb`, run `php artisan migrate`, and run `mozia:deployment-check` before
going live.

- The migration that adds the composite foreign key on `records(collection_id, app_id)`
  refuses to run when existing rows violate it. A fresh installation cannot hit this; it
  also needs a maintenance window on a large InnoDB table.
- Records are not partitioned and `indexed: true` builds no index
  ([What differs between engines](#what-differs-between-engines)).
- Back up MySQL 8.4 as described in [Backups on MySQL 8.4](#backups-on-mysql-84). Run the
  migrations before the first `php artisan down` taken for a backup: the window record that
  an adopted dump must carry lives in a table the migrations create.

## Operations and internals

No behaviour change; listed for operators who read the SQL.

- **Retention pruner (PGI-1).** Each batch now selects the ids to remove, then deletes those
  that are still eligible, in two statements instead of one. A batch removes the same rows
  or fewer, never others. A row that stops being eligible in between is skipped, and a short
  batch ends that app's run early; the rest waits for the next run.
- **Request log (PGI-2).** A NUL in a logged header or body is written as the six characters
  `\u0000`, so logging a refused request no longer fails.
- **Unsupported drivers.** A record listing on an unsupported database driver (for example
  SQLite) answers `500` instead of filtering in PHP. Production installations on such a
  driver are already refused by `mozia:deployment-check`.
- **Legacy ACL audit and principal-separation SQL per engine.** The SQL in
  [UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading) and
  [ACL_PRINCIPAL_SEPARATION.md](ACL_PRINCIPAL_SEPARATION.md) gains MySQL and MariaDB versions
  alongside the PostgreSQL one. Each engine's version is verified per engine in
  qualification; until the qualification summary records an engine, do not rely on its
  version. The audit is needed only on installations that ran 1.1.0 or earlier, which on
  MySQL and MariaDB were never supported.
- **Legacy `users` rewrite keeps existing grants.** The step that rewrites a legacy
  `read.users` ACL entry now adds those ids to an existing `read.app_users` list instead of
  replacing it: existing entries first, then the legacy ones, without duplicates. A record
  that already granted `app_users: [7]` and carried legacy `users: [9]` ends with
  `app_users: [7, 9]`. The step as documented for 1.1.2 left `[9]`, so app user 7 lost
  access; the 1.1.2 documentation is being corrected the same way. When `read.app_users`
  exists but is not a list, the record is left unchanged. This holds on every engine, and the
  MySQL and MariaDB audit step lists exactly the records the PostgreSQL one lists.
- **Security filtering stays in SQL on every engine.** Record ACLs, search membership and
  hidden fields, and the relation reference check run in SQL on each engine;
  `mozia:deployment-check` fails if an engine would fall back to filtering in PHP.

## Client SDKs

1.2.0 needs no SDK change beyond those listed for 1.1.2. Top-level `data` and `included`
are always objects (PGC-8). The write receipt, the `acl` shapes and the error codes are as
in 1.1.2. Fixed Android and Flutter releases for the 1.1.2 changes are still pending release
([1.1.2 client SDK compatibility](RELEASE_NOTES_1.1.2.md#client-sdk-compatibility)).

## Known open issues

The 1.1.2 [known open issues](RELEASE_NOTES_1.1.2.md#known-open-issues) still apply, except
where a section above changes them. In addition:

- **Search case folding beyond case pairs is engine-dependent** (see PGC-1).
- **String ordering on MySQL and MariaDB** uses the first 1024 bytes of each string.
- **`indexed: true` builds no index on MySQL and MariaDB**, so large sorted queries are
  slower there.
- **MySQL 8.4 backups need the Oracle client outside the Docker image.**
