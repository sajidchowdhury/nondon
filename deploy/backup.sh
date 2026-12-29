#!/usr/bin/env bash
#
# Nondon ERP — nightly backup: the database AND the uploaded files (product
# photos, expense evidence). A restored database without its photos is not a
# restored shop.
#
# Install (docs/09 §9):
#   sudo cp deploy/backup.sh /usr/local/bin/nondon-backup && sudo chmod +x /usr/local/bin/nondon-backup
#   sudo crontab -e      →   0 2 * * * /usr/local/bin/nondon-backup >> /var/log/nondon-backup.log 2>&1
#
# Reads DB_* from the app's .env — no password is stored in this file.
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/nondon}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/nondon}"
KEEP_DAYS="${KEEP_DAYS:-30}"
STAMP="$(date +%Y%m%d_%H%M%S)"

cd "$APP_DIR"
[ -f .env ] || { echo "no .env in $APP_DIR"; exit 1; }
env_value() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | tr -d '"\r'; }

mkdir -p "$BACKUP_DIR"
umask 077

DB_HOST="$(env_value DB_HOST)"; DB_PORT="$(env_value DB_PORT)"
DB_NAME="$(env_value DB_DATABASE)"; DB_USER="$(env_value DB_USERNAME)"
export PGPASSWORD="$(env_value DB_PASSWORD)"

echo "[$(date '+%F %T')] dumping $DB_NAME ..."
pg_dump --no-owner -h "${DB_HOST:-127.0.0.1}" -p "${DB_PORT:-5432}" -U "$DB_USER" -Fc "$DB_NAME" \
    > "$BACKUP_DIR/db_$STAMP.dump"

echo "[$(date '+%F %T')] packing uploads ..."
tar -czf "$BACKUP_DIR/files_$STAMP.tar.gz" -C "$APP_DIR" storage/app

# Keep the newest KEEP_DAYS days; delete everything older.
find "$BACKUP_DIR" -type f \( -name 'db_*.dump' -o -name 'files_*.tar.gz' \) -mtime +"$KEEP_DAYS" -delete

echo "[$(date '+%F %T')] done: $(du -sh "$BACKUP_DIR" | cut -f1) in $BACKUP_DIR"
