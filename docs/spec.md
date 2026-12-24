# joshespi.com spec

What the site is meant to do. Use it to check whether a change does what was
intended. How to run and deploy it is in the [README](../README.md) and
[deploy-runner.md](deploy-runner.md).

If the code and this spec disagree, one of them is wrong: decide which, then fix it.

## Purpose

The site brings in paid freelance work: WordPress, Laravel and DevOps projects.
Success is a qualified intake that leads to a written quote. The work page, about
page and resume support that by showing experience.

## Public pages

- The pages are Home, Services, Work, About, Privacy and Terms. One list drives
  the routes, sitemap, header and footer navigation and 404 page. It also says
  which navigation shows a page: Home is not in the footer, and Privacy and Terms
  are only in the footer.
- Pages are cacheable for an hour, except Services. It holds the intake form and
  must never be cached publicly.
- `/resume` shows the resume PDF in the browser and saves as
  `Josh_Espinoza_Resume.pdf`. The URL never changes and it sets no cookies.
- `/sitemap.xml` lists every public page. `/up` is the health check.
- Unknown URLs, expired sessions and server errors show branded pages. On the
  intake form and admin screens, an expired session shows a prompt to refresh
  instead. While the app is restarting, visitors get a maintenance page with
  status 503.
- The site promises a written response within 1 business day of an intake.

## Intake form

The form is at `/services#intake`. A visitor needs no account.

| Field                  | Required | Limits                                                     |
| ---------------------- | -------- | ---------------------------------------------------------- |
| Name                   | Yes      | 100 characters                                             |
| Email                  | Yes      | Valid address, 150 characters                              |
| Service                | Yes      | One of the listed services                                 |
| Site URL               | No       | 255 characters; a scheme such as `https://` is not needed  |
| Budget                 | Yes      | One of the listed ranges                                   |
| Timeline               | Yes      | One of the listed options                                  |
| Message                | Yes      | 20 to 3,000 characters                                     |
| Service-specific extra | Varies   | A listed choice (required) or up to 255 characters of text |

Services are defined in `src/config/intake.php`. The chosen service decides which
extra questions appear:

| Section        | Asks                                     | Appears for                                        |
| -------------- | ---------------------------------------- | -------------------------------------------------- |
| WordPress      | WP admin access (required), hosting      | WordPress services and the WordPress audit         |
| Current host   | Host being migrated from                 | Site migration, with the WordPress questions       |
| Development    | Starting point (required)                | Plugins, Laravel apps, internal tools              |
| Integrations   | Integrations or APIs needed              | API integration, with the Development questions    |
| DevOps         | Stack or language                        | Docker, server setup, CI/CD                        |

"Not sure / other" asks nothing extra. Answers to questions that are not showing
are neither checked nor saved. Blank optional answers are not saved.

- Validation errors appear next to their fields, and focus moves to the first one.
- Each client IP can submit 5 times; the limit clears 5 minutes after the first
  of them. Failed validation does not count.
- A hidden field catches bots. If it is filled in, the form reports success but
  saves and sends nothing.

## Delivery

The intake is saved first. Everything else happens afterwards, in queued jobs, so
the visitor never waits for email or the tracker. If the jobs cannot be queued,
the visitor still sees success, because the intake is already saved.

| Delivery     | Goes to                 | Contains                                                        |
| ------------ | ----------------------- | --------------------------------------------------------------- |
| Notification | `INTAKE_NOTIFY_ADDRESS` | Name, email, service, budget, timeline and a link to the admin  |
| Receipt      | The client              | Fixed wording plus service, budget and timeline                 |
| Tracker push | Tradesman Tracker       | The full intake, as JSON                                        |

- Replies to the notification go to the client. Replies to the receipt go to
  `INTAKE_NOTIFY_ADDRESS`.
- The receipt never contains text the visitor typed. Otherwise anyone could use
  the form to send their own words from this domain to any address.
- The tracker push is off unless both `TRACKER_URL` and `TRACKER_TOKEN` are set.
  It posts to `/api/v1/intakes` with a bearer token. The fields are `external_id`
  (`joshespi-site-<id>`), `name`, `email`, `url`, `service`, `budget`, `timeline`,
  `message` and `details`. The tracker must ignore a repeated `external_id`, so
  sending twice is safe.

Each delivery records on the intake when it succeeded, or its last error:

- **Temporary failures** are retried after 30 seconds, 2 minutes and 10 minutes,
  for 4 attempts in all.
- **Permanent failures** stop at once: a missing or malformed address, bad mail
  settings, an SMTP 5xx reply, or a tracker 4xx reply other than 408 and 429.
- Anything still unsent can be retried from the command line. Emails can also be
  resent from the admin. Bulk retries skip intakes marked as spam.

## Admin

`/admin` is the main place to work an intake. The tracker is an alpha that gets a
one-way copy of new intakes; status, notes and deletions do not sync. The plan is
to move this work into the tracker as it matures. Until then, nothing in `/admin`
may depend on the tracker.

- Accounts are created, and passwords reset, only with `php artisan admin:user`.
  Passwords are at least 12 characters.
- After 5 failed logins, an IP is locked out for up to a minute.
- The list shows 25 intakes per page, newest first. It can be searched by name,
  email or service, and filtered by status or unsent email. The unsent filter
  leaves out spam.
- An intake's page shows everything submitted, plus notes and the state of both
  emails. From there the owner can change the status, add or delete notes, resend
  either email, reply by email, or delete the intake and its notes.
- Statuses are New, Reviewing, Quoted, Accepted, In progress, Done, Declined and
  Spam. Any status can change to any other.
- A submitted URL is a link only if it is `http` or `https`.
- Admin pages ask search engines not to index them.

## Commands

Run with `php artisan` in the app container.

| Command         | Does                                                                       |
| --------------- | -------------------------------------------------------------------------- |
| `admin:user`    | Creates an admin login or resets its password                              |
| `intake:list`   | Lists the newest intakes, or non-spam with unsent email (`--failed`)       |
| `intake:resend` | Retries unsent emails, for all intakes or given ids; `--force` sends again |
| `intake:push`   | Pushes intakes the tracker has not received, or given ids                  |
| `mail:test`     | Sends a test email; also runs every Monday at 09:00 UTC                    |

The weekly test keeps the mail provider from expiring an unused login.

## Data and privacy

- Intakes are kept only as long as needed to finish the work, or to decide there
  will be none. The owner deletes them by hand; nothing expires automatically.
- A client can ask for deletion by email. The privacy page promises confirmation
  within 7 business days.
- Client data is used only to answer the inquiry. It is not sold or used for
  marketing.

## Deploys and backups

- Every PR and push to main is checked: code style, dependency audit, asset build, tests
  and Docker image build.
- A deploy needs passing checks, plus either a `v*` tag on main or a merged PR
  labelled `deploy`. It can also be run by hand on the server.
- Each deploy backs up before migrating, unless told to skip it, and only one
  runs at a time. It refuses to run if tracked files were edited on the server,
  and ends with a health check. A rollback takes no backup.
- If a CI deploy fails after changing the code, the code goes back to the previous
  commit. Database migrations are not undone.
- A backup is the database plus `storage/app`, kept on the same server. The newest
  14 are kept, counting both nightly and pre-deploy backups. The privacy page's
  promise of about 14 days depends on the nightly backup running. Restoring is
  manual.

There is no uptime or data-loss target. The site has had no real intakes yet, so
downtime is not a concern. Set a target once intakes start arriving.

## Constraints

- A valid submission is never lost because email, the tracker or the queue failed.
- The client IP is believed only when it comes through the configured reverse
  proxy or Docker's own network. A visitor cannot choose their own IP to get
  around rate limits.
- TLS ends at the reverse proxy, which runs on a different machine.
- Development and production both use SQLite. MariaDB is supported but optional.
- Service names and extra-question labels are stored on saved intakes. Renaming
  one does not change old records.

## Out of scope

The site deliberately does not have:

- Client accounts: no sign-up, client login or portal. The only login is the admin's.
- Payments: no checkout or invoicing. Clients pay through a Stripe link sent by email.
- Calls, chat and booking: no phone contact, live chat or scheduling. All client
  contact is in writing, which leaves a record for both sides.
- Tracking and marketing: no analytics, tracking cookies, mailing list or newsletter.
