<?php

namespace Tests\Feature;

use App\Exceptions\PermanentDeliveryFailure;
use App\Jobs\PushIntakeToTracker;
use App\Models\Intake;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RunsQueueWorker;
use Tests\TestCase;
use Throwable;

class TrackerPushTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueueWorker;

    public function test_push_sends_the_lead_with_the_token_and_records_success(): void
    {
        config(['services.tracker.url' => 'http://tracker.test/', 'services.tracker.token' => 'ttk_abc']);
        Http::fake(['tracker.test/*' => Http::response(['id' => 1, 'created' => true], 201)]);
        $intake = Intake::factory()->create(['details' => ['Admin access' => 'Yes']]);

        $this->assertTrue($intake->tryPushToTracker());

        Http::assertSent(fn (Request $r) => $r->url() === 'http://tracker.test/api/v1/intakes'
            && $r->hasHeader('Authorization', 'Bearer ttk_abc')
            && $r['external_id'] === 'joshespi-site-'.$intake->id
            && $r['email'] === $intake->email
            && $r['details'] === ['Admin access' => 'Yes']);
        $this->assertNotNull($intake->fresh()->tracker_sent_at);
        $this->assertNull($intake->fresh()->tracker_error);
    }

    public function test_try_push_returns_false_on_failure_and_records_it(): void
    {
        Exceptions::fake();
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response(['message' => 'down'], 500)]);
        $intake = Intake::factory()->create();

        $this->assertFalse($intake->tryPushToTracker());

        $this->assertNull($intake->fresh()->tracker_sent_at);
        $this->assertNotNull($intake->fresh()->tracker_error);
        // Already logged and on the row; reporting it again would be noise.
        Exceptions::assertNothingReported();
    }

    public function test_a_failed_push_is_logged_as_a_warning(): void
    {
        Log::spy();
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response(['message' => 'down'], 500)]);
        $intake = Intake::factory()->create();

        $this->assertFalse($intake->tryPushToTracker());

        Log::shouldHaveReceived('log')
            ->with('warning', "Intake #{$intake->id}: tracker push failed", Mockery::any())
            ->once();
    }

    public function test_try_push_reports_a_failure_that_is_not_the_delivery(): void
    {
        Exceptions::fake();
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response(['id' => 1], 201)]);
        $intake = Intake::factory()->create();
        // The push went through, but recording it on the row did not.
        Intake::saving(fn () => throw new RuntimeException('database went away'));

        $this->assertFalse($intake->tryPushToTracker());

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'database went away');
    }

    public function test_push_records_a_server_error_then_rethrows_it(): void
    {
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response(['message' => 'down'], 500)]);
        $intake = Intake::factory()->create();

        $failure = $this->pushFailure($intake);

        $this->assertInstanceOf(RequestException::class, $failure);
        $this->assertSame($failure->getMessage(), $intake->fresh()->tracker_error);
        $this->assertNull($intake->fresh()->tracker_sent_at);
    }

    public function test_push_records_a_rejected_payload_then_throws_it_as_permanent(): void
    {
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response(['message' => 'invalid'], 422)]);
        $intake = Intake::factory()->create();

        $failure = $this->pushFailure($intake);

        $this->assertInstanceOf(PermanentDeliveryFailure::class, $failure);
        $this->assertInstanceOf(RequestException::class, $failure->getPrevious());
        $this->assertSame(422, $failure->getPrevious()->response->status());
        $this->assertSame($failure->getMessage(), $intake->fresh()->tracker_error);
        $this->assertNull($intake->fresh()->tracker_sent_at);
    }

    public function test_nothing_is_sent_when_the_tracker_is_not_configured(): void
    {
        config(['services.tracker.url' => '', 'services.tracker.token' => '']);
        Http::fake();
        $intake = Intake::factory()->create();

        $this->assertFalse($intake->tryPushToTracker());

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

    /** Closures, because the Http facade isn't available while data providers run. */
    public static function transientFailures(): array
    {
        return [
            'server error' => [fn () => Http::response([], 500)],
            'too many requests' => [fn () => Http::response([], 429)],
            'request timeout' => [fn () => Http::response([], 408)],
            'failed connection' => [fn () => Http::failedConnection()],
        ];
    }

    #[DataProvider('transientFailures')]
    public function test_worker_releases_transient_failures_with_backoff(Closure $response): void
    {
        $this->freezeTime();
        $this->configureTracker();
        Http::fake(['tracker.test/*' => $response()]);
        $intake = Intake::factory()->create();
        $this->workOnce($job = new PushIntakeToTracker($intake));

        $this->assertReleasedForRetry($job);
        $this->assertNotNull($intake->fresh()->tracker_error);
    }

    public function test_tracker_validation_failure_fails_on_the_first_attempt(): void
    {
        $this->configureTracker();
        Http::fake(['tracker.test/*' => Http::response([], 422)]);
        $intake = Intake::factory()->create();
        $this->workOnce(new PushIntakeToTracker($intake));

        $this->assertFailedForGood();
        $this->assertNotNull($intake->fresh()->tracker_error);
        $this->assertNull($intake->fresh()->tracker_sent_at);
        Http::assertSentCount(1);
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

    private function pushFailure(Intake $intake): Throwable
    {
        try {
            $intake->pushToTracker();
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('pushToTracker() should rethrow the failure.');
    }

    private function configureTracker(): void
    {
        config(['services.tracker.url' => 'http://tracker.test', 'services.tracker.token' => 'ttk_abc']);
    }
}
