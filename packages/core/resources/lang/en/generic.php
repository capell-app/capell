<?php

declare(strict_types=1);

return [
    'content_impact_consequence_informational' => 'Recorded as an informational dependency.',
    'content_impact_consequence_strong' => 'Directly depends on this content.',
    'content_impact_consequence_weak' => 'May need review after this content changes.',
    'black' => 'Black',
    'content_impact_reconciliation' => 'Content impact reconciliation',
    'danger' => 'Danger',
    'dark_gray' => 'Dark gray',
    'gray' => 'Gray',
    'info' => 'Info',
    'light_gray' => 'Light gray',
    // Single not-found headline. `error_404_headline` is the same string by
    // contract: this one names the seeded error page and blueprint, that one
    // is the rendered per-status headline, and they must never disagree in
    // casing (see ErrorPageTranslationTest).
    'primary' => 'Primary',
    'redirect_301' => '301 permanent',
    'redirect_302' => '302 temporary',
    'redirect_permanent_description' => 'Permanently redirects to the target URL',
    'redirect_temporary_description' => 'Temporarily redirects to the target URL',
    'secondary' => 'Secondary',
    'success' => 'Success',
    'unknown_site' => 'Unknown site',
    'unnamed_content' => 'Unnamed :type',
    'warning' => 'Warning',
    'white' => 'White',
];
