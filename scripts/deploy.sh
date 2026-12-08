#!/usr/bin/env bash
# Brings the running stack up to date. Run from the repo root on the server:
#
#   scripts/deploy.sh                    # tip of main
#   DEPLOY_REF=v1.2.0 scripts/deploy.sh  # an exact tag or commit (what CI does)
#   scripts/deploy.sh --rollback         # undo the last deploy, if it failed
#
# CI reaches this through /usr/local/bin/deploy-app on the server; see
# docs/deploy-runner.md. A DEPLOY_REF or --rollback leaves the checkout on a
# detached HEAD, which is expected.
#
# Order: back up the database and storage BEFORE anything migrates, rebuild
# images only when Docker files changed, then (re)start the app container.
# docker/entrypoint.sh owns composer, migrate and the caches and runs on every
# container start, so a restart is the whole "install + migrate" step. The
# entrypoint skips the Vite build unless the lockfile changed, so the deploy
# runs `npm run build` itself. Then the scheduler and queue worker restart (both
# keep old code loaded) and /up is checked through nginx.
#
# Usage: scripts/deploy.sh [--no-pull] [--rebuild] [--skip-backup] [--rollback]
#
# Everything is inside main() so bash parses the whole file up front: the git
# checkout below can rewrite this very script mid-run, and bash otherwise reads
# scripts lazily line by line.
set -euo pipefail

# Two deploys at once would race on git, compose and the entrypoint. A second
# invocation waits for the lock for up to 10 minutes, then gives up. The lock
# lives in the checkout (gitignored), not a shared /tmp another user may own.
exec 9>"$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/.deploy.lock"
if ! flock -w 600 9; then
    echo "ERROR: another deploy is still running" >&2
    exit 1
fi

main() {
    local root_dir
    root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    cd "$root_dir"

    local pull=1 force_build=0 backup=1 rollback=0
    for arg in "$@"; do
        case "$arg" in
            --no-pull) pull=0 ;;
            --rebuild) force_build=1 ;;
            --skip-backup) backup=0 ;; # emergencies only: a fix must ship and the dump can wait
            --rollback) rollback=1 ;;
            *) echo "Usage: $0 [--no-pull] [--rebuild] [--skip-backup] [--rollback]" >&2; exit 2 ;;
        esac
    done

    if [ ! -f .env ]; then
        echo "No .env found in $root_dir. Copy .env.example and fill it in first." >&2
        exit 1
    fi

    # --- 1. Pick the code -----------------------------------------------------
    # Refuse to deploy over hand-edits to tracked files; a checkout would either
    # fail halfway or silently keep a stale hotfix. Untracked files (.env,
    # joshespi_db_data, backups, vendor, public/build) are fine.
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        echo "ERROR: tracked files were edited on this server — commit or discard them first:" >&2
        git status --short --untracked-files=no >&2
        exit 1
    fi

    local before after ref="${DEPLOY_REF:-}"
    before="$(git rev-parse HEAD)"

    # .deploy-previous is one line, "<from> <to> <state>", written by the last
    # deploy that moved the code. state is "pending" from the checkout until
    # /up passes, then "ok"; a rollback sets it to "rolled-back".
    if [ "$rollback" = 1 ]; then
        # Undo only a deploy that moved the code and then failed. CI calls this
        # after any failed deploy step, including one that died before its
        # checkout (lock, dirty tree, bad ref); rolling back then would take
        # the healthy live commit back a version. Code only: the database
        # stays on whatever schema the failed deploy migrated it to.
        local prev_from="" prev_to="" prev_state=""
        if [ -s .deploy-previous ]; then
            read -r prev_from prev_to prev_state < .deploy-previous || true
        fi
        if [ "$prev_state" != pending ] || [ "$prev_to" != "$before" ]; then
            echo "ERROR: nothing to roll back; no failed deploy left ${before:0:7} live" >&2
            if [ -n "$prev_from" ]; then
                echo "To go back anyway:  DEPLOY_REF=$prev_from scripts/deploy.sh" >&2
            fi
            exit 1
        fi
        backup=0 # the deploy being undone already took one
        echo "==> rolling back to ${prev_from:0:7}"
        git checkout --quiet --detach "$prev_from"
        # Recorded before anything else can fail, so a second rollback can't
        # bounce back onto the broken commit.
        echo "$prev_from $prev_to rolled-back" > .deploy-previous
    elif [ "$pull" = 1 ]; then
        echo "==> git fetch"
        git fetch --quiet --force --tags origin
        if [ -n "$ref" ]; then
            git checkout --quiet --detach "$ref"
        else
            git merge --ff-only --quiet origin/main
        fi
    fi
    after="$(git rev-parse HEAD)"
    echo "==> ${before:0:7} -> ${after:0:7}"

    # Remember where we came from, so --rollback (and CI's rollback step) can
    # undo this deploy if it fails from here on. A deploy that changed no code
    # leaves the record alone: it has nothing of its own to undo.
    local recorded=0
    if [ "$rollback" = 0 ] && [ "$before" != "$after" ]; then
        echo "$before $after pending" > .deploy-previous
        recorded=1
    fi

    # Paths whose change means the images or service definitions need rebuilding.
    local rebuild=$force_build
    if [ "$before" != "$after" ] \
        && ! git diff --quiet "$before" "$after" -- Dockerfile docker docker-compose.yml; then
        echo "==> Docker files changed since ${before:0:7}"
        rebuild=1
    fi

    # --- 2. Back up -----------------------------------------------------------
    # Safety net before any migration runs. Skipped on a first deploy when there
    # is nothing to dump yet.
    if [ "$backup" = 1 ]; then
        if [ -f src/database/database.sqlite ] \
            || docker ps --format '{{.Names}}' | grep -qx joshespi_db; then
            echo "==> pre-deploy backup"
            scripts/backup.sh
        else
            echo "==> no database yet, skipping backup"
        fi
    fi

    # --- 3. Containers --------------------------------------------------------
    if [ "$rebuild" = 1 ]; then
        echo "==> docker compose up -d --build"
        docker compose up -d --build --remove-orphans
    else
        echo "==> docker compose up -d"
        docker compose up -d --remove-orphans
        # Code is bind-mounted, so unchanged images mean compose leaves the app
        # running as-is. Restarting re-runs the entrypoint (composer, npm,
        # migrate, caches) and reloads php-fpm.
        echo "==> restart app (runs entrypoint)"
        docker compose restart joshespi_app
    fi

    # The entrypoint does the whole install/build/migrate pass before php-fpm
    # starts, so wait on the container healthcheck (an fpm socket probe) rather
    # than on "running".
    echo "==> waiting for app to become healthy"
    local tries=0
    until [ "$(docker inspect --format '{{.State.Health.Status}}' joshespi_app 2>/dev/null || true)" = "healthy" ]; do
        tries=$((tries + 1))
        if [ "$tries" -gt 100 ]; then
            echo "ERROR: app did not become healthy" >&2
            docker compose logs --tail 50 joshespi_app >&2
            exit 1
        fi
        sleep 3
    done

    # The entrypoint only builds when package-lock.json changed or the manifest
    # is missing, so stylesheet/JS/Blade edits would otherwise never reach
    # public/build. Always build here.
    echo "==> npm run build"
    docker compose exec -T joshespi_app npm run build
    docker compose exec -T joshespi_app sh -c 'chown -R www-data:www-data public/build' || true

    # Both are long-running artisan processes that keep the old code loaded.
    echo "==> restart scheduler and queue"
    docker compose restart joshespi_scheduler joshespi_queue

    # docker/nginx.conf.template is bind-mounted and rendered at container
    # start. "compose up --build" does NOT recreate nginx for that: its image
    # and service definition are unchanged, so compose leaves it running on the
    # old rendered config. Restart it explicitly so template edits take effect.
    if [ "$rebuild" = 1 ]; then
        echo "==> restart nginx (re-renders its config template)"
        docker compose restart joshespi_nginx
    fi

    # --- 4. Smoke test --------------------------------------------------------
    # Laravel's built-in /up health route, through nginx. The port may be bound
    # to one LAN interface (JOSHESPI_BIND_ADDR), so ask compose where it is.
    local hostport host url
    hostport="$(docker compose port joshespi_nginx 80)"
    host="${hostport%:*}"
    case "$host" in ''|0.0.0.0|'[::]'|::) host=127.0.0.1 ;; esac
    url="http://${host}:${hostport##*:}/up"
    if curl -fsS -o /dev/null --max-time 15 "$url"; then
        if [ "$recorded" = 1 ]; then
            echo "$before $after ok" > .deploy-previous
        fi
        echo "==> /up OK — deployed ${after:0:7}"
    else
        echo "ERROR: health check $url failed" >&2
        docker compose logs --tail 50 joshespi_app >&2
        echo "To roll back:  scripts/deploy.sh --rollback" >&2
        exit 1
    fi
}

main "$@"
exit
