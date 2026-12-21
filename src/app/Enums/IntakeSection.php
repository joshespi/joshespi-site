<?php

namespace App\Enums;

enum IntakeSection: string
{
    case WordPress = 'wordpress';
    case CurrentHost = 'currentHost';
    case Development = 'development';
    case Integrations = 'integrations';
    case DevOps = 'devops';

    /** A nested section only shows when its parent is visible too. */
    public function parent(): ?self
    {
        return match ($this) {
            self::CurrentHost => self::WordPress,
            self::Integrations => self::Development,
            self::WordPress, self::Development, self::DevOps => null,
        };
    }
}
