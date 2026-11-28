# Operating Mozia Core 1.0

Routine operation of an installation set up per [INSTALL.md](INSTALL.md). The deployment
shapes and what each serves are in [DEPLOYMENT_MODES.md](DEPLOYMENT_MODES.md); backups are
in [BACKUP_RESTORE.md](BACKUP_RESTORE.md); retention is in [RETENTION.md](RETENTION.md).
SDK rate limits, and the `TRUSTED_PROXIES` setting they depend on, are in [RATE_LIMITS.md](RATE_LIMITS.md).

## Health

| Check | Use |
|---|---|
| `GET /up` | Liveness only: the framework boots. 200 or 500. For load balancers. |
| `php artisan mozia:deployment-check` | After every deploy, restore and configuration change. One row per capability and safety setting, each `critical`, `warning` or `info`; exits 1 on any `critical`. `--json` for automation, `-v` for driver messages (which may contain hostnames). |

The deployment check covers:
- debug mode, `APP_KEY` shape, and whether stored secrets decrypt with it (`encryption`);
- database connectivity and the PostgreSQL major version;
- writable `storage/` and `bootstrap/cache/`, cache, queue connection, and a write/read on
  the default disk;
- registration, sample accounts, realtime, the excluded features, retention and DevTools.

It cannot see whether the workers and cron are actually **running**; check those below.

## Queue workers

Mozia needs workers. **Record version history is written by a queued listener**: without a
worker, record changes succeed but their history rows never appear. With
`QUEUE_CONNECTION=sync` (shared hosting) jobs run inside the request instead.

```bash
php artisan queue:work --queue=default  --tries=3 --max-time=3600
php artisan queue:work --queue=realtime --tries=3 --max-time=3600   # only when realtime is served
```

- Run each under a supervisor (supervisord or systemd) with automatic restart; the Docker
  image does this. `--max-time` recycles the process to release memory.
- **After every deployment:** `php artisan queue:restart`. Workers finish their current
  job and exit, and the supervisor starts them on the new code. Without it, workers keep
  running the old code.
- To quiesce for a backup: `php artisan queue:pause <connection>:<queue>`, then
  `queue:continue`. Or stop the supervisor programs.
- Realtime fan-out runs on its own queue so a slow `default` job never delays events.

### Failed jobs

```bash
php artisan queue:failed                  # list
php artisan queue:retry <id>|all          # after fixing the cause
php artisan queue:forget <id>             # discard one
```

A failed job's payload can contain record data. Investigate it, then retry or forget it.
`queue:prune-failed` runs on a schedule only when retention is enabled
(`MOZIA_RETENTION_FAILED_JOBS_HOURS`).

## Scheduler

Add one cron entry for the application user:

```
* * * * * cd /path/to/mozia && php artisan schedule:run >> /dev/null 2>&1
```

`php artisan schedule:list` shows what will run. **Core 1.0 schedules nothing by default.**
The retention tasks appear only with `MOZIA_RETENTION_SCHEDULE=true`, and `mozia:prune`
deletes only categories with a configured period. Do not enable it until the owner has
approved the periods.

The scheduled retention tasks:
- use `withoutOverlapping()` and `onOneServer()`, which need a shared cache store
  (`database` or `redis`, not `array` or `file` across several hosts);
- `mozia:prune` also holds its own lock, so a manual run during a scheduled one refuses
  rather than overlapping.

## Backups

Schedule `mozia:backup` + `mozia:backup-verify` (see [BACKUP_RESTORE.md](BACKUP_RESTORE.md))
in a window where `php artisan down` is acceptable, or with `--online` and its documented
caveats. Copy verified backups off the host, encrypted. Alert on any non-zero exit.

### Restore prerequisites

- An empty PostgreSQL database, and a role with `CREATE` on schema `public`.
- Empty storage directories for the `local` and `public` disks.
- The same or a newer Mozia version: the code must contain every migration in the backup.
- The **original `APP_KEY`** from the secrets backup.
- PostgreSQL client tools of the server's major version or newer (`MOZIA_PG_BIN_DIR`). The
  Docker image includes the PostgreSQL 16 client tools.

## Database connectivity

- `mozia:deployment-check` fails `database` when it cannot connect. `-v` shows the driver
  message.
- Core 1.0 is released against **PostgreSQL 16**. Older majors fail the check; newer ones
  warn as uncertified.
- Long-running migrations take locks; see [UPGRADES.md](UPGRADES.md) before migrating a
  populated database.

## Storage permissions

- `storage/` (all of it) and `bootstrap/cache/` must be writable by the PHP user, both for
  the web server and for the CLI user that runs workers and cron. Running `artisan` as
  root creates root-owned cache files that the web user then cannot write.
- Uploaded files live under `storage/app/private` (`local` disk) unless a disk is
  configured for S3-compatible storage. The `writable_paths` and `storage` rows of the
  deployment check verify both.

## After a deployment

1. `php artisan migrate --force` (read [UPGRADES.md](UPGRADES.md) first on a populated
   database).
2. `php artisan config:cache && php artisan route:cache` (optional).
3. `php artisan queue:restart`.
4. `php artisan mozia:deployment-check`. Investigate every `critical`, and read every
   `warning`.

Record write answers that app developers may ask about after an upgrade: required-field
validation is in [SCHEMA_VALIDATION.md](SCHEMA_VALIDATION.md); the `404`s and relation
errors that keep record ids private, and the `MOZIA_RECORDS_RELATION_REQUIRE_READABLE`
override, are in [IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md).
