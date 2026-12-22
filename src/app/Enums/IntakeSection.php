<?php

namespace App\Enums;

use Illuminate\Validation\Rule;

enum IntakeSection: string
{
    // Answer choices for the WordPress and Development questions.
    public const WP_ADMIN_ACCESS = [
        'Yes',
        'Not yet',
        'Need help getting it',
        'No',
    ];

    public const STARTING_POINTS = [
        'Existing code to extend',
        'Starting from scratch',
    ];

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

    /**
     * The questions this section asks: form property => [saved label, rules].
     * A required field is always saved; an optional one only when filled.
     * The saved labels and their order (case order, then field order) are
     * stored on existing rows, so keep them as they are.
     */
    public function fields(): array
    {
        // Free-text answers are saved into details and pushed to the tracker,
        // so they get the same cap as url.
        $optionalText = ['nullable', 'string', 'max:255'];

        return match ($this) {
            self::WordPress => [
                'wpAdminAccess' => ['WP admin access', ['required', Rule::in(self::WP_ADMIN_ACCESS)]],
                'hostingProvider' => ['Hosting provider', $optionalText],
            ],
            self::CurrentHost => [
                'currentHost' => ['Current host', $optionalText],
            ],
            self::Development => [
                'startingPoint' => ['Starting point', ['required', Rule::in(self::STARTING_POINTS)]],
            ],
            self::Integrations => [
                'integrations' => ['Integrations / APIs', $optionalText],
            ],
            self::DevOps => [
                'stackLanguage' => ['Stack / language', $optionalText],
            ],
        };
    }
}
