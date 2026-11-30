<?php

namespace Tests\Feature;

use App\Enums\IntakeEmail;
use App\Jobs\PushIntakeToTracker;
use App\Jobs\SendIntakeEmail;
use App\Livewire\IntakeForm;
use App\Mail\IntakeConfirmation;
use App\Mail\IntakeNotification;
use App\Models\Intake;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class IntakeFormTest extends TestCase
{
    use RefreshDatabase;

    // Uses "Not sure / other" so no conditional fields are required
    private array $baseData = [
        'name'     => 'Jane Client',
        'email'    => 'jane@example.com',
        'service'  => IntakeForm::OTHER_SERVICE,
        'budget'   => '$500–$1,500',
        'timeline' => 'Flexible',
        'message'  => 'My WordPress site loads very slowly and I need help fixing the performance issues.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Derived, not hardcoded: a literal '127.0.0.1' silently stops clearing
        // anything the day the test client reports a different address.
        RateLimiter::clear('intake:' . request()->ip());

        // Tests about a missing notify address override this themselves.
        config(['mail.intake_notify_address' => 'notify@example.com']);

        // phpunit.xml runs the queue synchronously, so emails go out inline and
        // tests can assert on them. Tests about queueing use Queue::fake().
    }

    /** Runs a queued job and expects the failure that hands the retry to the worker. */
    private function assertJobThrows(SendIntakeEmail $job): void
    {
        try {
            $job->handle();
            $this->fail('The job should throw so the queue retries it.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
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
            'service'         => 'Site Migration ($249)',
            'wpAdminAccess'   => 'Yes',
            'hostingProvider' => 'SiteGround',
            'currentHost'     => 'GoDaddy',
            'stackLanguage'   => 'ignored: not a DevOps service',
        ])->call('submit')->assertHasNoErrors();

        $this->assertSame([
            'WP admin access'  => 'Yes',
            'Hosting provider' => 'SiteGround',
            'Current host'     => 'GoDaddy',
        ], Intake::sole()->details);
    }

    public function test_a_failed_send_is_recorded_and_thrown_for_the_worker_to_retry(): void
    {
        // A real transport pointed at a closed port: the same exception a
        // lapsed Brevo key or an SMTP outage produces.
        config([
            'mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1],
            'mail.default'        => 'broken',
        ]);
        $intake = Intake::factory()->undelivered()->create();

        $this->assertJobThrows(new SendIntakeEmail($intake, IntakeEmail::Confirmation));

        $this->assertNull($intake->fresh()->confirmation_sent_at);
        $this->assertNotEmpty($intake->fresh()->confirmation_error);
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

    public function test_every_menu_option_passes_the_service_allowlist(): void
    {
        // Guards the allowlist against drifting away from the rendered <select>.
        $menuValues = array_merge(
            ...array_map('array_keys', array_values(IntakeForm::serviceMenu()))
        );

        foreach ($menuValues as $service) {
            $this->assertContains(
                $service,
                IntakeForm::serviceValues(),
                "Menu option [{$service}] is rendered but would fail validation."
            );
        }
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
        Queue::fake();
        config(['mail.intake_notify_address' => '']);

        $this->form()
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $intake = Intake::sole();
        $this->assertJobThrows(new SendIntakeEmail($intake, IntakeEmail::Notification));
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
