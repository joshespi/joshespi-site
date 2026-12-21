<?php

namespace App\Enums;

/** The two emails every intake sends. Each has its own pair of columns. */
enum IntakeEmail: string
{
    case Notification = 'notification';
    case Confirmation = 'confirmation';

    public function label(): string
    {
        return match ($this) {
            self::Notification => 'Notification to you',
            self::Confirmation => 'Confirmation to client',
        };
    }

    public function sentAtColumn(): string
    {
        return "{$this->value}_sent_at";
    }

    public function errorColumn(): string
    {
        return "{$this->value}_error";
    }

    /** A bounced receipt is routine. A missed notification can cost a lead. */
    public function failureLogLevel(): string
    {
        return $this === self::Notification ? 'error' : 'warning';
    }

    public function failureMessage(): string
    {
        return "{$this->value} email failed";
    }
}
