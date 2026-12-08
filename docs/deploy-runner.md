# CI deploys: runner and server

`.github/workflows/ci.yml` tests every PR and push on GitHub's runners. A `v*`
tag on main, or a merged PR labelled `deploy`, then runs the `deploy` job on a
self-hosted runner in the homelab. That job SSHes to core-services
(`joshe@192.168.86.42`) and calls `deploy-app joshespi <ref>`. If that fails,
the job calls `deploy-app joshespi rollback`, which puts the code back on the
previous commit if that deploy got as far as checking out new code.

Same setup as tvtime, omnigeek and the ledger. Only the repo, runner name,
labels and `deploy-app` case are new.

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

The deploy key's `authorized_keys` line on core-services already runs
`/usr/local/bin/deploy-app` as a forced command. Add a `joshespi` case next to
`tvtime` (match how the script splits `$SSH_ORIGINAL_COMMAND` into app and
ref):

```bash
joshespi)
  cd /home/joshe/hdd-storage/joshespi-site    # the existing prod checkout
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
cd /home/joshe/hdd-storage/joshespi-site
git remote -v                      # deploy.sh fetches from origin
git status --untracked-files=no    # must be clean
grep TRUSTED_PROXY_IP= .env        # must be set: compose refuses every command while it is blank
docker compose ps                  # joshe can run docker
bash scripts/deploy.sh --no-pull   # deploy the current checkout end to end
```

## 4. First deploy

Push a tag on main (`git tag v<version> && git push origin v<version>`) or
merge a PR with the `deploy` label, then watch the Actions tab.

## 5. When a deploy fails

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
