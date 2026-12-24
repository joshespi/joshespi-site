<?php

namespace App\Livewire;

use App\Enums\IntakeEmail;
use App\Enums\IntakeSection;
use App\Jobs\PushIntakeToTracker;
use App\Jobs\SendIntakeEmail;
use App\Models\Intake;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Throwable;

class IntakeForm extends Component
{
    // The option lists the <select>s render and the validator checks against.
    // Kept here so a value can never appear in the markup without being
    // accepted, or be accepted without appearing in the markup.
    public const BUDGETS = [
        'Under $500',
        '$500–$1,500',
        '$1,500–$5,000',
        '$5,000+',
        'Not sure',
    ];

    public const TIMELINES = [
        'ASAP',
        'Within 2 weeks',
        'Within a month',
        'Flexible',
    ];

    // The catch-all service: asks no follow-up questions. A config key, named
    // here so the factory and tests don't repeat the string.
    public const OTHER_SERVICE = 'Not sure / other';

    public string $name = '';

    public string $email = '';

    public string $url = '';

    public string $service = '';

    public string $budget = '';

    public string $timeline = '';

    public string $wpAdminAccess = '';

    public string $hostingProvider = '';

    public string $currentHost = '';

    public string $startingPoint = '';

    public string $integrations = '';

    public string $stackLanguage = '';

    public string $message = '';

    public bool $submitted = false;

    // Honeypot. Hidden from people, irresistible to form-stuffing bots.
    public string $website = '';

    protected array $messages = [
        'message.min' => 'Please give a bit more detail — at least 20 characters.',
        'service.in' => 'Please pick one of the listed services.',
        'budget.in' => 'Please pick one of the listed budget ranges.',
        'timeline.in' => 'Please pick one of the listed timelines.',
    ];

    // Keys = submitted values, values = display labels. Group keys = optgroup labels.
    public static function serviceMenu(): array
    {
        $groups = [];

        foreach (config('intake.services') as $value => $service) {
            $groups[$service['group']][$value] = $service['label'] ?? $value;
        }

        return $groups;
    }

    public static function serviceValues(): array
    {
        return array_keys(config('intake.services'));
    }

    /** Whether the selected service asks the questions in this section. */
    public function shows(IntakeSection $section): bool
    {
        foreach (config('intake.services')[$this->service]['fields'] ?? [] as $listed) {
            // Listing a nested section brings its parent along, since the view
            // only renders it inside the parent's box.
            if ($listed === $section || $listed->parent() === $section) {
                return true;
            }
        }

        return false;
    }

    public function submit(): void
    {
        // A browser never fills a hidden field. Report success so the bot has
        // no signal to tune against, and send nothing.
        if ($this->website !== '') {
            $this->submitted = true;

            return;
        }

        $key = 'intake:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('form', 'Too many submissions — please wait a few minutes before trying again.');

            return;
        }

        // Laravel skips max:255 on a whitespace-only string, so trim the optional
        // answers first: a blank one is then dropped instead of saved.
        foreach (['url', ...array_keys($this->visibleFields())] as $property) {
            $this->{$property} = trim($this->{$property});
        }

        // Validate first — a failed validation is a typo, not a submission,
        // and should not burn one of the five attempts.
        try {
            $this->validate($this->validationRules());
        } catch (ValidationException $e) {
            // The view moves focus to the first invalid field on this event.
            $this->dispatch('intake-invalid');

            throw $e;
        }

        RateLimiter::hit($key, 300);

        // Saved before anything is emailed: the row is the lead. The mail and
        // the tracker push are queued jobs, so the visitor never waits on SMTP
        // or the tracker. Failures are recorded on the row. The worker retries
        // transient failures. The admin page, intake:resend and intake:push
        // provide manual recovery.
        $intake = Intake::create([
            'name' => $this->name,
            'email' => $this->email,
            'url' => $this->url ?: null,
            'service' => $this->service,
            'budget' => $this->budget,
            'timeline' => $this->timeline,
            'message' => $this->message,
            'details' => $this->extraDetails() ?: null,
        ]);

        // The row is saved, so a queue that can't take the jobs (missing jobs
        // table, or a sync connection running them inline) must not cost the
        // visitor their submission. intake:resend and intake:push pick it up.
        try {
            foreach (IntakeEmail::cases() as $email) {
                SendIntakeEmail::dispatch($intake, $email);
            }

            if (Intake::trackerConfigured()) {
                PushIntakeToTracker::dispatch($intake);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $this->submitted = true;
    }

    public function render()
    {
        return view('livewire.intake-form');
    }

    private function validationRules(): array
    {
        $rules = [
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:150',
            'url' => 'nullable|string|max:255',
            'service' => ['required', 'string', Rule::in(self::serviceValues())],
            'budget' => ['required', 'string', Rule::in(self::BUDGETS)],
            'timeline' => ['required', 'string', Rule::in(self::TIMELINES)],
            'message' => 'required|string|min:20|max:3000',
        ];

        // Section answers are only checked while their section shows: a
        // hidden one is never saved.
        foreach ($this->visibleFields() as $property => [, $fieldRules]) {
            $rules[$property] = $fieldRules;
        }

        return $rules;
    }

    /** The service-specific answers, labelled for display. */
    private function extraDetails(): array
    {
        $details = [];

        // Required answers already passed validation, so only blanks are left out.
        foreach ($this->visibleFields() as $property => [$label]) {
            if ($this->{$property} !== '') {
                $details[$label] = $this->{$property};
            }
        }

        return $details;
    }

    /** The fields of every section the selected service shows, in section order. */
    private function visibleFields(): array
    {
        $fields = [];

        foreach (IntakeSection::cases() as $section) {
            if ($this->shows($section)) {
                $fields += $section->fields();
            }
        }

        return $fields;
    }
}
