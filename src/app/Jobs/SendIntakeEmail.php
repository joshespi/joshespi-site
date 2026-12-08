<?php

namespace App\Jobs;

use App\Enums\IntakeEmail;
use App\Exceptions\PermanentDeliveryFailure;
use App\Models\Intake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\FailOnException;

/** Deliver one email off the request and leave failed sends available to intake:resend. */
class SendIntakeEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public Intake $intake, public IntakeEmail $email) {}

    /** Failures that would repeat on every retry fail the job at once; the rest go back to the worker. */
    public function middleware(): array
    {
        return [new FailOnException([PermanentDeliveryFailure::class])];
    }

    public function handle(): void
    {
        if ($this->intake->wasSent($this->email)) {
            return;
        }

        $this->intake->deliver($this->email);
    }
}
