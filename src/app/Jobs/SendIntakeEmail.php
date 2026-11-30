<?php

namespace App\Jobs;

use App\Enums\IntakeEmail;
use App\Models\Intake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * One intake email, off the request. Intake::deliver() records the outcome on
 * the row and returns false on failure; throwing here hands the retry to the
 * worker. intake:resend remains the fallback once the tries run out.
 */
class SendIntakeEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public Intake $intake, public IntakeEmail $email)
    {
    }

    public function handle(): void
    {
        if ($this->intake->wasSent($this->email)) {
            return;
        }

        if (! $this->intake->deliver($this->email)) {
            throw new RuntimeException("Intake #{$this->intake->id} {$this->email->value} email failed.");
        }
    }
}
