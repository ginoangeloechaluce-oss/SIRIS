#!/usr/bin/env bash

set -Eeuo pipefail
umask 077

PROJECT_DIR="$HOME/projects/siris"
COMPOSE_FILE="$PROJECT_DIR/compose.yaml"

usage() {
    echo "Usage: $0 <backup.sql.gz> [test_database_name]"
    echo
    echo "Restores a SIRIS backup into a separate test database."
    echo "The live database is never a permitted target."
}

if [[ $# -lt 1 || $# -gt 2 ]]; then
    usage
    exit 2
fi

BACKUP_FILE="$1"

if [[ "$BACKUP_FILE" != /* ]]; then
    BACKUP_FILE="$PROJECT_DIR/$BACKUP_FILE"
fi

if [[ ! -f "$BACKUP_FILE" ]]; then
    echo "ERROR: Backup file not found: $BACKUP_FILE" >&2
    exit 1
fi

if [[ ! -r "$BACKUP_FILE" ]]; then
    echo "ERROR: Backup file is not readable." >&2
    exit 1
fi

TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
TARGET_DB="${2:-siris_restore_test_${TIMESTAMP}}"

# Restrict the target to a dedicated test database.
if [[ ! "$TARGET_DB" =~ ^siris_restore_test_[A-Za-z0-9_]+$ ]]; then
    echo "ERROR: Target must begin with siris_restore_test_." >&2
    echo "The live database and arbitrary database names are prohibited." >&2
    exit 1
fi

cd "$PROJECT_DIR"

echo "========== SIRIS RESTORE TEST =========="
echo "Backup: $BACKUP_FILE"
echo "Target database: $TARGET_DB"
echo

echo "[1/5] Checking archive integrity..."
gzip -t "$BACKUP_FILE"

if ! gzip -cd "$BACKUP_FILE" | grep -q '^CREATE TABLE '; then
    echo "ERROR: No recognizable table definitions found." >&2
    exit 1
fi

if ! gzip -cd "$BACKUP_FILE" | grep -q '^-- Dump completed on '; then
    echo "ERROR: Expected dump completion marker was not found." >&2
    exit 1
fi

echo "PASS: Archive checks completed."

echo
echo "[2/5] Checking MariaDB availability..."
if ! sudo docker compose -f "$COMPOSE_FILE" \
    ps --status running --services | grep -qx mariadb; then
    echo "ERROR: MariaDB service is not running." >&2
    exit 1
fi

echo "PASS: MariaDB service is running."

echo
echo "[3/5] Checking administrative database access..."
sudo docker compose -f "$COMPOSE_FILE" exec -T mariadb \
    sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -N -e "SELECT VERSION();"'

echo
echo "[4/5] Creating the isolated test database..."

# Refuse to reuse an existing database.
EXISTING_DB="$(
    sudo docker compose -f "$COMPOSE_FILE" exec -T mariadb \
        sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -N -e "SHOW DATABASES;"'
)"

if printf '%s\n' "$EXISTING_DB" | grep -Fxq "$TARGET_DB"; then
    echo "ERROR: Target database already exists; refusing to overwrite it." >&2
    exit 1
fi

sudo docker compose -f "$COMPOSE_FILE" exec -T mariadb \
    sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "$1"' \
    sh "CREATE DATABASE \`$TARGET_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "PASS: Created $TARGET_DB."

echo
echo "[5/5] Restoring the SQL dump..."

if ! gzip -cd "$BACKUP_FILE" |
    sudo docker compose -f "$COMPOSE_FILE" exec -T mariadb \
        sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" "$1"' \
        sh "$TARGET_DB"; then
    echo "ERROR: Restore failed." >&2
    echo "The isolated test database has been retained for inspection: $TARGET_DB" >&2
    exit 1
fi

echo "PASS: SQL import completed."

echo
echo "========== RESTORE VERIFICATION =========="

sudo docker compose -f "$COMPOSE_FILE" exec -T mariadb \
    sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" "$1" -e "
        SELECT COUNT(*) AS restored_table_count
        FROM information_schema.tables
        WHERE table_schema = DATABASE();

        SELECT COUNT(*) AS restored_user_count
        FROM users;

        SELECT id, name, email, role, is_active
        FROM users
        ORDER BY id;
    "' sh "$TARGET_DB"

echo
echo "Restore test completed."
echo "Test database retained for review: $TARGET_DB"
echo "Live database was not targeted."
