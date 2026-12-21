<?php

use App\Enums\IntakeSection;
use App\Livewire\IntakeForm;

$wordpress = 'WordPress — Fixed Price';
$development = 'Custom Development';
$devops = 'DevOps & Security';

return [
    // Keys are saved on intake records. Labels (default: the key) and groups
    // only affect display; every service needs a group.
    // The optional fields list selects follow-up sections. A nested section
    // (see IntakeSection::parent()) brings its parent's questions along.
    'services' => [
        'Stuck Site Diagnostic ($149)' => [
            'label' => 'Stuck Site Diagnostic — $149', 'group' => $wordpress, 'fields' => [IntakeSection::WordPress],
        ],
        'Speed Optimization ($349)' => [
            'label' => 'Speed Optimization — $349', 'group' => $wordpress, 'fields' => [IntakeSection::WordPress],
        ],
        'Hacked Site Cleanup ($499)' => [
            'label' => 'Hacked Site Cleanup — $499', 'group' => $wordpress, 'fields' => [IntakeSection::WordPress],
        ],
        'Site Migration ($249)' => [
            'label' => 'Site Migration — $249', 'group' => $wordpress, 'fields' => [IntakeSection::CurrentHost],
        ],
        'Maintenance Retainer — Basic ($99/mo)' => [
            'label' => 'Maintenance Retainer Basic — $99/mo', 'group' => $wordpress, 'fields' => [IntakeSection::WordPress],
        ],
        'Maintenance Retainer — Plus ($199/mo)' => [
            'label' => 'Maintenance Retainer Plus — $199/mo', 'group' => $wordpress, 'fields' => [IntakeSection::WordPress],
        ],
        'Custom WordPress Plugin' => ['group' => $development, 'fields' => [IntakeSection::Development]],
        'Laravel Application' => ['group' => $development, 'fields' => [IntakeSection::Development]],
        'API Integration' => ['group' => $development, 'fields' => [IntakeSection::Integrations]],
        'Internal Tool / Dashboard' => ['group' => $development, 'fields' => [IntakeSection::Development]],
        'Dockerize an Application' => ['group' => $devops, 'fields' => [IntakeSection::DevOps]],
        'WordPress Security Audit' => ['group' => $devops, 'fields' => [IntakeSection::WordPress]],
        'Server Setup & Hardening' => ['group' => $devops, 'fields' => [IntakeSection::DevOps]],
        'CI/CD Pipeline' => ['group' => $devops, 'fields' => [IntakeSection::DevOps]],
        IntakeForm::OTHER_SERVICE => ['group' => 'Other'],
    ],
];
