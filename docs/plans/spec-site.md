> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Plan: write a spec for joshespi.com

## Write the site spec

**Why**: The repo has no spec. Reviews can check style but not whether a change
does what was intended. Intent is spread over the README, code comments, tests
and commit messages.

**Where**: Create `docs/spec.md` and link it from `README.md`.

**What the repo does, as far as the code shows**:

- Public site: pages listed in `src/config/pages.php`, a sitemap, and `/resume`,
  which serves a PDF inline (`src/routes/web.php`).
- Intake form (`src/app/Livewire/IntakeForm.php`): services and their follow-up
  sections come from `src/config/intake.php` and `src/app/Enums/IntakeSection.php`.
- Each intake is saved before any email is sent. Queued jobs then send a
  notification and a client receipt (`src/app/Jobs/SendIntakeEmail.php`), and
  push the intake to Tradesman Tracker (`src/app/Jobs/PushIntakeToTracker.php`).
  An empty `TRACKER_URL` disables the push.
- `src/app/Support/DeliveryChannel.php` separates permanent failures, which stop
  at once, from transient ones, which retry.
- Admin at `/admin`: lists and shows intakes and resends failed email. Accounts
  come only from `php artisan admin:user`.
- Operations: CI checks, deploys by tag or label to the server `apps`, code-only
  rollback, and backup and restore scripts.

**Proposed approach**: Describe behavior, not code. Suggested sections:

- Behaviors: public pages, intake form, delivery, admin, deploys, backups.
- Inputs and outputs: form fields and limits, both emails, the tracker payload,
  artisan commands.
- Constraints: an intake is never lost when mail fails; client IPs are trusted
  only from the reverse proxy; there is no sign-up; prod uses MariaDB, dev SQLite.
- Out of scope: filled in from the open questions.

**Sources**: `README.md`, `docs/deploy-runner.md`, `CHANGELOG.md`,
`src/tests/Feature/`, comments in `docker-compose.yml` and `scripts/deploy.sh`,
and commit history. Issues have not been checked.

**Door**: two-way. Documentation only.

**Risks / open questions** (only the owner can answer):

- Who is the site for, and what counts as success?
- How long should intakes be kept, and must clients be able to have theirs deleted?
- Is the tracker or `/admin` the main place to work an intake?
- How much downtime or data loss is acceptable?
- What will the site deliberately not do?

**Suggested scope**: In: one spec file and the README link. Out: code changes;
note any mismatch between code and intent as a separate item.
