<?php

declare(strict_types=1);

return [
    'presets' => [
        'none' => 'None',
        'view' => 'View',
        'edit' => 'Edit',
        'full' => 'Full',
        'custom' => 'Custom',
    ],
    'details_toggle' => 'Choose individual permissions',
    'search_placeholder' => 'Search resources',
    'other_area' => 'Other',
    'template_label' => 'Start from',
    'template_help' => 'Sets every resource in each area to a starting level. You can change any of them before saving.',
    'template_placeholder' => 'Choose a template',
    'templates' => [
        'editor' => 'Editor',
        'reviewer' => 'Reviewer',
        'contributor' => 'Contributor',
        'admin' => 'Admin',
    ],
    'summary' => [
        'nothing' => 'This role cannot open any resources yet.',
        'full' => 'full access to :areas',
        'custom' => 'some access to :areas',
        'edit' => 'can edit :areas',
        'view' => 'can view :areas',
        'none' => 'no access to :areas',
        'and' => 'and',
    ],
];
