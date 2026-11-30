<?php

namespace App\Jobs;

use App\Models\Intake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Hands one intake to Tradesman Tracker, off the request. The tracker
 * de-duplicates on external_id, so a retry after a lost response is safe.
 */
class PushIntakeToTracker implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public Intake $intake)
    {
    }

    public function handle(): void
    {
        // Config can change between dispatch and run; nothing to retry then.
        if (! Intake::trackerConfigured() || $this->intake->wasTracked()) {
            return;
        }

        if (! $this->intake->pushToTracker()) {
            throw new RuntimeException("Intake #{$this->intake->id} tracker push failed.");
        }
    }
}
