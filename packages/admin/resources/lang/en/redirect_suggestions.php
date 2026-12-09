<?php

declare(strict_types=1);

return [
    'action' => 'Suggested redirects',
    'description' => 'Addresses visitors reached in the last 30 days that now show the not-found page, busiest first, each with a suggested page to send them to.',
    'close' => 'Close',
    'missing_address' => 'Missing address',
    'hits' => 'Visits (30 days)',
    'suggested_target' => 'Suggested target',
    'no_match' => 'No match: add a redirect by hand',
    'create_redirect' => 'Create redirect',
    'create_selected' => 'Create selected',
    'create_selected_description' => 'Each selected address will send visitors permanently (301) to its suggested target. Any that would loop, chain or clash with an existing entry are left out and listed afterwards.',
    'created' => '{0} No redirects were created|{1} 1 redirect created|[2,*] :count redirects created',
    'empty_heading' => 'No suggested redirects',
    'empty_description' => 'No deleted address on your sites was visited in the last 30 days, or every one already has a redirect.',
];
