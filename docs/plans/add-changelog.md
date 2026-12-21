> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Add a changelog

The repo has no tags, version files or changelog. Releases are named by the
short commit hash (`git rev-parse --short HEAD`), so there's no record of what
changed between deploys.

## 1. Create `CHANGELOG.md`

**Where:** `CHANGELOG.md` at the repo root.

**Format:** [Keep a Changelog](https://keepachangelog.com/en/1.1.0/):
an `## [Unreleased]` section at the top, then one section per release with
`Added` / `Changed` / `Fixed` / `Removed` groups as needed.

**Release headings:** there are no version numbers, so name each release by
date and build hash, e.g. `## 2026-12-08 (431fc6a)`. If version tags are adopted
later, switch to `## [X.Y.Z] - YYYY-MM-DD` from then on and leave the older
entries alone.

**First entries:** write them from `git log --oneline main`, grouping commits by
deploy and leaving out merge commits and noise ("fix", "formatting", "clean up").
Recent work to cover:
- Intake form: config-driven services, queued emails and tracker push, permanent
  vs transient delivery failures, `IntakeSection` enum and `DeliveryChannel`
- Site: styles and page view refactor, `/resume` PDF with ETag, game mods as
  cards on the work page, omnigeek work image
- Infra: runner deploys, nginx trusted proxy IP from `.env`, nginx peer as
  `REMOTE_ADDR`, deploy script and entrypoint fixes

Don't make up entries for older history. Start the file at a cutoff point and say
so in one line, e.g. "Changes before 2026-11 are in git history."

## 2. Keep it current

Add an `Unreleased` entry with each PR, and rename it to the dated build heading
when deploying. The `espi-commit` skill already handles this once the file exists.

**Door:** two-way. Docs only.
