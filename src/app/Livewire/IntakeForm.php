<?php

namespace App\Livewire;

use App\Enums\IntakeEmail;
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

    public const WP_ADMIN_ACCESS = [
        'Yes',
        'Not yet',
        'Need help getting it',
        'No',
    ];

    public const STARTING_POINTS = [
        'Existing code to extend',
        'Starting from scratch',
    ];

    // The catch-all service: asks no follow-up questions. A config key, named
    // here so the factory and tests don't repeat the string.
    public const OTHER_SERVICE = 'Not sure / other';

    // The section names a service's `fields` list in config/intake.php may use,
    // mapped to the section each one is nested inside (null for top level).
    // Each gates one block of the view, one validation rule and one saved answer.
    // A nested section only shows when its parent does, because the view only
    // renders it inside the parent's box.
    public const SECTIONS = [
        'wordpress' => null,
        'currentHost' => 'wordpress',
        'development' => null,
        'integrations' => 'development',
        'devops' => null,
    ];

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
    public function shows(string $section): bool
    {
        // No fallback: a misspelled section name should fail loudly, not
        // quietly hide its questions.
        $parent = self::SECTIONS[$section];

        return in_array($section, config('intake.services')[$this->service]['fields'] ?? [], true)
            && ($parent === null || $this->shows($parent));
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

        // The optional free-text answers are saved into details and pushed to
        // the tracker, so they get the same cap as url. Only checked while
        // their section shows: a hidden one is never saved.
        $optionalText = 'nullable|string|max:255';

        if ($this->shows('wordpress')) {
            $rules['wpAdminAccess'] = ['required', Rule::in(self::WP_ADMIN_ACCESS)];
            $rules['hostingProvider'] = $optionalText;
        }

        if ($this->shows('currentHost')) {
            $rules['currentHost'] = $optionalText;
        }

        if ($this->shows('development')) {
            $rules['startingPoint'] = ['required', Rule::in(self::STARTING_POINTS)];
        }

        if ($this->shows('integrations')) {
            $rules['integrations'] = $optionalText;
        }

        if ($this->shows('devops')) {
            $rules['stackLanguage'] = $optionalText;
        }

        return $rules;
    }

    /** The service-specific answers, labelled for display. */
    private function extraDetails(): array
    {
        $details = [];

        if ($this->shows('wordpress')) {
            $details['WP admin access'] = $this->wpAdminAccess;
            if ($this->hostingProvider) {
                $details['Hosting provider'] = $this->hostingProvider;
            }
        }

        if ($this->shows('currentHost') && $this->currentHost) {
            $details['Current host'] = $this->currentHost;
        }

        if ($this->shows('development')) {
            $details['Starting point'] = $this->startingPoint;
        }

        if ($this->shows('integrations') && $this->integrations) {
            $details['Integrations / APIs'] = $this->integrations;
        }

        if ($this->shows('devops') && $this->stackLanguage) {
            $details['Stack / language'] = $this->stackLanguage;
        }

        return $details;
    }
}
