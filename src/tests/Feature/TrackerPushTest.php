<?php

namespace Tests\Feature;

use App\Jobs\PushIntakeToTracker;
use App\Models\Intake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class TrackerPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_push_sends_the_lead_with_the_token_and_records_success(): void
    {
        config(['services.tracker.url' => 'http://tracker.test/', 'services.tracker.token' => 'ttk_abc']);
        Http::fake(['tracker.test/*' => Http::response(['id' => 1, 'created' => true], 201)]);
        $intake = Intake::factory()->create(['details' => ['Admin access' => 'Yes']]);

        $this->assertTrue($intake->pushToTracker());

        Http::assertSent(fn (Request $r) => $r->url() === 'http://tracker.test/api/v1/intakes'
            && $r->hasHeader('Authorization', 'Bearer ttk_abc')
            && $r['external_id'] === 'joshespi-site-' . $intake->id
            && $r['email'] === $intake->email
            && $r['details'] === ['Admin access' => 'Yes']);
        $this->assertNotNull($intake->fresh()->tracker_sent_at);
        $this->assertNull($intake->fresh()->tracker_error);
    }

    public function test_a_failing_tracker_never_throws_and_is_recorded_for_retry(): void
    {
        config(['services.tracker.url' => 'http://tracker.test', 'services.tracker.token' => 'ttk_abc']);
        Http::fake(['tracker.test/*' => Http::response(['message' => 'down'], 500)]);
        $intake = Intake::factory()->create();

        $this->assertFalse($intake->pushToTracker());

        $this->assertNull($intake->fresh()->tracker_sent_at);
        $this->assertNotNull($intake->fresh()->tracker_error);
    }

    public function test_nothing_is_sent_when_the_tracker_is_not_configured(): void
    {
        config(['services.tracker.url' => '', 'services.tracker.token' => '']);
        Http::fake();
        $intake = Intake::factory()->create();

        $this->assertFalse($intake->pushToTracker());

        Http::assertNothingSent();
        $this->assertNull($intake->fresh()->tracker_error);
    }

    public function test_push_command_retries_only_unsent_non_spam_intakes(): void
    {
        config(['services.tracker.url' => 'http://tracker.test', 'services.tracker.token' => 'ttk_abc']);
        Http::fake(['tracker.test/*' => Http::response(['id' => 1], 201)]);
        $unsent = Intake::factory()->create();
        Intake::factory()->create(['tracker_sent_at' => now()]);
        Intake::factory()->create(['status' => 'spam']);

        $this->artisan('intake:push')->expectsOutputToContain('1 pushed, 0 failed.')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertNotNull($unsent->fresh()->tracker_sent_at);
    }

    public function test_the_job_throws_on_failure_so_the_worker_retries(): void
    {
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response([], 500)]);
        $intake = Intake::factory()->create();

        $this->expectException(RuntimeException::class);

        (new PushIntakeToTracker($intake))->handle();
    }

    public function test_the_job_does_nothing_when_unconfigured(): void
    {
        Http::fake();
        config(['services.tracker.url' => '', 'services.tracker.token' => '']);

        (new PushIntakeToTracker(Intake::factory()->create()))->handle();

        Http::assertNothingSent();
    }

    public function test_the_job_does_nothing_when_already_pushed(): void
    {
        Http::fake();
        $this->configureTracker();
        $intake = Intake::factory()->create();
        $intake->forceFill(['tracker_sent_at' => now()])->save();

        (new PushIntakeToTracker($intake))->handle();

        Http::assertNothingSent();
    }

    private function configureTracker(): void
    {
        config(['services.tracker.url' => 'http://tracker.test', 'services.tracker.token' => 'ttk_abc']);
    }
}
