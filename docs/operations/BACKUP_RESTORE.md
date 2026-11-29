# Backup and restore (Core 1.0)

A Mozia installation is three things, and a backup needs all three:

| Part | Where | Backed up by |
|---|---|---|
| PostgreSQL database | `DB_*` | `php artisan mozia:backup` (`pg_dump`, custom format) |
| MySQL or MariaDB database (Core 1.2.0, **not qualified**) | `DB_*` | `php artisan mozia:backup` (the engine's own dump client); see [MySQL and MariaDB](#mysql-and-mariadb-core-120-not-qualified) |
| Uploaded files | the `local` and `public` disks (`storage/app/private`, `storage/app/public`), or S3-compatible storage | `mozia:backup` for local disks; your provider for S3 |
| `APP_KEY` | `.env` | **you**, in a separate secrets backup (below) |

`.env` holds credentials and is **not** part of a backup archive. Keep a copy of the
non-secret settings with your infrastructure configuration, and the secrets in the secrets
backup.

**A backup is sensitive.** The database dump holds all application data: records and their
version history, file metadata, app users and their data, sessions, request logs.
The file archives hold every uploaded file. On an installation that ran Core 1.0.x, the dump
also holds the **plaintext values of every app key created before 1.1.0**, until
`mozia:keys:purge-plaintext` has run, and request-log rows that can hold app-key values
([API_KEYS_MIGRATION.md](API_KEYS_MIGRATION.md)). A backup taken before the purge keeps those
values for as long as it exists. Never treat a backup as free of credentials: encrypt it,
restrict who can read it, and keep it no longer than your retention policy allows.

## Back up

```bash
php artisan down                              # stop writes: see "Consistency"
php artisan mozia:backup /var/backups/mozia   # creates /var/backups/mozia/mozia-backup-<UTC time>/
php artisan up
php artisan mozia:backup-verify /var/backups/mozia/mozia-backup-<UTC time>
```

A backup directory (mode 0700) contains:

| File | Content |
|---|---|
| `manifest.json` | format, creation time, consistency mode, code commit and `composer.lock` hash, PHP and PostgreSQL versions, the schema's migration list, the `APP_KEY` fingerprint, file counts, and the size and sha256 of every artifact |
| `database.dump` | `pg_dump --format=custom --no-owner --no-privileges` |
| `files-local.tar.gz`, `files-public.tar.gz` | each local disk's root |
| `files.sha256` | the sha256 of every object a `files` row references |
| `SHA256SUMS` | the artifact checksums, for `shasum -a 256 -c SHA256SUMS` |

- The PostgreSQL client tools must be the same major version as the server, or newer. Set
  `MOZIA_PG_BIN_DIR` if they are not on `PATH`. Credentials are passed to `pg_dump` through
  its environment, never on its command line.
- The Docker image built from the repository's `Dockerfile` ships the PostgreSQL 16 client
  tools (`postgresql16-client`: `pg_dump`, `pg_restore`, `psql`; no server). They serve a
  PostgreSQL 16 server; for a newer major, provide matching tools via `MOZIA_PG_BIN_DIR`.
  Run the commands as `www-data` (`docker exec -u www-data ...`) and write backups to a
  mounted volume.
- Files on S3-compatible storage are **not** copied. `mozia:backup` refuses to run while any
  file row points at a non-local disk, unless you pass `--external-object-storage` to
  record that those objects are backed up by your provider (bucket versioning, replication
  or a sync). A database backup without its files is incomplete.
- If a `files` row references an object that is not on disk, the backup is written for
  inspection but marked **incomplete** (exit 1), and `mozia:restore` refuses it.

### Consistency

The database and the files are **not** captured as one atomic snapshot.

- **Database:** `mozia:backup` exports a PostgreSQL snapshot and runs `pg_dump --snapshot`
  on it, so the dump is one consistent point in time. The list of objects that must be in
  the backup (`files.sha256`) is read inside **the same snapshot**, so it matches the dump
  exactly.
- **Files:** archived after the snapshot. With writes stopped (`php artisan down`, the
  default requirement) nothing changes in between.
- **`--online`** (no maintenance mode):
  - An object uploaded after the snapshot is archived but referenced by nothing; it is
    harmless.
  - An object deleted after the snapshot is missing, and the backup is marked incomplete
    rather than silently wrong.
  - Maintenance mode stops HTTP requests only. Queued jobs still run, so stop or pause the
    workers (`php artisan queue:pause`, or stop the supervisor programs) for a fully
    quiescent backup.

### Scheduling

Run it from cron at a quiet hour, with the maintenance window it needs. Keep
`mozia:backup-verify` in the same job, and alert on a non-zero exit. Backups contain user
data and request logs (IP addresses), so retain them for **no longer than your data
retention policy allows**: pruned rows live on in every older backup
([RETENTION.md](RETENTION.md)).

## The `APP_KEY` and its fingerprint

`APP_KEY` encrypts plugin secret settings, Fortify two-factor secrets and recovery codes,
and sessions and cookies. **A database restored under a different key cannot read any of
them**, and nothing can recover that data without the original key.

- The backup records only a **fingerprint**: an HMAC-SHA256 of the key under a fixed
  label, truncated to 96 bits, for example `sha256:c8315f10ad736b093ba3659f`. It reveals
  nothing about the key, and it identifies a mismatch.
  - `mozia:restore` refuses to run under a different key, or with no key.
  - `mozia:deployment-check` reports `encryption: FAIL` when stored secrets do not decrypt.
    That catches a manual `pg_restore` under the wrong key too.
- The fingerprint **cannot** stand in for the key. Keep the key in a **separate,
  access-controlled secrets backup**, such as a password manager vault or your cloud
  secret manager, recorded with the installation name, the fingerprint and the date.
  Never put it in the backup directory, in a ticket, or in a chat.
- **Rotation:** put the old key in `APP_PREVIOUS_KEYS` so existing data still decrypts.
  Take a new backup afterwards: its fingerprint is the new key's. Since 1.1.2 an app whose
  enabled rate-limit plugin configuration no longer decrypts answers `500` to every
  authenticated SDK request; see
  [RATE_LIMITS.md](RATE_LIMITS.md#a-stored-setting-that-no-longer-decrypts).

### Off-device copies (owner action)

`mozia:backup` writes to local disk. To protect against losing the host, copy each verified
backup off the device, encrypted, and keep the key separately:

1. `php artisan mozia:backup-verify <dir>` must pass.
2. Archive and encrypt it with a passphrase or key that is **not** `APP_KEY`, for example
   `tar -C <parent> -cf - <dir> | age -r <recipient> > mozia-backup-<time>.tar.age`, or
   `gpg --symmetric --cipher-algo AES256`.
3. Upload it to storage under your control, in another location or account.
4. Store the decryption key in your secrets manager, next to the `APP_KEY` entry. Losing
   either makes the copy useless.
5. Rehearse a restore from the off-device copy at least once per release.

## Restore

Restore **into a new, empty environment**: an empty PostgreSQL database, empty storage
directories, and the same Mozia version or a newer one. Never restore over an installation
in use.

```bash
# in the target installation, whose .env names the EMPTY database and has the ORIGINAL APP_KEY
php artisan mozia:restore /path/to/mozia-backup-<time>      # asks for confirmation; --yes to skip
php artisan migrate --force                                  # only if it reports newer migrations
php artisan mozia:deployment-check
```

`mozia:restore` decides everything that could stop it **before writing anything**:

1. The manifest and every artifact checksum are verified, and `pg_restore --list` reads the
   archive.
2. The `APP_KEY` fingerprint matches.
3. The code knows every migration in the backup. A backup from a **newer** Mozia is
   refused; an older one is fine, and you run `migrate` afterwards.
4. The target database has no tables, and the target disks have no files.

It then:
- unpacks the files into staging directories and checks every object's sha256;
- restores the database in **one transaction** (`pg_restore --single-transaction
  --exit-on-error`);
- moves the files into place;
- verifies that every file row has its object with the recorded checksum, and that the
  encrypted data decrypts;
- writes `storage/mozia-restore.json`.

Exit 0 means all of that passed; anything else is a failure.

## When a restore fails

| Message begins | State | What to do |
|---|---|---|
| `Backup directory not found`, `manifest.json is missing`, `does not match its checksum`, `is missing from the backup`, `marked incomplete`, `pg_restore --list failed` | nothing written | Use another backup, or the off-device copy. Never edit a manifest to make a backup pass. |
| `APP_KEY is not set` / `does not match the backup` | nothing written | Put the original key in `.env` from the secrets backup. If it is lost, the encrypted data is lost: see below. |
| `newer schema than this code knows` | nothing written | Install the Mozia version the backup came from (`code.commit` in the manifest). |
| `target database is not empty` / `already contains files` | nothing written | Create a new empty database, or empty storage. `mozia:restore` never deletes anything. |
| `File restore check FAILED` | database untouched; staging removed | The archive does not match its file list: use another backup. |
| `Database restore FAILED and was rolled back` (for example `permission denied for schema public`) | target database still empty | Fix the database role (it needs `CREATE` on schema `public`), then run again. |
| `RESTORE INCOMPLETE: … could not be moved into …` | database restored; files verified in `<disk>.mozia-restore-staging` | Move the staged files into the disk root yourself, then run `mozia:deployment-check`. |
| `RESTORE INCOMPLETE: … cannot be decrypted` | database and files restored | Wrong key despite a matching fingerprint should not happen: stop and investigate. Do not start the application. |
| Process killed during `pg_restore` | database empty (one transaction); a staging directory may remain | Run `mozia:restore` again; it reuses the target. |

**Lost `APP_KEY`:** the database and files restore, but plugin secret settings and
two-factor enrolments do not. Generate a new key and restore under it as a deliberate
decision; this needs a supervised manual `pg_restore`, because `mozia:restore` refuses.
Then re-enter each plugin's secrets, and have users re-enrol two-factor authentication.
`mozia:deployment-check` reports the unreadable values until that is done.

## MySQL and MariaDB (Core 1.2.0, not qualified)

> **Not qualified.** This describes Core 1.2.0, which is not released. Until its
> qualification summary records MySQL and MariaDB, PostgreSQL 16 is the only supported
> engine and nothing in this section is a supported procedure.

The commands are the same (`mozia:backup`, `mozia:backup-verify`, `mozia:restore`); what
differs is the client, the consistency rule and how a failed restore behaves.

**Which client.** `mozia:backup` checks the client before it writes anything. The manifest
records the engine, the server version, the client and its version, and whether the dump was
made by Core (`local`) or adopted from outside (`external`, see
[MySQL 8.4 from a sidecar](#mysql-84-from-a-sidecar-or-another-host)).

| Engine | Client | Where Core looks |
|---|---|---|
| PostgreSQL | `pg_dump`, `pg_restore`, `psql` | `MOZIA_PG_BIN_DIR`, then `PATH` (unchanged) |
| MariaDB 10.11 / 11.4 | `mariadb-dump`, `mariadb`, of the server's series or newer; for a restore, a client from 10.11.8 or 11.4.2 or newer | `MOZIA_MARIADB_BIN_DIR`, then `PATH`; the Docker image ships an 11.4 or newer client |
| MySQL 8.4 | Oracle's `mysqldump` and `mysql` 8.4; for a restore, `mysql` 8.4.3 or newer | `MOZIA_MYSQL_BIN_DIR`, then `PATH` |

- A client is used only when its `--version` names the right vendor at the server's series
  or newer. A missing client, an older client, or a MariaDB binary named `mysqldump` is
  refused with what to install.
- **MySQL 8.4 and the Docker image:** the image is Alpine-based and cannot run Oracle's
  client (it ships no binary under a MySQL name), so `mozia:backup` refuses on MySQL 8.4
  inside the image and names the two routes: a host with PHP and the Oracle client
  (`MOZIA_MYSQL_BIN_DIR` or `PATH`, the commands as above with no extra flags), or the
  [sidecar procedure](#mysql-84-from-a-sidecar-or-another-host).
- **MariaDB** needs none of this: the image's `mariadb-dump` is used.
- **Database user:** `ALL` on the Mozia database. No `PROCESS` privilege is needed (the dump
  runs with `--no-tablespaces`).
- Credentials go to the client in a temporary option file (mode 0600, removed afterwards),
  never on the command line. TLS follows the application's own connection: with
  `MYSQL_ATTR_SSL_CA` set, the client gets that CA; otherwise MariaDB's client is told not to
  require TLS, and Oracle's client keeps its default.
- **`mozia:deployment-check`** has a `backup_tool` line on every engine: OK with the client
  and its version, or WARN with the reason `mozia:backup` would refuse. It is never FAIL. On
  PostgreSQL it also warns when `pg_dump` is older than the server's major version.

**Maintenance mode only.** On MySQL and MariaDB, back up with the application down
(`php artisan down`, as above). `--online` is refused: the dump takes its own InnoDB snapshot,
which the file list cannot share, so an online backup could fail its own check at restore
time. `--online` remains available on PostgreSQL only.

**Keep the window quiet.** The backup is consistent only because maintenance mode stops
every write. Queue workers and the scheduler pause in maintenance mode only when they run
without `--force` (workers) or `evenInMaintenanceMode` (scheduled tasks). During the backup
window, do not run them with those options, or stop the workers and the scheduler until
`php artisan up`.

**What Core accepts as a dump.** Every MySQL or MariaDB dump, whether Core made it or adopted
it, is read in full and refused if:

- it contains `USE`, `CREATE` or `DROP` `DATABASE`/`SCHEMA`, or `DROP TABLE`, also inside
  executable `/*!…*/` comments (restoring it could touch another database or drop tables).
  Core's own dump runs with `--skip-add-drop-table` and never with `--databases`;
- it does not create exactly this database's tables;
- a table has no data section (a `--no-data` dump), or its rows were cut with `--where`;
- a table's row count differs from the count Core read in a consistent snapshot taken with
  the dump (the `cache` and `cache_locks` tables need only be present);
- a line does not read, as MySQL would read it, as complete statements. Outside single-quoted
  strings and backtick identifiers, a `"`, a `#` or a backslash is refused, and so is any
  comment other than a complete executable comment (`/*!…*/` or `/*M!…*/`) on one line. A
  string, identifier or comment left open at the end of a line is refused. Inside executable
  comments, the same characters, `-- ` and a nested `/*` are refused outside strings, and a
  `-- ` comment is refused in the middle of a line;
- it contains a statement or a `SET` that the official clients do not write. Only the exact
  `SET` lines that `mysqldump` 8.4 and `mariadb-dump` 10.11 / 11.4 write are accepted (for
  example `NAMES utf8mb4`, `TIME_ZONE='+00:00'`, `SQL_MODE='NO_AUTO_VALUE_ON_ZERO'`); a
  `SET SQL_MODE` with `NO_BACKSLASH_ESCAPES`, or another character set, is refused. The accepted line
  forms were built from the documented output of the official clients and are confirmed by
  the first qualification runs; a line Core does not recognise is refused, never accepted.
  A hand-edited dump is therefore usually refused.

The per-table row counts are recorded in the manifest (`database.tables`), and
`mozia:restore` checks the restored database against them.

**Verify.** `mozia:backup-verify` also checks the dump's header and its `-- Dump completed`
trailer, so a truncated dump is refused even if its checksums were recomputed.

**Restore.**

- **Same engine only.** A backup restores only into the engine it came from. A manifest
  written before 1.2.0 has no engine and counts as PostgreSQL.
- **Not into an older server.** On MySQL and MariaDB, `mozia:restore` refuses a target
  server of an older series than the source.
- **A client that runs no client commands.** `mozia:restore` runs the restore client with
  `--binary-mode` plus `--system-command=OFF` (MySQL) or `--sandbox` (MariaDB, which has no
  `--system-command`), so commands such as `\!` in a dump never reach the client. It refuses,
  naming the option, a client that lacks one: MySQL needs `mysql` 8.4.3 or newer, MariaDB a
  client from 10.11.8 or newer on the 10.11 line, or 11.4.2 or newer on the 11.4 line. Core
  checks the client's `--help` for every required option before restoring; the refusal names
  the missing option and the minimum version. There is no override: install a newer client.
  The Docker image's build fails if its MariaDB client lacks these options, so this matters
  only for a client you supply through `MOZIA_MARIADB_BIN_DIR` or `MOZIA_MYSQL_BIN_DIR`.
- **Empty target**, as on PostgreSQL. Nothing is ever dropped.
- **Checked against the backup.** After the database is restored, `mozia:restore` checks that
  it holds every table and the row counts recorded in the manifest.
- **Not atomic.** MySQL and MariaDB commit DDL as they go, so a failed or interrupted restore
  can leave a partly restored database. `mozia:restore` then refuses that target
  ("recreate the target"): drop and recreate the database yourself, empty, and run the
  restore again.

### MySQL 8.4 from a sidecar or another host

For a Docker deployment on MySQL 8.4, the dump and the database restore run with the official
`mysql:8.4.13` image as a sidecar, and Core adopts and checks the result. Any `mysql:8.4.x`
image from 8.4.3 on also works; the example pins 8.4.13, the tag the qualification gate
uses. Core does not trust the
dump: it verifies it.

**The maintenance window and its token.** On MySQL and MariaDB, `php artisan down` adds a
row to the `maintenance_windows` table with a fresh random token and the start time (UTC),
and `php artisan up` ends it. PostgreSQL writes nothing. A dump made with
`--single-transaction` reads one snapshot taken when it starts, so the window's token is in
the dump only if the dump began after `down`. That is the proof Core uses, whatever the
client's time zone. Consequences:

- **Run `php artisan down` only after the 1.2.0 migrations.** Before them there is no
  `maintenance_windows` table, no window is recorded, and `--database-dump` refuses (it
  fails safe). Run `up`, then `down` again once migrated.
- **Run `down` once per backup.** Running `down` again while the site is down starts a new
  window with a new token; a dump taken earlier in that window is then refused.
- **Wait a few seconds after `down`** before starting the dump. A request that started
  before `down` can still commit after the token; added or deleted rows would be caught by
  the row counts, but an update would not.
- **After a restore**, `mozia:restore` closes every window the restored database had open, so
  the source installation's token proves nothing. `--database-dump` then refuses until you
  run `php artisan up` and then `php artisan down`; the restore output says so.
- **Keep the window quiet**, as described above.

**`mozia:backup --database-dump=<file>`** (MySQL and MariaDB; refused on PostgreSQL, and
together with `--online`) adopts the dump only if:

- the site is down and a window is open, with its token;
- the dump includes the `maintenance_windows` table (no `--ignore-table` or table list) and
  its rows hold the current window's token;
- it passes every check in [What Core accepts as a dump](#mysql-and-mariadb-core-120-not-qualified),
  against this database as it is now;
- it is of this database, from this server's series, made by a client of that series or newer;
- as secondary checks, its `-- Dump completed on` time, read as UTC, is not before the window
  started and not more than 5 minutes after the current time (UTC). A dump without a date
  (`--skip-dump-date`) is refused. A time too far ahead means the client is not on UTC: Core
  refuses the dump, writes nothing, and tells you to run the dump client with `TZ=UTC`.

Every check runs before the backup directory is created; if one fails, nothing is written. The
manifest records `dump: external` with the client version.

**`mozia:restore --database-restored-externally`** (MySQL and MariaDB) runs after you have
restored `database.dump` into an **empty** database with the official client, with the same
client options. Before any file is touched, Core checks that the database holds every table
and row the backup counted; a partial or different database is refused. It then restores and
verifies the files and the encrypted data as usual.

Docker Compose example; adapt the network, volume, service and database names. The dump
options are required, not suggestions:

- `--single-transaction` (the token proof relies on it);
- `--skip-add-drop-table`;
- one database by name: never `--databases` or `--all-databases`;
- no `--no-data`, `--where`, `--ignore-table` or table list;
- no `--skip-dump-date`. The password goes in an option file mounted read-only, never on a command
line.

```sh
# 0. One-time setup: a client option file, chmod 600, mounted read-only into the sidecar:
#      [client]
#      host=<db service>
#      user=<db user>
#      password="<password>"
#    The password must not contain " or \ (an option file cannot hold them verbatim).

# 1. Stop writes. Mozia records the window and its token. Run it once, after migrating,
#    and wait a few seconds for in-flight requests before step 2.
docker compose exec app php artisan down

# 2. Dump with the official client: ONE database, never --databases/--all-databases,
#    no DROP TABLE (--skip-add-drop-table), in UTC (the official image's default),
#    keeping the dump date (no --skip-dump-date).
docker run --rm --network mozia_default \
  -v "$PWD/mozia-client.cnf:/etc/mozia-client.cnf:ro" -v mozia-backups:/backups \
  mysql:8.4.13 mysqldump --defaults-extra-file=/etc/mozia-client.cnf \
    --single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 \
    --no-tablespaces --skip-add-drop-table --set-gtid-purged=OFF \
    --result-file=/backups/mozia-db.sql mozia

# 3. Record it, while still down. Refused if the dump is not exactly this database now,
#    or does not hold this window's token.
docker compose exec app php artisan mozia:backup /backups --database-dump=/backups/mozia-db.sql
docker compose exec app php artisan up
docker compose exec app php artisan mozia:backup-verify /backups/mozia-backup-<timestamp>

# Restore: create an EMPTY target database, then the official client with the same settings
# Core's own restore uses, then Core for the checks and the files
docker run --rm -i --network mozia_default -v "$PWD/mozia-client.cnf:/etc/mozia-client.cnf:ro" \
  mysql:8.4.13 mysql --defaults-extra-file=/etc/mozia-client.cnf --binary-mode --system-command=OFF \
    --default-character-set=utf8mb4 \
    "--init-command=SET NAMES utf8mb4, SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'" \
    mozia < /path/to/mozia-backup-<timestamp>/database.dump
docker compose exec app php artisan mozia:restore /backups/mozia-backup-<timestamp> --yes --database-restored-externally
```

- **UTC is required.** The dump's completion time carries no time zone, and Core reads it as
  UTC. A client that is not on UTC gets its dump refused by the secondary time checks (ahead
  of UTC by more than 5 minutes, or behind the window's start). The official images run in
  UTC; run any other dump client with `TZ=UTC`. Whether a dump began inside the window is
  proved by the token, not by the time.
- **Passwords** for this procedure must not contain `"` or `\`: an option file cannot hold
  them verbatim. `scripts/backup-restore.sh` and the qualification gate scripts refuse such
  passwords too.
- **`--binary-mode --system-command=OFF` are required.** `--binary-mode` stops the `mysql`
  client from running its own commands found in piped input, such as `\u` (switch database)
  or `\!` (run a shell command); `--system-command=OFF` rejects `\!` as well. The client must
  be MySQL 8.4.3 or newer, because older clients lack `--system-command`; `mysql:8.4.13` is.
- **The restore's `--init-command` is required.** Its `SET NAMES utf8mb4` makes the session
  utf8mb4 even on a server that ignores the client's character-set handshake, and its
  `sql_mode` keeps `NO_BACKSLASH_ESCAPES` off whatever the server default. Together they make
  the server read the dump's strings as Core's inspection did. Core's own restore uses the
  same command.
- Keep the window quiet until step 3 has finished: no queue worker run with `--force` and no
  scheduled task with `evenInMaintenanceMode`, or stop them.
- The restore target must be empty before the official client runs. As with any MySQL-family
  restore, a failed client restore can leave partial data: drop and recreate the database,
  empty, and start the restore again.

## Rehearsal evidence

REL-08 rehearsed this on disposable PostgreSQL 18 databases, which is not the supported 16:
- A full fixture was restored into a separate environment with identical per-table digests
  and files.
- App isolation and record ACLs were checked over HTTP.
- Encrypted data was readable with the right key and refused under a wrong one.
- 19 failure cases were exercised, including a `kill -9` during `pg_restore`.

[BACKUP_RESTORE_REHEARSAL.md](BACKUP_RESTORE_REHEARSAL.md) is the older,
**destructive**, Docker-staging-only script; it is not the Core 1.0 procedure.
