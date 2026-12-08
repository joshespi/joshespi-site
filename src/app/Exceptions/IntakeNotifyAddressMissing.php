<?php

namespace App\Exceptions;

use RuntimeException;

/** INTAKE_NOTIFY_ADDRESS is empty, so the notification has nowhere to go. */
class IntakeNotifyAddressMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('INTAKE_NOTIFY_ADDRESS is not configured.');
    }
}
