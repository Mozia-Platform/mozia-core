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
  - the database follows DB_CONNECTION in .env.staging: PostgreSQL by default, or the
    mysql / mariadb / mariadb1011 service named by DB_HOST (Core 1.2.0), dumped with that
    container's own client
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

# MySQL family: the service named by DB_HOST, and the client its image ships. The
# credentials stay inside the container (its MYSQL_* / MARIADB_* environment).
db_connection="$(read_env DB_CONNECTION)"
case "${db_connection:-pgsql}" in
    pgsql) db_service="" ;;
    mysql | mariadb)
        db_service="$(read_env DB_HOST)"
        case "$db_service" in
            # restore_safety: the restore client runs no client command from the dump (\u, \!),
            # as mozia:restore's does (MySqlDumpTool / MariaDbDumpTool::RESTORE_SAFETY).
            mysql) dump_bin=mysqldump client_bin=mysql env_prefix=MYSQL collation=utf8mb4_0900_bin dump_extra=--set-gtid-purged=OFF restore_safety="--binary-mode --system-command=OFF" ;;
            mariadb | mariadb1011) dump_bin=mariadb-dump client_bin=mariadb env_prefix=MARIADB collation=utf8mb4_nopad_bin dump_extra= restore_safety="--binary-mode --sandbox" ;;
            *) fail "DB_HOST must name the mysql, mariadb or mariadb1011 service, got '$db_service'" ;;
        esac
        export COMPOSE_PROFILES="${COMPOSE_PROFILES:+$COMPOSE_PROFILES,}$db_service"
        ;;
    *) fail "DB_CONNECTION must be pgsql, mysql or mariadb" ;;
esac

# db_exec <client> <arguments> -- run a client in the database container. The arguments are
# shell text for the container's shell. The container's own credentials (its MYSQL_* /
# MARIADB_* environment) go in an option file (0600), passed first and removed by a trap,
# also when the client is interrupted: never on a command line, never in a process
# environment. A password with " or \ cannot be written verbatim, so it is refused.
db_exec() {
    compose exec -T "$db_service" sh -c "umask 077; case \"\$${env_prefix}_PASSWORD\" in *[\\\"\\\\]*) echo 'refusing: the database password contains \" or \\, which an option file cannot hold verbatim' >&2; exit 2 ;; esac; f=\$(mktemp); trap 'rm -f \"\$f\"' EXIT INT TERM; printf '[client]\\nuser=%s\\npassword=\"%s\"\\n' \"\$${env_prefix}_USER\" \"\$${env_prefix}_PASSWORD\" > \"\$f\"; $1 --defaults-extra-file=\"\$f\" $2"
}

case "$command_name" in
    backup)
        timestamp="$(date '+%Y%m%d-%H%M%S')"
        backup_dir="${BACKUP_ROOT}/${timestamp}"
        mkdir -p "$backup_dir"

        if [ -z "$db_service" ]; then
            log "Creating PostgreSQL backup"
            compose exec -T postgres pg_dump -U "$db_user" "$db_name" | gzip > "${backup_dir}/postgres.sql.gz"
            database_backup="postgres_backup=postgres.sql.gz"
        else
            log "Creating ${db_service} backup with ${dump_bin}"
            # One database, no --databases (no USE or CREATE DATABASE) and no DROP TABLE, as
            # mozia:backup dumps; GTID metadata off on MySQL.
            db_exec "$dump_bin" "--single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 --no-tablespaces --skip-add-drop-table $dump_extra \"\$${env_prefix}_DATABASE\"" | gzip > "${backup_dir}/database.sql.gz"
            # sh has no pipefail: the client writes its trailer last, so a failed dump shows here.
            gunzip -c "${backup_dir}/database.sql.gz" | tail -n 1 | grep -q '^-- Dump completed' \
                || fail "The ${dump_bin} dump is incomplete (no '-- Dump completed' trailer); see the output above"
            database_backup="database_backup=database.sql.gz (${db_service})"
        fi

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
${database_backup}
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
        if [ -z "$db_service" ]; then
            database_file="${backup_dir}/postgres.sql.gz"
        else
            database_file="${backup_dir}/database.sql.gz"
        fi
        [ -f "$database_file" ] || fail "Missing ${database_file}"
        [ -f "${backup_dir}/minio-data.tar.gz" ] || fail "Missing ${backup_dir}/minio-data.tar.gz"
        [ -f "${backup_dir}/app-storage.tar.gz" ] || fail "Missing ${backup_dir}/app-storage.tar.gz"
        [ "$force" = "true" ] || fail "restore is destructive; re-run with --force"

        if [ -z "$db_service" ]; then
            log "Restoring PostgreSQL database"
            compose exec -T postgres psql -U "$db_user" "$db_name" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
            gunzip -c "${backup_dir}/postgres.sql.gz" | compose exec -T postgres psql -U "$db_user" "$db_name"
        else
            log "Restoring ${db_service} database"
            db_exec "$client_bin" "-e \"DROP DATABASE IF EXISTS \\\`\$${env_prefix}_DATABASE\\\`; CREATE DATABASE \\\`\$${env_prefix}_DATABASE\\\` CHARACTER SET utf8mb4 COLLATE ${collation}\""
            gunzip -c "$database_file" | db_exec "$client_bin" "$restore_safety --default-character-set=utf8mb4 \"\$${env_prefix}_DATABASE\""
        fi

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
