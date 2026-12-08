<?php

namespace Tests\Concerns;

use App\Exceptions\PermanentDeliveryFailure;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Runs queued jobs through a real worker so middleware, release and backoff behave as in production. */
trait RunsQueueWorker
{
    /** Queues the job on the database connection and lets a worker attempt it once. */
    protected function workOnce(object $job): void
    {
        dispatch($job)->onConnection('database');

        $this->artisan('queue:work database --once')->assertSuccessful();
    }

    /**
     * The worker put the job back for another try after its first backoff.
     * Call freezeTime() before workOnce() so the timestamp matches.
     */
    protected function assertReleasedForRetry(object $job): void
    {
        $this->assertDatabaseHas('jobs', [
            'attempts' => 1,
            'available_at' => now()->addSeconds($job->backoff[0])->timestamp,
        ]);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /** The worker failed the job on its first attempt as a PermanentDeliveryFailure. */
    protected function assertFailedForGood(?Throwable $cause = null): void
    {
        $this->assertDatabaseCount('jobs', 0);

        // A chained exception prints its cause first, then "Next <wrapper>".
        $exception = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('Next '.PermanentDeliveryFailure::class.': ', $exception);

        if ($cause) {
            $this->assertStringStartsWith(get_class($cause).': '.$cause->getMessage(), $exception);
        }
    }
}
