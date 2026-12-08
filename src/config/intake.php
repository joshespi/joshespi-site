<?php

use App\Livewire\IntakeForm;

$wordpress = 'WordPress — Fixed Price';
$development = 'Custom Development';
$devops = 'DevOps & Security';

return [
    // Keys are saved on intake records. Labels (default: the key) and groups
    // only affect display; every service needs a group.
    // The optional fields list names the follow-up question sections a service
    // shows. IntakeForm::SECTIONS lists the valid names and which ones nest
    // inside another; a nested one only shows when its parent is listed too.
    'services' => [
        'Stuck Site Diagnostic ($149)' => [
            'label' => 'Stuck Site Diagnostic — $149', 'group' => $wordpress, 'fields' => ['wordpress'],
        ],
        'Speed Optimization ($349)' => [
            'label' => 'Speed Optimization — $349', 'group' => $wordpress, 'fields' => ['wordpress'],
        ],
        'Hacked Site Cleanup ($499)' => [
            'label' => 'Hacked Site Cleanup — $499', 'group' => $wordpress, 'fields' => ['wordpress'],
        ],
        'Site Migration ($249)' => [
            'label' => 'Site Migration — $249', 'group' => $wordpress, 'fields' => ['wordpress', 'currentHost'],
        ],
        'Maintenance Retainer — Basic ($99/mo)' => [
            'label' => 'Maintenance Retainer Basic — $99/mo', 'group' => $wordpress, 'fields' => ['wordpress'],
        ],
        'Maintenance Retainer — Plus ($199/mo)' => [
            'label' => 'Maintenance Retainer Plus — $199/mo', 'group' => $wordpress, 'fields' => ['wordpress'],
        ],
        'Custom WordPress Plugin' => ['group' => $development, 'fields' => ['development']],
        'Laravel Application' => ['group' => $development, 'fields' => ['development']],
        'API Integration' => ['group' => $development, 'fields' => ['development', 'integrations']],
        'Internal Tool / Dashboard' => ['group' => $development, 'fields' => ['development']],
        'Dockerize an Application' => ['group' => $devops, 'fields' => ['devops']],
        'WordPress Security Audit' => ['group' => $devops, 'fields' => ['wordpress']],
        'Server Setup & Hardening' => ['group' => $devops, 'fields' => ['devops']],
        'CI/CD Pipeline' => ['group' => $devops, 'fields' => ['devops']],
        IntakeForm::OTHER_SERVICE => ['group' => 'Other'],
    ],
];
