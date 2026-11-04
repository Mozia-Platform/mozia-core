#!/bin/sh
set -eu

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.staging.yml"
ENV_FILE=".env.staging"
BACKUP_ROOT="storage/app/staging-backups"

usage() {
    cat <<'TXT'
Usage:
  ./scripts/backup-restore.sh backup
  ./scripts/backup-restore.sh restore --backup-dir <path> --force

Notes:
  - restore is destructive and requires --force
  - Redis is treated as disposable and is not restored by this script
TXT
}

log() {
    printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"
}

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

compose() {
    docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" "$@"
}

read_env() {
    key="$1"
    awk -F= -v key="$key" '$1 == key { print $2 }' "$ENV_FILE" | tail -n 1
}

[ $# -ge 1 ] || {
    usage
    exit 1
}

command_name="$1"
shift

mkdir -p "$BACKUP_ROOT"

project_name="$(read_env COMPOSE_PROJECT_NAME)"
[ -n "$project_name" ] || project_name="mozia-staging"

db_name="$(read_env POSTGRES_DB)"
db_user="$(read_env POSTGRES_USER)"

case "$command_name" in
    backup)
        timestamp="$(date '+%Y%m%d-%H%M%S')"
        backup_dir="${BACKUP_ROOT}/${timestamp}"
        mkdir -p "$backup_dir"

        log "Creating PostgreSQL backup"
        compose exec -T postgres pg_dump -U "$db_user" "$db_name" | gzip > "${backup_dir}/postgres.sql.gz"

        log "Creating MinIO object storage backup"
        docker run --rm \
            -v "${project_name}_staging-minio:/data:ro" \
            alpine:3.21 \
            tar -C /data -czf - . > "${backup_dir}/minio-data.tar.gz"

        log "Creating application local storage backup"
        tar -C storage/app -czf "${backup_dir}/app-storage.tar.gz" private public

        cat > "${backup_dir}/manifest.txt" <<EOF
created_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
project=${project_name}
postgres_backup=postgres.sql.gz
object_storage_backup=minio-data.tar.gz
app_storage_backup=app-storage.tar.gz
redis_backup=not_applicable_disposable_cache
EOF

        log "Backup complete: ${backup_dir}"
        ;;

    restore)
        backup_dir=""
        force="false"

        while [ $# -gt 0 ]; do
            case "$1" in
                --backup-dir)
                    backup_dir="$2"
                    shift 2
                    ;;
                --force)
                    force="true"
                    shift
                    ;;
                *)
                    usage
                    fail "Unknown option: $1"
                    ;;
            esac
        done

        [ -n "$backup_dir" ] || fail "--backup-dir is required"
        [ -d "$backup_dir" ] || fail "Backup directory not found: $backup_dir"
        [ -f "${backup_dir}/postgres.sql.gz" ] || fail "Missing ${backup_dir}/postgres.sql.gz"
        [ -f "${backup_dir}/minio-data.tar.gz" ] || fail "Missing ${backup_dir}/minio-data.tar.gz"
        [ -f "${backup_dir}/app-storage.tar.gz" ] || fail "Missing ${backup_dir}/app-storage.tar.gz"
        [ "$force" = "true" ] || fail "restore is destructive; re-run with --force"

        log "Restoring PostgreSQL database"
        compose exec -T postgres psql -U "$db_user" "$db_name" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
        gunzip -c "${backup_dir}/postgres.sql.gz" | compose exec -T postgres psql -U "$db_user" "$db_name"

        log "Restoring MinIO object storage"
        docker run --rm \
            -v "${project_name}_staging-minio:/data" \
            alpine:3.21 \
            sh -lc 'rm -rf /data/*'
        cat "${backup_dir}/minio-data.tar.gz" | docker run --rm -i \
            -v "${project_name}_staging-minio:/data" \
            alpine:3.21 \
            tar -C /data -xzf -

        log "Restoring application local storage"
        rm -rf storage/app/private storage/app/public
        mkdir -p storage/app
        tar -C storage/app -xzf "${backup_dir}/app-storage.tar.gz"

        log "Re-applying bucket policy"
        compose --profile ops run --rm minio-init >/dev/null

        log "Restore complete"
        ;;

    *)
        usage
        fail "Unknown command: $command_name"
        ;;
esac
