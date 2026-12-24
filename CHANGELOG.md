# Changelog

Notable changes to this site. The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).

Releases from 1.0.1 on are named by version tag. Older ones are named by date and short build hash.

Changes before 2026-11-24 are in git history.

## [1.0.1] - 2026-12-23

### Added

- Site spec in `docs/spec.md`, and README steps for deleting a client's data.

### Changed

- The privacy page now covers server logs, the project tracker and backups, and says when deleted data leaves the backups.
- `restore.sh` checks the backup files before touching anything, stops the app, scheduler and queue while it runs, and refuses a database backup with no matching storage archive.

### Fixed

- SQLite backups are now a consistent snapshot, so a write during the backup can no longer corrupt the copy.
- A failed backup no longer leaves a partial pair of files behind.
- A restore removes leftover SQLite journal files, which could have corrupted the restored database.
- The privacy and terms pages show a fixed "Last updated" date instead of today's date.
- A site URL of only spaces on the intake form is now dropped instead of saved.

## 2026-12-23 (6a3bea7)

### Added

- This changelog.

### Changed

- Intake delivery failure rules (permanent vs. transient, log level) moved into a `DeliveryChannel` class.
- Intake form section names are now an `IntakeSection` enum, used by `config/intake.php` and the form.
- Each `IntakeSection` now lists its own fields (rules and saved label), so the form validates and saves section answers in one loop.
- CI now deploys to the server `apps` instead of core-services.

### Security

- Updated `league/commonmark` to 2.11.2, which fixes a memory exhaustion advisory that was failing the CI dependency audit.

## 2026-12-08 (431fc6a)

### Added

- OmniGeek blog card, with image, on the work page.

### Fixed

- Asset URLs no longer come out as `http://` for visitors outside the LAN: nginx now passes its own peer to PHP as `REMOTE_ADDR`.
- The deploy script restarts nginx after a rebuild, so config template changes take effect.
- The container entrypoint no longer sets the exec bit on tracked files, which made the next deploy refuse to run.

## 2026-12-07 (06d039b)

### Added

- CI checks on every PR and push (Pint, `composer audit`, asset build, tests).
- Deploys through a self-hosted runner, triggered by a `v*` tag or a merged PR labelled `deploy`, with rollback to the previous commit.

### Changed

- The services offered on the intake form, and the follow-up questions each one shows, are driven by `config/intake.php`.
- The nginx trusted proxy IP comes from `TRUSTED_PROXY_IP` in `.env`. **Required:** Docker Compose will not start without it.
- Updated Composer dependencies.

### Fixed

- Intake email and tracker jobs that hit a permanent error now fail at once instead of retrying; transient errors are still retried.
- Optional intake text fields now limit input length and show validation errors.

## 2026-11-29 (7e9f865)

### Added

- Queue worker container (`joshespi_queue`).

### Changed

- Intake emails and the tracker push run as queued jobs, with failures recorded on the intake and retried by the worker.
- Refactored site styles and page views.

## 2026-11-28 (60923e3)

### Changed

- Updated the resume PDF.
- `/resume` is served with an ETag and no longer sets cookies.

## 2026-11-27 (a396843)

### Added

- `/resume` link on the about page, serving the resume PDF inline.

### Changed

- Game mods are shown as cards on the work page.
- Refreshed the project images on the work page.

## 2026-11-24 (0f7f6f0)

### Added

- Intakes are pushed to Tradesman Tracker, with an `intake:push` command to send any it has not received.
- Deploy script (`scripts/deploy.sh`) that backs up before updating the running stack.

### Changed

- Public pages restyled as a studio portfolio.
- The `intake:push` and `intake:resend` commands share one retry loop.

### Fixed

- Deploys now always rebuild front-end assets, so style and template edits reach the live site.
