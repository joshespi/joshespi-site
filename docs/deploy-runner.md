# CI deploys: runner and server

`.github/workflows/ci.yml` tests every PR and push on GitHub's runners. A `v*`
tag on main, or a merged PR labelled `deploy`, then runs the `deploy` job on a
self-hosted runner in the homelab. That job SSHes to the server `apps`
(`joshe@apps`) and calls `deploy-app joshespi <ref>`. If that fails,
the job calls `deploy-app joshespi rollback`, which puts the code back on the
previous commit if that deploy got as far as checking out new code.

Same setup as tvtime, omnigeek and the ledger. Only the repo, runner name,
labels and `deploy-app` case are new. The site used to run on core-services;
section 4 covers the move.

## 1. GitHub repo settings

- **Environments:** create `production`. Optional: limit it to `main` and `v*`
  tags, or add yourself as a required reviewer.
- **Labels:** create `deploy`.
- **Actions → General:** set fork PR workflows to **Require approval for all
  external contributors**. A fork PR runs its own copy of `ci.yml`, so it can
  ask for `[self-hosted, homelab, joshespi]` and run code as `runner`, which
  holds the deploy key and reaches the LAN. Approve only PRs you have read.

## 2. Runner (another instance, same machine as tvtime's)

A runner on a personal account belongs to one repo, so this repo needs its own.
Run it as the same `runner` user so it reuses `/home/runner/.ssh/deploy`.

`apps` must resolve on the runner machine, and the `runner` user's
`known_hosts` must hold its host key under that name. The job runs SSH with
`BatchMode=yes`, so it fails instead of asking about an unknown host. Check
from the runner machine, and compare the fingerprint with the one shown on the
server (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`) before accepting it:

```bash
getent hosts apps
sudo -u runner ssh -i /home/runner/.ssh/deploy joshe@apps    # accept the key once
```

Once section 3 is done, that login runs `deploy-app` instead of opening a shell.

Get a registration token: repo **Settings → Actions → Runners → New
self-hosted runner** (Linux x64). It shows the current version and checksum;
use those.

```bash
sudo -iu runner
mkdir ~/actions-runner-joshespi && cd ~/actions-runner-joshespi
curl -fsSLo runner.tgz https://github.com/actions/runner/releases/download/v<VERSION>/actions-runner-linux-x64-<VERSION>.tar.gz
echo "<SHA256>  runner.tgz" | sha256sum -c
tar xzf runner.tgz && rm runner.tgz
./config.sh --unattended \
  --url https://github.com/joshespi/joshespi-site \
  --token <TOKEN> \
  --name homelab-joshespi \
  --labels homelab,joshespi
exit
cd /home/runner/actions-runner-joshespi
sudo ./svc.sh install runner
sudo ./svc.sh start
```

## 3. Server: `deploy-app joshespi`

On `apps`, the deploy key's line in `/home/joshe/.ssh/authorized_keys` must run
`/usr/local/bin/deploy-app` as a forced command. If the key or the script is not
there yet, copy both from core-services. Never add the key without its
`command=` part: that would give the runner a full shell. Then add a `joshespi`
case (match how the script splits `$SSH_ORIGINAL_COMMAND` into app and ref):

```bash
joshespi)
  cd <checkout>    # full path of the prod checkout on apps
  case "$ref" in
    rollback) exec bash scripts/deploy.sh --rollback ;;
    ''|-*|*[!A-Za-z0-9._-]*) echo "bad ref" >&2; exit 2 ;;
  esac
  DEPLOY_REF="$ref" exec bash scripts/deploy.sh
  ;;
```

`scripts/deploy.sh` takes a lock, refuses to run over edited tracked files,
fetches and checks out the ref (detached HEAD), records the previous commit in
`.deploy-previous`, backs up the database and storage with `scripts/backup.sh`,
rebuilds if Docker files changed, restarts the app, scheduler and queue, and
checks `/up` through nginx. `joshe` needs to run docker, write `backups/` and
reach `origin` (`git remote -v` must point at GitHub).

Checks on the existing checkout before the first CI deploy:

```bash
cd <checkout>
git remote -v                      # deploy.sh fetches from origin
git status --untracked-files=no    # must be clean
grep TRUSTED_PROXY_IP= .env        # must be set: compose refuses every command while it is blank
docker compose ps                  # joshe can run docker
bash scripts/deploy.sh --no-pull   # deploy the current checkout end to end
```

## 4. Moving the site from core-services

CI now deploys only to `apps`. Until the reverse proxy points there, a CI
deploy does not change the live site. Do this before the next `v*` tag or
`deploy` label.

1. On `apps`, clone the repo. Copy `.env` from core-services, so `APP_KEY` and
   the database passwords stay the same. Check `JOSHESPI_BIND_ADDR`: if it is
   set, it must be an address of `apps`.
2. On `apps`, run `docker compose up -d --build`. When the app is healthy, run
   `docker compose stop joshespi_queue joshespi_scheduler`.
3. On core-services, stop everything but the database, so no new intake or
   queued job is missed. The site is down from here until step 6.

   ```bash
   docker compose stop joshespi_nginx joshespi_queue joshespi_scheduler joshespi_app
   scripts/backup.sh
   ```

4. Copy the newest pair from `backups/` on core-services to `backups/` on
   `apps`, then run `scripts/restore.sh` there.
5. On `apps`, run `bash scripts/deploy.sh --no-pull`. It migrates, starts the
   queue and scheduler, and checks `/up`. Confirm the intakes show in `/admin`.
6. Point the reverse proxy at `apps`, port 8081.
7. Add the backup cron line from the README on `apps`, and remove it on
   core-services. Leave the old stack stopped: a second queue worker or
   scheduler would send emails twice. Keep its data until the new server has
   good backups.

To go back before step 6, start the old stack again with `docker compose up -d`.
After step 6, new intakes exist only on `apps`, so going back loses them unless
the data is copied back.

## 5. First deploy

Push a tag on main (`git tag v<version> && git push origin v<version>`) or
merge a PR with the `deploy` label, then watch the Actions tab.

## 6. When a deploy fails

The rollback step returns the code to the previous commit only, and only when
the failed deploy had already checked out new code (`.deploy-previous` reads
`<from> <to> pending`). A deploy that failed earlier (lock, dirty tree, bad
ref) left the live commit alone, so the rollback refuses and fails the step
too. To undo a deploy that succeeded, deploy the older commit:
`DEPLOY_REF=<sha> scripts/deploy.sh`. Migrations
that ran stay run, and the database is not restored. The deploy's backup is
the newest pair in `backups/`. If the schema change itself is the problem,
restore it by hand with `scripts/restore.sh` (it restores the latest pair by
default).
