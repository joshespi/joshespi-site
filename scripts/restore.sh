#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

BACKUP_DIR="$ROOT_DIR/backups"
STEP_BACK="${1:-0}"

if ! [[ "$STEP_BACK" =~ ^[0-9]+$ ]]; then
  echo "ERROR: argument must be a non-negative integer (steps back from latest)" >&2
  exit 1
fi

INDEX=$((STEP_BACK + 1))
DB_FILE="$(ls -1t "$BACKUP_DIR"/joshespi-db-*.sql.gz 2>/dev/null | sed -n "${INDEX}p" || true)"
if [ -z "$DB_FILE" ]; then
  echo "ERROR: couldn't find a backup $STEP_BACK step(s) back in $BACKUP_DIR" >&2
  exit 1
fi

STAMP="$(basename "$DB_FILE" | sed 's/^joshespi-db-//; s/\.sql\.gz$//')"
STORAGE_FILE="$BACKUP_DIR/joshespi-storage-$STAMP.tar.gz"
if [ ! -f "$STORAGE_FILE" ]; then
  echo "ERROR: $DB_FILE has no matching storage archive ($STORAGE_FILE)" >&2
  exit 1
fi

echo "About to restore (step back: $STEP_BACK):"
echo "  DB:      $DB_FILE"
echo "  Storage: $STORAGE_FILE"
echo "This wipes the current DB contents and src/storage/app."
read -r -p "Continue? [y/N] " ans
[[ "$ans" =~ ^[Yy]$ ]] || { echo "Aborted."; exit 0; }

# shellcheck source=scripts/_env.sh
. "$ROOT_DIR/scripts/_env.sh"
load_env

DB_CONNECTION="${DB_CONNECTION:-sqlite}"

# The app, scheduler and queue all hold the database open, so none may run while
# it is replaced.
SERVICES=(joshespi_app joshespi_scheduler joshespi_queue)
UNPACKED="$BACKUP_DIR/.restore-$STAMP.sqlite"
STOPPED=0
cleanup() {
    local status=$?
    rm -f "$UNPACKED"
    if [ "$status" -ne 0 ] && [ "$STOPPED" = 1 ]; then
        echo "ERROR: restore failed part way. Fix the cause and run it again, or start the site with: docker compose start ${SERVICES[*]}" >&2
    fi
}
trap cleanup EXIT

# Check everything that can be checked before touching anything, while the site
# is still up.
echo "[$(date -Is)] Checking backup files..."
tar -tzf "$STORAGE_FILE" >/dev/null
if [ "$DB_CONNECTION" = "sqlite" ]; then
    gunzip -c "$DB_FILE" > "$UNPACKED"
    # shellcheck disable=SC2016 # $argv and $db are PHP's, not the shell's
    # An empty file is a valid, empty database, so also look for a table every
    # copy of this app has. A missing table throws, which fails the check.
    if ! in_app php -r '
            $db = new PDO("sqlite:" . $argv[1]);
            $db->query("SELECT 1 FROM migrations LIMIT 1");
            exit($db->query("PRAGMA integrity_check")->fetchColumn() === "ok" ? 0 : 1);
        ' "/backup/$(basename "$UNPACKED")"; then
        echo "ERROR: could not confirm $DB_FILE is a healthy copy of the site database. Nothing was changed." >&2
        exit 1
    fi
else
    require_mariadb
    gunzip -t "$DB_FILE"
fi

echo "[$(date -Is)] Stopping app, scheduler and queue..."
STOPPED=1
docker compose stop "${SERVICES[@]}" >/dev/null

echo "[$(date -Is)] Restoring database..."
if [ "$DB_CONNECTION" = "sqlite" ]; then
    # The side files are left behind by a killed process. SQLite would replay
    # them into the restored file and corrupt it. Overwriting the database in
    # place keeps its owner and mode.
    # shellcheck disable=SC2016 # $1 and $2 belong to the inner shell
    in_app sh -c '
        set -e
        # www-data owns this directory; never let root write through a link there.
        [ ! -L "$2" ] || { echo "ERROR: $2 is a symlink" >&2; exit 1; }
        rm -f "$2-journal" "$2-wal" "$2-shm"
        cat "$1" > "$2"
    ' sh "/backup/$(basename "$UNPACKED")" "$SQLITE_IN_APP"
else
    gunzip -c "$DB_FILE" \
        | docker exec -i joshespi_db mariadb -u root -p"$DB_ROOT_PASSWORD" joshespi
fi

echo "[$(date -Is)] Restoring storage/app..."
# shellcheck disable=SC2016 # $1 belongs to the inner shell
in_app sh -c 'rm -rf storage/app && tar -xzf "$1"' sh "/backup/$(basename "$STORAGE_FILE")"

echo "[$(date -Is)] Starting app, scheduler and queue..."
docker compose start "${SERVICES[@]}" >/dev/null

echo "[$(date -Is)] Done. Restored from stamp $STAMP."
