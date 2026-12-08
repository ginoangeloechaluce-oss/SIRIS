#!/usr/bin/env bash

set -Eeuo pipefail
umask 077

PROJECT_DIR="$HOME/projects/siris"
BACKUP_DIR="$PROJECT_DIR/backups"
LOG_DIR="$PROJECT_DIR/logs"
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP_FILE="$BACKUP_DIR/siris_${TIMESTAMP}.sql.gz"
TEMP_FILE="${BACKUP_FILE}.tmp"
LOG_FILE="$LOG_DIR/database-backup.log"

mkdir -p "$BACKUP_DIR" "$LOG_DIR"

exec >> "$LOG_FILE" 2>&1

echo "[$(date '+%F %T')] Starting SIRIS database backup."

cleanup() {
    rm -f "$TEMP_FILE"
}
trap cleanup EXIT

if ! sudo docker compose -f "$PROJECT_DIR/compose.yaml" \
    ps --status running --services | grep -qx mariadb; then
    echo "[$(date '+%F %T')] ERROR: MariaDB service is not running."
    exit 1
fi

if ! sudo docker compose -f "$PROJECT_DIR/compose.yaml" \
    exec -T mariadb sh -lc \
    'mariadb-dump \
        -u"$MARIADB_USER" \
        -p"$MARIADB_PASSWORD" \
        --single-transaction \
        --routines \
        --triggers \
        "$MARIADB_DATABASE"' \
    | gzip -c > "$TEMP_FILE"; then

    echo "[$(date '+%F %T')] ERROR: Database dump or compression failed."
    exit 1
fi

if ! gzip -t "$TEMP_FILE"; then
    echo "[$(date '+%F %T')] ERROR: Backup compression validation failed."
    exit 1
fi

if ! gzip -cd "$TEMP_FILE" | grep '^CREATE TABLE' >/dev/null; then
    echo "[$(date '+%F %T')] ERROR: Backup has no recognizable table definitions."
    exit 1
fi

mv -- "$TEMP_FILE" "$BACKUP_FILE"

echo "[$(date '+%F %T')] SUCCESS: $BACKUP_FILE ($(du -h "$BACKUP_FILE" | cut -f1))"

# Retain the seven newest SIRIS backups.
mapfile -t OLD_BACKUPS < <(
    find "$BACKUP_DIR" -maxdepth 1 -type f \
        -name 'siris_*.sql.gz' \
        -printf '%T@ %p\n' |
    sort -rn |
    tail -n +8 |
    cut -d' ' -f2-
)

for old_backup in "${OLD_BACKUPS[@]}"; do
    if [[ -n "$old_backup" ]]; then
        rm -f -- "$old_backup"
        echo "[$(date '+%F %T')] Removed expired backup: $old_backup"
    fi
done

echo "[$(date '+%F %T')] Backup process completed."
