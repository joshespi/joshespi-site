#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

# shellcheck source=scripts/_env.sh
. "$ROOT_DIR/scripts/_env.sh"
load_env

BACKUP_DIR="$ROOT_DIR/backups"
mkdir -p "$BACKUP_DIR"

# The privacy page promises how long backups keep deleted data. Changing this
# means changing privacy.blade.php, README.md and docs/spec.md too.
KEEP_LAST="${KEEP_LAST:-14}"
STAMP="$(date +%Y%m%d-%H%M%S)"
DB_FILE="$BACKUP_DIR/joshespi-db-$STAMP.sql.gz"
STORAGE_FILE="$BACKUP_DIR/joshespi-storage-$STAMP.tar.gz"

DB_CONNECTION="${DB_CONNECTION:-sqlite}"

# A failed run must leave no half pair behind: restore.sh needs both files.
SNAPSHOT="$BACKUP_DIR/.snapshot-$STAMP.sqlite"
cleanup() {
    local status=$?
    rm -f "$SNAPSHOT"
    if [ "$status" -ne 0 ]; then
        # shellcheck disable=SC2046 # one word per pid
        kill $(jobs -p) 2>/dev/null || true
        wait
        rm -f "$DB_FILE" "$STORAGE_FILE"
    fi
}
trap cleanup EXIT

if [ "$DB_CONNECTION" = "sqlite" ]; then
    if [ ! -f "$ROOT_DIR/src/database/database.sqlite" ]; then
        echo "ERROR: SQLite file not found in $ROOT_DIR/src/database" >&2
        exit 1
    fi
    echo "[$(date -Is)] Dumping SQLite database..."
    # Never compress the live file: a write during the copy would tear it.
    # VACUUM INTO writes a consistent copy while the site keeps running.
    # shellcheck disable=SC2016 # $argv and $db are PHP's, not the shell's
    if ! in_app php -r '
            $db = new PDO("sqlite:" . $argv[1]);
            $db->exec("VACUUM INTO " . $db->quote($argv[2]));
        ' "$SQLITE_IN_APP" "/backup/$(basename "$SNAPSHOT")"; then
        echo "ERROR: SQLite snapshot failed" >&2
        exit 1
    fi
    gzip -c "$SNAPSHOT" > "$DB_FILE" &
else
    require_mariadb
    echo "[$(date -Is)] Dumping MariaDB database..."
    docker exec joshespi_db \
        mariadb-dump --single-transaction --quick --lock-tables=false \
        -u root -p"$DB_ROOT_PASSWORD" joshespi \
        | gzip -c > "$DB_FILE" &
fi
DB_PID=$!

echo "[$(date -Is)] Archiving storage/app..."
tar -czf "$STORAGE_FILE" -C "$ROOT_DIR/src" storage/app &
STORAGE_PID=$!

wait "$DB_PID"      || { echo "ERROR: database dump failed" >&2; exit 1; }
wait "$STORAGE_PID" || { echo "ERROR: storage archive failed" >&2; exit 1; }
# The pair is complete, so a pruning error below must not delete it.
trap 'rm -f "$SNAPSHOT"' EXIT

echo "[$(date -Is)] Pruning to last $KEEP_LAST of each..."
ls -1t "$BACKUP_DIR"/joshespi-db-*.sql.gz 2>/dev/null | tail -n +$((KEEP_LAST + 1)) | xargs -r rm --
ls -1t "$BACKUP_DIR"/joshespi-storage-*.tar.gz 2>/dev/null | tail -n +$((KEEP_LAST + 1)) | xargs -r rm --

echo "[$(date -Is)] Done."
echo "  DB:      $DB_FILE"
echo "  Storage: $STORAGE_FILE"
