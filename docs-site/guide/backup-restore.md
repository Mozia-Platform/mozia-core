# Backup and restore

Core backs up the PostgreSQL database and the files on local disks with
`mozia:backup`, verifies a backup with `mozia:backup-verify`, and restores it into an
**empty** installation with `mozia:restore`.

## What a backup needs

| Part | Where | How |
| --- | --- | --- |
| Database | PostgreSQL (`DB_*`) | `mozia:backup` (`pg_dump`, custom format) |
| Files on local disks | `storage/app/private`, `storage/app/public` | `mozia:backup` |
| Files on S3-compatible storage | your bucket | your storage provider — **not** copied by `mozia:backup` |
| `APP_KEY` | your secrets store | **separately**, once — never inside a backup |

The PostgreSQL client tools (`pg_dump`, `pg_restore`) must be installed on the server, at a
version no older than the server. Set `MOZIA_PG_BIN_DIR` if they are not on `PATH`.

The Docker image built from the repository's `Dockerfile` includes the **PostgreSQL 16**
client tools, so the commands below work inside the container against PostgreSQL 16. Against
a newer server major, `pg_dump` 16 refuses to run: provide client tools of that major and
point `MOZIA_PG_BIN_DIR` at them.

## Back up

```bash
php artisan down
php artisan mozia:backup /var/backups/mozia      # creates /var/backups/mozia/mozia-backup-<UTC time>/
php artisan up

BACKUP=$(ls -d /var/backups/mozia/mozia-backup-* | tail -1)   # the one just created
php artisan mozia:backup-verify "$BACKUP"
```

With the Docker image, run each command as the application user, for example
`docker exec -u www-data mozia-app php artisan mozia:backup /backups`, and write backups to
a mounted volume: the container's own filesystem does not outlive the container.

- By default `mozia:backup` requires **maintenance mode**, so the database and the files
  describe the same moment. `--online` skips that requirement; files written during the
  backup may then be missing from it.
- The database dump and the list of files are read from **one database snapshot**.
- Every artifact is checksummed. A file the database refers to but the disk does not hold
  marks the backup **incomplete**, and `mozia:restore` refuses an incomplete backup.
- If any file lives on S3-compatible storage, `mozia:backup` refuses unless you pass
  `--external-object-storage`, acknowledging that those objects are backed up elsewhere.
- A backup is **sensitive**: it holds all your application data — records and their
  version history, uploaded files, app users and their data, request logs. It contains no
  `APP_KEY` and no `.env`.
- On an installation that ran Core 1.0.x, a backup also holds the **plaintext values of the
  keys created before 1.1.0**, until `mozia:keys:purge-plaintext` has run
  ([Legacy key values](/guide/operations#legacy-key-values)). The purge does not reach
  backups taken before it.
- Store, transport and retain backups as you would the database itself: encrypted,
  access-controlled, and for no longer than your retention policy allows.

Schedule it from cron or your orchestrator, run `mozia:backup-verify` in the same job, and
alert on a non-zero exit.

## With Docker

The image built from the repository's `Dockerfile` ships the **PostgreSQL 16** client tools
(`pg_dump` and `pg_restore` 16), so it backs up and restores a PostgreSQL 16 server with no
extra installation. Before the first backup:

- Mount a volume for backups, for example `-v mozia-backups:/backups` on the `docker run`
  of the [Quick Start](/guide/quick-start#_4-run-mozia-and-migrate). A backup written inside
  the container's own filesystem is lost with the container.
- Let the application user write to it, once:
  `docker exec mozia-app chown www-data:www-data /backups`.
- Keep the `APP_KEY` you started the container with in your secrets backup, **separately**
  from the backups.

Back up, as the application user:

```bash
docker exec -u www-data mozia-app php artisan down
docker exec -u www-data mozia-app php artisan mozia:backup /backups
docker exec -u www-data mozia-app php artisan up

BACKUP=$(docker exec mozia-app sh -c 'ls -d /backups/mozia-backup-* | tail -1')
docker exec -u www-data mozia-app php artisan mozia:backup-verify "$BACKUP"
```

Restore into a **new** container with an **empty** database and empty storage, started with
the **original** `APP_KEY`, the target database's `DB_*` settings and the same backups
volume. Do **not** run `migrate` on the target first: `mozia:restore` refuses a database that
already has tables.

```bash
docker exec mozia-app-restored chown www-data:www-data /backups
docker exec -u www-data mozia-app-restored php artisan mozia:restore "$BACKUP" --yes
docker exec -u www-data mozia-app-restored php artisan migrate --force   # only if it reports newer migrations
docker exec -u www-data mozia-app-restored php artisan mozia:deployment-check
```

To recover from a lost host, follow the same steps on the new host: build the same or a
newer image, start an empty PostgreSQL 16 database, copy a verified backup into the backups
volume, start the application with the original `APP_KEY`, restore, then sign in to check.

## The APP_KEY

`APP_KEY` encrypts plugin secrets, two-factor secrets and sessions. A database restored
under a different key cannot read them, and nothing recovers that data.

- Keep the **original** `APP_KEY` in a secrets backup, separate from database backups.
- Each backup records a **fingerprint** of the key, never the key. The fingerprint only
  detects a mismatch: it cannot recover a lost key.
- `mozia:restore` refuses to run under a different key, or with no key.
- `mozia:deployment-check` reports `encryption: FAIL` when stored secrets do not decrypt
  with the current key.

## Off-device copies

`mozia:backup` writes to local disk. To survive losing the host, copy each **verified**
backup elsewhere, encrypted — for example with `gpg --symmetric --cipher-algo AES256` —
and keep the passphrase in your password manager, not beside the copy.

## Restore

Restore into a **new, empty** database and empty storage, with the **original**
`APP_KEY` in the target's `.env`:

```bash
BACKUP=/path/to/mozia-backup-20261109T000000Z                   # the backup directory
php artisan mozia:restore "$BACKUP"                              # asks for confirmation; --yes to skip
php artisan migrate --force                                     # only if it reports newer migrations
php artisan mozia:deployment-check
```

`mozia:restore` checks everything that could stop it **before writing anything**: the
manifest and every checksum, the key fingerprint, that the code knows every migration in
the backup, and that the target database and storage are empty. It never restores over
existing data.

It then restores the database in **one transaction**, stages and verifies every file
before moving it into place, and checks that encrypted data decrypts.

## When a restore fails

| Message | State | What to do |
| --- | --- | --- |
| A checksum, manifest, artifact or `pg_restore --list` failure; `marked incomplete` | nothing written | Use another backup. Never edit a manifest to make a backup pass. |
| `APP_KEY` missing or not matching the backup | nothing written | Put the original key in `.env`. |
| A backup from a newer schema | nothing written | Restore with the Mozia version it came from. |
| `target database is not empty` / `already contains files` | nothing written | Create an empty database or empty storage. `mozia:restore` never deletes anything. |
| Process killed during the database restore | database empty (one transaction) | Run `mozia:restore` again. |
| Files restored to a staging directory but not moved | database restored; files verified in `<disk>.mozia-restore-staging` | Move the staged files into place, then run `mozia:deployment-check`. |

## Verification status

Backup and restore were rehearsed on the 1.0.0 release candidate with PostgreSQL 18: identical
table contents and files after restore, record ACLs intact over HTTP, and 19 failure cases
behaving as described above. The same rehearsal passed on PostgreSQL 16 with `pg_dump` and
`pg_restore` 16.

Inside the Docker image (with its PostgreSQL 16 client tools), backup, verification and
restore into a second, empty container ran end to end against PostgreSQL 16: identical
per-table contents, the uploaded file byte-identical over the API, and an administrator able
to sign in. This was a local acceptance run, not part of the 1.0.0 qualification.
