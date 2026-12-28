#!/usr/bin/env bash
set -euo pipefail

# SeettuSure PostgreSQL Automated Backup Script
# Usage: ./scripts/backup_db.sh [backup_dir]
# Works with both Laravel Sail (Docker) and standard production PostgreSQL.

BACKUP_DIR="${1:-./storage/app/backups}"
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
FILENAME="seettusure_db_${TIMESTAMP}.sql.gz"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"

mkdir -p "$BACKUP_DIR"

if [ -f "./vendor/bin/sail" ] && docker ps --format '{{.Names}}' 2>/dev/null | grep -q "pgsql"; then
  PG_CONTAINER="$(docker ps --format '{{.Names}}' | grep 'pgsql' | head -n 1)"
  DB_NAME="${DB_DATABASE:-laravel}"
  DB_USER="${DB_USERNAME:-sail}"
  echo "Backing up Docker PostgreSQL ($PG_CONTAINER / $DB_NAME)..."
  docker exec "$PG_CONTAINER" pg_dump -U "$DB_USER" "$DB_NAME" | gzip > "${BACKUP_DIR}/${FILENAME}"
else
  echo "Backing up PostgreSQL ($DB_DATABASE on ${DB_HOST:-127.0.0.1})..."
  PGPASSWORD="${DB_PASSWORD:-}" pg_dump -h "${DB_HOST:-127.0.0.1}" -p "${DB_PORT:-5432}" -U "${DB_USERNAME:-postgres}" "${DB_DATABASE:-seettusure}" | gzip > "${BACKUP_DIR}/${FILENAME}"
fi

# Verify backup is non-empty and valid gzip
gzip -t "${BACKUP_DIR}/${FILENAME}"
SIZE="$(du -h "${BACKUP_DIR}/${FILENAME}" | cut -f1)"
echo "Backup verified: ${BACKUP_DIR}/${FILENAME} (${SIZE})"

# Prune backups older than RETENTION_DAYS
find "$BACKUP_DIR" -name "seettusure_db_*.sql.gz" -type f -mtime "+${RETENTION_DAYS}" -delete 2>/dev/null || true
