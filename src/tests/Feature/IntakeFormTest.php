<?php

namespace Tests\Feature;

use App\Enums\IntakeEmail;
use App\Enums\IntakeSection;
use App\Exceptions\IntakeNotifyAddressMissing;
use App\Jobs\PushIntakeToTracker;
use App\Jobs\SendIntakeEmail;
use App\Livewire\IntakeForm;
use App\Mail\IntakeConfirmation;
use App\Mail\IntakeNotification;
use App\Models\Intake;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\Concerns\RunsQueueWorker;
use Tests\TestCase;

class IntakeFormTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueueWorker;

    // Uses "Not sure / other" so no conditional fields are required
    private array $baseData = [
        'name' => 'Jane Client',
        'email' => 'jane@example.com',
        'service' => IntakeForm::OTHER_SERVICE,
        'budget' => '$500–$1,500',
        'timeline' => 'Flexible',
        'message' => 'My WordPress site loads very slowly and I need help fixing the performance issues.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Derived, not hardcoded: a literal '127.0.0.1' silently stops clearing
        // anything the day the test client reports a different address.
        RateLimiter::clear('intake:'.request()->ip());

        // Tests about a missing notify address override this themselves.
        config(['mail.intake_notify_address' => 'notify@example.com']);

        // phpunit.xml runs the queue synchronously, so emails go out inline and
        // tests can assert on them. Tests about queueing use Queue::fake().
    }

    /** A filled-in form. Pass overrides for the field under test. */
    private function form(array $overrides = [])
    {
        $component = Livewire::test(IntakeForm::class);

        foreach (array_merge($this->baseData, $overrides) as $field => $value) {
            $component->set($field, $value);
        }

        return $component;
    }

    public function test_valid_submit_sends_notification_email(): void
    {
        Mail::fake();

        $this->form()
            ->call('submit')
            ->assertSet('submitted', true);

        Mail::assertSent(IntakeNotification::class, fn ($mail) => $mail->hasTo('notify@example.com'));
    }

    public function test_valid_submit_sends_confirmation_to_the_client(): void
    {
        Mail::fake();

        $this->form()
            ->call('submit')
            ->assertSet('submitted', true);

        Mail::assertSent(IntakeConfirmation::class, fn ($mail) => $mail->hasTo('jane@example.com'));
    }

    public function test_valid_submit_stores_the_intake_and_records_both_emails(): void
    {
        Mail::fake();

        $this->form(['url' => 'https://example.com'])->call('submit');

        $intake = Intake::sole();
        $this->assertSame('Jane Client', $intake->name);
        $this->assertSame('https://example.com', $intake->url);
        $this->assertSame($this->baseData['message'], $intake->message);
        $this->assertSame('$500–$1,500', $intake->budget);
        $this->assertNotNull($intake->notification_sent_at);
        $this->assertNotNull($intake->confirmation_sent_at);
    }

    public function test_emails_are_queued_not_sent_during_the_request(): void
    {
        Mail::fake();
        Queue::fake();

        $this->form()->call('submit')->assertSet('submitted', true);

        // The lead is saved before the visitor's request finishes...
        $this->assertDatabaseCount('intakes', 1);
        Mail::assertNothingSent();

        // ...and the mail is left to the worker.
        Queue::assertPushed(SendIntakeEmail::class, 2);
        Queue::assertNotPushed(PushIntakeToTracker::class);
    }

    public function test_the_tracker_push_is_queued_when_configured(): void
    {
        Queue::fake();
        config(['services.tracker.url' => 'http://tracker.test', 'services.tracker.token' => 'ttk_abc']);

        $this->form()->call('submit');

        Queue::assertPushed(PushIntakeToTracker::class, 1);
    }

    public function test_an_unavailable_queue_never_costs_the_visitor_their_submission(): void
    {
        $this->mock(Dispatcher::class)
            ->shouldReceive('dispatch')
            ->andThrow(new RuntimeException('queue down'));

        $this->form()
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $this->assertDatabaseCount('intakes', 1);
    }

    public function test_service_specific_answers_are_stored_as_details(): void
    {
        Mail::fake();

        $this->form([
            'service' => 'Site Migration ($249)',
            'wpAdminAccess' => 'Yes',
            'hostingProvider' => 'SiteGround',
            'currentHost' => 'GoDaddy',
            'stackLanguage' => 'ignored: not a DevOps service',
        ])->call('submit')->assertHasNoErrors();

        $this->assertSame([
            'WP admin access' => 'Yes',
            'Hosting provider' => 'SiteGround',
            'Current host' => 'GoDaddy',
        ], Intake::sole()->details);
    }

    public function test_a_failed_send_is_recorded_and_thrown_for_the_worker_to_retry(): void
    {
        // A closed port simulates a temporarily unreachable SMTP relay.
        config([
            'mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1],
            'mail.default' => 'broken',
        ]);
        $this->freezeTime();
        $intake = Intake::factory()->undelivered()->create();

        $this->workOnce($job = new SendIntakeEmail($intake, IntakeEmail::Confirmation));

        $this->assertReleasedForRetry($job);

        $this->assertNull($intake->fresh()->confirmation_sent_at);
        $this->assertNotEmpty($intake->fresh()->confirmation_error);
    }

    #[TestWith([535])]
    #[TestWith([550])]
    public function test_permanent_smtp_rejection_stops_the_job(int $code): void
    {
        $intake = Intake::factory()->undelivered()->create();
        $failure = new TransportException('SMTP rejected the message', $code);
        Mail::shouldReceive('to')->once()->andThrow($failure);

        $this->workOnce(new SendIntakeEmail($intake, IntakeEmail::Confirmation));

        $this->assertFailedForGood($failure);
        $this->assertSame($failure->getMessage(), $intake->fresh()->confirmation_error);
    }

    public function test_a_malformed_recipient_stops_the_job(): void
    {
        $intake = Intake::factory()->undelivered()->create();
        $failure = new RfcComplianceException('Email "jane@" does not comply with addr-spec of RFC 2822.');
        Mail::shouldReceive('to')->once()->andThrow($failure);

        $this->workOnce(new SendIntakeEmail($intake, IntakeEmail::Confirmation));

        $this->assertFailedForGood($failure);
        $this->assertSame($failure->getMessage(), $intake->fresh()->confirmation_error);
    }

    #[TestWith(['notification', 'error'])]
    #[TestWith(['confirmation', 'warning'])]
    public function test_a_failed_email_is_logged_louder_when_it_is_my_notification(string $email, string $level): void
    {
        Log::spy();
        $intake = Intake::factory()->undelivered()->create();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('relay down'));

        $this->assertFalse($intake->tryDeliver(IntakeEmail::from($email)));

        Log::shouldHaveReceived('log')
            ->with($level, "Intake #{$intake->id}: {$email} email failed", ['error' => 'relay down'])
            ->once();
    }

    public function test_temporary_smtp_rejection_goes_back_to_the_worker(): void
    {
        $this->freezeTime();
        $intake = Intake::factory()->undelivered()->create();
        $failure = new TransportException('Mailbox busy, try again later', 451);
        Mail::shouldReceive('to')->once()->andThrow($failure);

        $this->workOnce($job = new SendIntakeEmail($intake, IntakeEmail::Confirmation));

        $this->assertReleasedForRetry($job);
        $this->assertSame($failure->getMessage(), $intake->fresh()->confirmation_error);
    }

    public function test_the_email_job_skips_an_email_that_already_went_out(): void
    {
        Mail::fake();
        $intake = Intake::factory()->create(['notification_sent_at' => now()]);

        (new SendIntakeEmail($intake, IntakeEmail::Notification))->handle();

        Mail::assertNothingSent();
    }

    public function test_failed_validation_asks_the_view_to_focus_the_first_error(): void
    {
        $this->form(['name' => ''])
            ->call('submit')
            ->assertDispatched('intake-invalid');
    }

    public function test_an_invalid_field_points_at_its_error_message(): void
    {
        $this->form(['name' => ''])
            ->call('submit')
            ->assertSeeHtml('aria-invalid="true" aria-describedby="name-error"')
            ->assertSeeHtml('id="name-error"')
            ->assertDontSeeHtml('aria-describedby="email-error"');
    }

    public function test_wp_service_requires_admin_access_answer(): void
    {
        $wpService = array_key_first(IntakeForm::serviceMenu()['WordPress — Fixed Price']);

        $this->form(['service' => $wpService])
            ->call('submit')
            ->assertHasErrors(['wpAdminAccess' => 'required']);
    }

    public function test_wp_security_audit_also_requires_admin_access(): void
    {
        $this->form(['service' => 'WordPress Security Audit'])
            ->call('submit')
            ->assertHasErrors(['wpAdminAccess' => 'required']);
    }

    public function test_custom_dev_service_requires_starting_point(): void
    {
        $devService = array_key_first(IntakeForm::serviceMenu()['Custom Development']);

        $this->form(['service' => $devService])
            ->call('submit')
            ->assertHasErrors(['startingPoint' => 'required']);
    }

    public function test_integrations_are_only_saved_for_an_api_service(): void
    {
        Mail::fake();

        // Typed while API Integration was selected, then the visitor switched.
        $this->form([
            'service' => 'Laravel Application',
            'startingPoint' => 'Starting from scratch',
            'integrations' => 'Stripe',
        ])->call('submit')->assertHasNoErrors();

        $this->assertSame(['Starting point' => 'Starting from scratch'], Intake::sole()->details);
    }

    public function test_submitted_flag_false_before_submit(): void
    {
        Livewire::test(IntakeForm::class)->assertSet('submitted', false);
    }

    public function test_name_is_required(): void
    {
        $this->form(['name' => ''])
            ->call('submit')
            ->assertHasErrors(['name' => 'required']);
    }

    public function test_email_must_be_valid(): void
    {
        $this->form(['email' => 'not-an-email'])
            ->call('submit')
            ->assertHasErrors(['email' => 'email']);
    }

    public function test_budget_is_required(): void
    {
        $this->form(['budget' => ''])
            ->call('submit')
            ->assertHasErrors(['budget' => 'required']);
    }

    public function test_timeline_is_required(): void
    {
        $this->form(['timeline' => ''])
            ->call('submit')
            ->assertHasErrors(['timeline' => 'required']);
    }

    public function test_message_must_be_at_least_20_characters(): void
    {
        $this->form(['message' => 'Too short'])
            ->call('submit')
            ->assertHasErrors(['message' => 'min']);
    }

    public function test_service_must_be_one_of_the_listed_options(): void
    {
        Mail::fake();

        $this->form(['service' => 'Wire me $10,000'])
            ->call('submit')
            ->assertHasErrors(['service' => 'in'])
            ->assertSet('submitted', false);

        Mail::assertNothingSent();
    }

    public function test_budget_must_be_one_of_the_listed_options(): void
    {
        $this->form(['budget' => 'A trillion dollars'])
            ->call('submit')
            ->assertHasErrors(['budget' => 'in']);
    }

    public function test_timeline_must_be_one_of_the_listed_options(): void
    {
        $this->form(['timeline' => 'Yesterday'])
            ->call('submit')
            ->assertHasErrors(['timeline' => 'in']);
    }

    public function test_configured_service_controls_the_menu_validation_and_saved_answers(): void
    {
        Queue::fake();
        config(['intake.services' => [
            'New offering' => ['label' => 'Custom service label', 'group' => 'New group', 'fields' => [IntakeSection::Development, IntakeSection::Integrations]],
            'Unlabelled offering' => ['group' => 'New group'],
        ]]);

        $this->form(['service' => IntakeForm::OTHER_SERVICE])
            ->assertSeeHtml('<optgroup label="New group">')
            ->assertSeeHtml('<option value="New offering">Custom service label</option>')
            ->assertSeeHtml('<option value="Unlabelled offering">Unlabelled offering</option>')
            ->assertDontSeeHtml('<option value="'.e(IntakeForm::OTHER_SERVICE).'">')
            ->call('submit')
            ->assertHasErrors(['service' => 'in'])
            ->set('service', 'New offering')
            ->assertSeeHtml('id="integrations"')
            ->assertDontSeeHtml('id="currentHost"')
            ->call('submit')
            ->assertHasErrors(['startingPoint' => 'required'])
            ->set('startingPoint', 'Starting from scratch')
            ->set('integrations', 'Billing API')
            ->call('submit')
            ->assertHasNoErrors();

        $intake = Intake::sole();
        $this->assertSame('New offering', $intake->service);
        $this->assertSame([
            'Starting point' => 'Starting from scratch',
            'Integrations / APIs' => 'Billing API',
        ], $intake->details);
    }

    public function test_wordpress_service_shows_only_the_wordpress_section(): void
    {
        Queue::fake();

        $this->form(['service' => 'Speed Optimization ($349)'])
            ->assertSeeHtml('name="wpAdminAccess"')
            ->assertSeeHtml('id="hostingProvider"')
            ->assertDontSeeHtml('id="currentHost"')
            ->assertDontSeeHtml('name="startingPoint"')
            ->assertDontSeeHtml('id="integrations"')
            ->assertDontSeeHtml('id="stackLanguage"')
            ->call('submit')
            ->assertHasErrors(['wpAdminAccess' => 'required'])
            ->assertHasNoErrors('startingPoint')
            ->set('wpAdminAccess', 'Yes')
            ->set('hostingProvider', 'SiteGround')
            ->set('currentHost', 'Ignored host')
            ->set('startingPoint', 'Ignored start')
            ->set('integrations', 'Ignored API')
            ->set('stackLanguage', 'Ignored stack')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame([
            'WP admin access' => 'Yes',
            'Hosting provider' => 'SiteGround',
        ], Intake::sole()->details);
    }

    public function test_migration_service_adds_the_current_host_to_the_wordpress_section(): void
    {
        Queue::fake();

        $this->form(['service' => 'Site Migration ($249)'])
            ->assertSeeHtml('name="wpAdminAccess"')
            ->assertSeeHtml('id="hostingProvider"')
            ->assertSeeHtml('id="currentHost"')
            ->assertDontSeeHtml('name="startingPoint"')
            ->assertDontSeeHtml('id="integrations"')
            ->assertDontSeeHtml('id="stackLanguage"')
            ->call('submit')
            ->assertHasErrors(['wpAdminAccess' => 'required'])
            ->set('wpAdminAccess', 'Not yet')
            ->set('currentHost', 'GoDaddy')
            ->set('integrations', 'Ignored API')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame([
            'WP admin access' => 'Not yet',
            'Current host' => 'GoDaddy',
        ], Intake::sole()->details);
    }

    public function test_devops_service_shows_only_the_stack_question_and_requires_nothing(): void
    {
        Queue::fake();

        $this->form(['service' => 'Dockerize an Application'])
            ->assertSeeHtml('id="stackLanguage"')
            ->assertDontSeeHtml('name="wpAdminAccess"')
            ->assertDontSeeHtml('name="startingPoint"')
            ->assertDontSeeHtml('id="integrations"')
            ->assertDontSeeHtml('id="currentHost"')
            ->set('stackLanguage', 'PHP/Laravel')
            ->set('wpAdminAccess', 'Ignored')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(['Stack / language' => 'PHP/Laravel'], Intake::sole()->details);
    }

    public function test_every_configured_service_is_well_formed(): void
    {
        foreach (config('intake.services') as $name => $service) {
            $this->assertTrue(filled($service['group'] ?? null), "$name: every service needs a group");
            $this->assertIsArray($service['fields'] ?? [], "$name: fields must be a list of sections");
            foreach ($service['fields'] ?? [] as $section) {
                $this->assertInstanceOf(IntakeSection::class, $section, "$name has an unknown section");
            }
        }
    }

    public function test_every_section_field_is_a_unique_form_property_with_a_unique_label(): void
    {
        $labels = [];
        $properties = [];

        foreach (IntakeSection::cases() as $section) {
            foreach ($section->fields() as $property => [$label]) {
                $this->assertTrue(property_exists(IntakeForm::class, $property), "{$section->name}: no form property $property");
                // visibleFields() merges with +=, so a shared property would be silently dropped.
                $this->assertNotContains($property, $properties, "{$section->name}: property $property is used twice");
                $properties[] = $property;
                $this->assertNotContains($label, $labels, "{$section->name}: label '$label' is used twice");
                $labels[] = $label;
            }
        }
    }

    #[TestWith(['Site Migration ($249)', 'hostingProvider', ['wpAdminAccess' => 'Yes']])]
    #[TestWith(['Site Migration ($249)', 'currentHost', ['wpAdminAccess' => 'Yes']])]
    #[TestWith(['API Integration', 'integrations', ['startingPoint' => 'Starting from scratch']])]
    #[TestWith(['Dockerize an Application', 'stackLanguage', []])]
    public function test_optional_answers_are_capped_at_255_characters(string $service, string $field, array $required): void
    {
        Queue::fake();

        $this->form(['service' => $service, ...$required, $field => str_repeat('x', 256)])
            ->call('submit')
            ->assertHasErrors([$field => 'max']);

        $this->assertDatabaseCount('intakes', 0);
    }

    public function test_a_whitespace_only_optional_answer_is_dropped_not_saved(): void
    {
        Queue::fake();

        // Laravel skips max:255 on a whitespace-only string, so it is trimmed first.
        $this->form(['service' => 'Dockerize an Application', 'stackLanguage' => str_repeat(' ', 300)])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertNull(Intake::sole()->details);
    }

    public function test_a_whitespace_only_site_url_is_dropped_not_saved(): void
    {
        Queue::fake();

        $this->form(['url' => str_repeat(' ', 300)])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertNull(Intake::sole()->url);
    }

    public function test_optional_answers_are_saved_trimmed_and_a_zero_is_kept(): void
    {
        Queue::fake();

        $this->form(['service' => 'Dockerize an Application', 'stackLanguage' => '  0  '])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(['Stack / language' => '0'], Intake::sole()->details);
    }

    public function test_a_hidden_section_answer_is_not_length_checked(): void
    {
        Queue::fake();

        // Typed under another service, then hidden; it is never saved either.
        $this->form(['stackLanguage' => str_repeat('x', 256)])
            ->call('submit')
            ->assertHasNoErrors();
    }

    public function test_a_nested_section_brings_its_parent_along(): void
    {
        Queue::fake();
        config(['intake.services' => [
            'API work' => ['group' => 'New group', 'fields' => [IntakeSection::Integrations]],
        ]]);

        $this->form(['service' => 'API work', 'integrations' => 'Stripe'])
            ->assertSeeHtml('id="integrations"')
            ->call('submit')
            ->assertHasErrors(['startingPoint' => 'required'])
            ->set('startingPoint', 'Starting from scratch')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(
            ['Starting point' => 'Starting from scratch', 'Integrations / APIs' => 'Stripe'],
            Intake::sole()->details,
        );
    }

    public function test_a_parent_section_does_not_bring_its_nested_sections(): void
    {
        Queue::fake();
        config(['intake.services' => [
            'Plain dev work' => ['group' => 'New group', 'fields' => [IntakeSection::Development]],
        ]]);

        $this->form([
            'service' => 'Plain dev work',
            'startingPoint' => 'Starting from scratch',
            'integrations' => 'Stripe',
        ])
            ->assertDontSeeHtml('id="integrations"')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(['Starting point' => 'Starting from scratch'], Intake::sole()->details);
    }

    public function test_honeypot_submission_is_silently_discarded(): void
    {
        Mail::fake();

        // Reports success so the bot has nothing to tune against.
        $this->form(['website' => 'http://spam.example'])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('intakes', 0);
    }

    public function test_rate_limit_blocks_after_five_attempts(): void
    {
        Mail::fake();

        $component = $this->form();

        for ($i = 0; $i < 5; $i++) {
            $component->call('submit');
            $component->set('submitted', false); // reset for next attempt
        }

        $component->call('submit')->assertHasErrors('form');
        Mail::assertSent(IntakeNotification::class, 5);
    }

    public function test_missing_notify_address_still_saves_the_intake_and_records_why(): void
    {
        // The lead is in the database either way; the operator's missing env
        // var shows up as a failed notification to fix and resend.
        Mail::fake();
        $queue = Queue::getFacadeRoot();
        Queue::fake();
        config(['mail.intake_notify_address' => '']);

        $this->form()
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        // Back to the real queue, so a worker runs the notification job.
        Queue::swap($queue);
        $intake = Intake::sole();
        $this->workOnce(new SendIntakeEmail($intake, IntakeEmail::Notification));
        $this->assertFailedForGood(new IntakeNotifyAddressMissing);
        (new SendIntakeEmail($intake, IntakeEmail::Confirmation))->handle();

        Mail::assertNotSent(IntakeNotification::class);
        Mail::assertSent(IntakeConfirmation::class);

        $intake->refresh();
        $this->assertNull($intake->notification_sent_at);
        $this->assertStringContainsString('INTAKE_NOTIFY_ADDRESS', $intake->notification_error);
        $this->assertNotNull($intake->confirmation_sent_at);
    }

    public function test_failed_validation_does_not_consume_rate_limit_attempts(): void
    {
        Mail::fake();

        $component = $this->form(['message' => 'Too short']);

        // Six fumbled submissions — a typo is not a submission.
        for ($i = 0; $i < 6; $i++) {
            $component->call('submit')->assertHasErrors(['message' => 'min']);
        }

        $component
            ->set('message', $this->baseData['message'])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        Mail::assertSent(IntakeNotification::class, 1);
    }
}
