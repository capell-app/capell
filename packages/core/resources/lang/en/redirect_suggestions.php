<?php

declare(strict_types=1);

return [
    'skipped_address_in_use' => 'This address already has an entry in the redirects list. Edit that entry instead.',
    'skipped_target_is_redirect' => 'The destination is itself a redirect, so visitors would be sent on twice. Choose the final page instead.',
    'skipped_would_chain' => 'Another redirect already sends visitors to this address, so this would make a chain. Point that redirect at the page directly instead.',
];
