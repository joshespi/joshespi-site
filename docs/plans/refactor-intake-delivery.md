> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Intake form and delivery refactors

Found during a review of the config-driven intake services and the
permanent/transient delivery-failure change. Both are judgement calls, not bugs.

## 1. Replace bare section-name strings with an `IntakeSection` enum

**Why:** The follow-up question sections (`wordpress`, `currentHost`,
`development`, `integrations`, `devops`) are bare strings repeated across the
component, the view, the config and the tests. Adding or renaming a section
means editing about five places, and a typo in the view or config fails
silently (the section just never shows).

**Where:**
- `src/app/Livewire/IntakeForm.php`: `SECTIONS` (name => parent map), `shows()`,
  `validationRules()`, `extraDetails()`
- `src/resources/views/livewire/intake-form.blade.php`: `$this->shows('...')` calls
- `src/config/intake.php`: each service's `fields` list
- `src/tests/Feature/IntakeFormTest.php`:
  `test_every_configured_section_is_one_the_component_knows`, nested-section test

**Proposed approach:** Add a string-backed enum `App\Enums\IntakeSection`
(the repo already uses `App\Enums\IntakeEmail` this way) with a `parent(): ?self`
method replacing the `SECTIONS` map. `shows()` takes an `IntakeSection`. Config
`fields` lists can use enum cases (`IntakeSection::WordPress`) or keep strings
mapped through `IntakeSection::from()`; enum cases give a hard failure at config
load for a bad name, which could replace the guard test.

**Risks / open questions:**
- Enum cases in config are fine with `config:cache` (they serialize via
  `var_export` as `\App\Enums\IntakeSection::X`), but confirm on the PHP version
  in the image.
- Blade gets slightly noisier: `shows(IntakeSection::Development)`.
- Decide whether `extraDetails()` labels ('WP admin access' etc.) also move onto
  the enum or stay in the component.

**Suggested scope:** In: enum, component, view, config, tests. Out: changing
which questions each service asks, or the saved `details` keys (they are stored
on existing rows).

## 2. Bundle `recordAttempt()`'s per-channel parameters

**Why:** `Intake::recordAttempt()` now takes six parameters. Four of them
(`sentColumn`, `errorColumn`, `logLevel`, `failureMessage`) always travel
together per delivery channel, and `IntakeEmail` already owns two of them
(`sentAtColumn()`, `errorColumn()`). The tracker push passes the same four as
literals.

**Where:** `src/app/Models/Intake.php`: `deliver()`, `pushToTracker()`,
`recordAttempt()`; `src/app/Enums/IntakeEmail.php`.

**Proposed approach:** Introduce a small readonly value object, e.g.
`App\Support\DeliveryChannel` (sentColumn, errorColumn, logLevel,
failureMessage, isPermanent classifier), with named constructors
`forEmail(IntakeEmail)` and `tracker()`. `recordAttempt(DeliveryChannel $channel,
callable $send)`. Alternatively, give `IntakeEmail` the log level and message
and add a `Tracker` concept alongside; pick whichever reads simpler.

**Risks / open questions:**
- Only two callers; the payoff is modest. Worth it only if a third channel
  (another email or integration) is expected.
- Keep `isPermanent` close to the channel it classifies so the rules stay
  readable next to the send code.

**Suggested scope:** In: `Intake` model internals and the new value object.
Out: job classes, commands, admin page (public `deliver()` / `pushToTracker()` /
`try*()` signatures stay the same).

Verify both with:

```powershell
docker compose run --rm --no-deps --entrypoint "" joshespi_app php artisan test --compact
```
