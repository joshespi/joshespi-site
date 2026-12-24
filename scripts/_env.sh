#!/usr/bin/env bash
# Sourced by backup.sh and restore.sh — do not execute directly.

# The SQLite database as in_app sees it. On the host it is src/database/.
# shellcheck disable=SC2034 # used by the scripts that source this
SQLITE_IN_APP=/var/www/html/database/database.sqlite

load_env() {
    local env_file="$ROOT_DIR/.env"
    if [ ! -f "$env_file" ]; then
        echo "ERROR: .env not found in $ROOT_DIR" >&2
        exit 1
    fi
    set -a
    # shellcheck disable=SC1090
    . "$env_file"
    set +a
}

# Runs a program in a one-off app container, with $BACKUP_DIR at /backup. It
# works while the stack is stopped, and it is root there, so it can replace files
# that belong to www-data; the user running these scripts often cannot.
in_app() {
    docker compose run --rm --no-deps -T -v "$BACKUP_DIR:/backup" \
        --entrypoint "$1" joshespi_app "${@:2}" </dev/null
}

require_mariadb() {
    : "${DB_ROOT_PASSWORD:?DB_ROOT_PASSWORD is not set in .env — uncomment and fill it first}"
    if ! docker ps --format '{{.Names}}' | grep -qx joshespi_db; then
        echo "ERROR: joshespi_db is not running. Bring the stack up first." >&2
        exit 1
    fi
}
