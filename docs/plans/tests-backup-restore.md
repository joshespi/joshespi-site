> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Plan: test the backup and restore scripts

## Automate the backup and restore checks

**Why**: `scripts/backup.sh` and `scripts/restore.sh` are the only way back from a
bad migration or a lost database, and nothing tests them. On 2026-12-23 they were
checked by hand in a throwaway Docker stack with SQLite. That will not catch the
next regression. The MariaDB branches were not run at all.

**Where**: `scripts/backup.sh`, `scripts/restore.sh`, `scripts/_env.sh`, a new
`tests/scripts/` folder at the repo root, and `.github/workflows/ci.yml`.

**Proposed approach**: Use bats (the `bats/bats` image, or the Ubuntu package in
CI). Each test copies `scripts/` into a temporary folder with its own `.env` and
a small `docker-compose.yml`. That file needs the services `joshespi_app`,
`joshespi_scheduler` and `joshespi_queue`, all running `sleep infinity` on a PHP
image, with `./src` mounted at `/var/www/html` and that path as the working
directory. Use a separate compose project name and set no `container_name`, so a
test can never touch the real stack. The scripts find their root from their own
path, so they need no changes.

**Behaviors to cover**:

- Backup, change the data, restore: the old rows and old files come back, the
  database keeps its owner and mode, and all three services run again.
- Backup works while the stack is stopped.
- A leftover `database.sqlite-wal` or `-journal` is removed by a restore.
- A failed snapshot exits non-zero and leaves no new file in `backups/`.
- Pruning keeps the newest `KEEP_LAST` pairs. A pruning error does not delete the
  new pair.
- A corrupt database archive, an empty one, and one without a `migrations` table
  are each refused before any service stops.
- A missing storage archive is refused before any service stops.
- A `database.sqlite` that is a symlink is refused, and its target is unchanged.
- A failure after the services stop prints the `docker compose start` hint.
- Answering anything but `y` changes nothing.
- MariaDB: a missing `DB_ROOT_PASSWORD` or a stopped `joshespi_db` is refused
  before any service stops, and one full backup and restore works.

Also add a ShellCheck step to CI: `shellcheck -S warning -x scripts/*.sh`. Only
`_env.sh`, `backup.sh` and `restore.sh` are known to pass; `deploy.sh` has not
been checked.

**Test command**: `bats tests/scripts`

**Door**: two-way. Tests and a CI step only.

**Risks / open questions**:

- The MariaDB branch looks for a container named exactly `joshespi_db`, which
  would clash with a real stack on the same machine. Run that test only in CI.
- Files written by the containers belong to www-data or root, so cleanup may have
  to delete them from inside a container.

**Suggested scope**: In: the tests and the CI step. Out: changing how the scripts
work, and tests for `deploy.sh`.
