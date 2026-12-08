<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/** A delivery failure that should fail the job without retrying. */
class PermanentDeliveryFailure extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct($previous->getMessage(), previous: $previous);
    }
}
