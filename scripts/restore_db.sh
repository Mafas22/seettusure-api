#!/usr/bin/env bash
set -euo pipefail

# SeettuSure PostgreSQL Restore Script
# Usage: ./scripts/restore_db.sh ./storage/app/backups/seettusure_db_YYYYMMDD_HHMMSS.sql.gz

BACKUP_FILE="${1:-}"
if [ -z "$BACKUP_FILE" ] || [ ! -f "$BACKUP_FILE" ]; then
  echo "Usage: ./scripts/restore_db.sh <path-to-backup.sql.gz>"
  exit 1
fi

gzip -t "$BACKUP_FILE"
echo "Archive integrity OK: $BACKUP_FILE"

if [ -f "./vendor/bin/sail" ] && docker ps --format '{{.Names}}' 2>/dev/null | grep -q "pgsql"; then
  PG_CONTAINER="$(docker ps --format '{{.Names}}' | grep 'pgsql' | head -n 1)"
  DB_NAME="${DB_DATABASE:-laravel}"
  DB_USER="${DB_USERNAME:-sail}"
  echo "Restoring into Docker PostgreSQL ($PG_CONTAINER / $DB_NAME)..."
  gunzip -c "$BACKUP_FILE" | docker exec -i "$PG_CONTAINER" psql -U "$DB_USER" -d "$DB_NAME"
else
  echo "Restoring into PostgreSQL (${DB_DATABASE:-seettusure})..."
  gunzip -c "$BACKUP_FILE" | PGPASSWORD="${DB_PASSWORD:-}" psql -h "${DB_HOST:-127.0.0.1}" -p "${DB_PORT:-5432}" -U "${DB_USERNAME:-postgres}" -d "${DB_DATABASE:-seettusure}"
fi

echo "Restore completed successfully."
