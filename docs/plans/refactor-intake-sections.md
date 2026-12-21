> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Intake form section refactors

Found during a review of the `IntakeSection` enum / `DeliveryChannel` refactor.
A judgement call, not a bug.

## 1. Let `IntakeSection` own each section's rules and saved labels

**Why:** Each follow-up section's behaviour is spread over parallel `if
($this->shows(IntakeSection::X))` ladders: one in `validationRules()`, one in
`extraDetails()`, and one block per section in the view. Adding a section means
editing the enum, both ladders and the view, and the three can drift apart
(a rule with no saved label, or the reverse).

**Where:**
- `src/app/Enums/IntakeSection.php`: the enum (`parent()` already lives here)
- `src/app/Livewire/IntakeForm.php`: `validationRules()`, `extraDetails()`, the
  per-section public properties (`wpAdminAccess`, `hostingProvider`,
  `currentHost`, `startingPoint`, `integrations`, `stackLanguage`) and the
  `WP_ADMIN_ACCESS` / `STARTING_POINTS` option lists
- `src/resources/views/livewire/intake-form.blade.php`: the per-section blocks

**Proposed approach:** Give each section a list of its fields, e.g.
`IntakeSection::fields(): array` returning `property => [rules, saved label,
required?]`. Then `validationRules()` and `extraDetails()` each become one loop
over the visible sections. The view blocks can stay hand-written (their markup
differs: radios vs text inputs) and keep calling `shows()`.

**Door:** two-way. Internal only. The saved `details` keys and their order must
stay exactly as they are, since they are stored on existing rows and shown in
the admin page and emails.

**Risks / open questions:**
- The rules reference `IntakeForm::WP_ADMIN_ACCESS` and `STARTING_POINTS`;
  decide whether those option lists move onto the enum too.
- Optional fields are only saved when filled, required ones always; the field
  spec needs to carry that difference.
- Only five sections today; worth it mostly if more services are coming.

**Suggested scope:** In: enum, `validationRules()`, `extraDetails()`, tests.
Out: the view markup, the saved `details` shape, which sections each service
shows.

**Tests to keep green / extend:** `src/tests/Feature/IntakeFormTest.php`
(section visibility, 255-char caps, nested sections, saved details). Verify with:

```powershell
docker compose run --rm --no-deps --entrypoint "" joshespi_app php artisan test --compact
```
