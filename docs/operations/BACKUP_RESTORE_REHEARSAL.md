# Backup Restore Rehearsal (Docker staging only)

> **Not the Core 1.0 backup procedure.** This script targets the Docker staging stack, and
> its restore is **destructive**: it drops the schema and wipes storage in place. It has
> no checksums and no key check. Production installations use `mozia:backup`,
> `mozia:backup-verify` and `mozia:restore`, documented in
> [BACKUP_RESTORE.md](BACKUP_RESTORE.md).

## Scope
This runbook validates:
- PostgreSQL backup
- PostgreSQL restore
- object storage backup
- object storage restore
- post-restore verification

Redis is treated as disposable in this architecture. It holds cache, queues, and ephemeral realtime state, not durable source-of-truth data.

## Backup Artifact Location
Backups are stored on the host at:

```text
storage/app/staging-backups/<timestamp>/
```

Each backup contains:
- `postgres.sql.gz`
- `minio-data.tar.gz`
- `app-storage.tar.gz`
- `manifest.txt`

## Create a Backup
```bash
./scripts/backup-restore.sh backup
```

Expected outcome:
- a timestamped directory appears under `storage/app/staging-backups`
- PostgreSQL dump exists
- object storage archive exists
- application local storage archive exists

Failure conditions:
- `pg_dump` fails
- MinIO data archive is missing
- application storage archive is missing

## Destructive Restore Rehearsal
This is intentionally destructive. Run it only against local staging.

1. Choose a backup directory:
```bash
ls -1 storage/app/staging-backups
```

2. Restore it:
```bash
./scripts/backup-restore.sh restore --backup-dir storage/app/staging-backups/<timestamp> --force
```

What the script does:
- drops and recreates the `public` schema in PostgreSQL
- restores the SQL dump
- wipes MinIO object storage data
- restores the archived object store contents
- wipes and restores `storage/app/private` and `storage/app/public`
- reapplies the MinIO bucket policy

Failure conditions:
- restore command exits non-zero
- MinIO backup is not reapplied
- application local storage is not restored
- migrations or app boot fail after restore

## Post-Restore Verification

### 1. Basic smoke
```bash
./scripts/staging-smoke.sh
```

### 2. Verify app state is present
```bash
docker compose --env-file .env.staging -f docker-compose.staging.yml exec -T postgres \
  psql -U mozia -d mozia_staging -c "select id, name, slug, created_at from apps order by id desc limit 10;"
```

### 3. Verify object storage contains files
```bash
docker run --rm -v mozia-staging_staging-minio:/data:ro alpine:3.21 find /data -maxdepth 3 -type f | head -n 50
```

### 4. Verify file download still works
Use one known restored file ID and download it again:
```bash
curl -sS "http://localhost:8080/api/apps/${MOZIA_APP_ID}/files/${MOZIA_FILE_ID}" \
  -H "X-Mozia-Api-Key: ${MOZIA_API_KEY}" \
  -o /tmp/restored-file.bin
```

Pass criteria:
- restored apps and records exist
- restored file objects exist in MinIO when that disk is used
- restored local storage files exist when the local disk is used
- a restored file can be downloaded

## Acceptance Criteria
- database restore works from documented commands
- object storage restore works from documented commands
- no hidden manual repair steps are required
- restored state is verifiable through SQL and API access
