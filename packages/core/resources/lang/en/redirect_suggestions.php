<?php

declare(strict_types=1);

return [
    'reason_former_page_address' => 'This address used to belong to the page now at :url.',
    'reason_former_redirect' => 'A deleted redirect used to send this address to :url.',
    'reason_same_address' => 'Matches :url once letter case, trailing slash, file extension and query string are ignored.',
    'reason_same_slug' => 'A published page with the same ending, ":slug", now lives at :url.',
    'reason_shared_words' => 'Closest published page by wording: shares :words.',
    'reason_similar_spelling' => 'Closest published page by spelling: :url.',
    'skipped_address_in_use' => 'This address already has an entry in the redirects list. Edit that entry instead.',
    'skipped_target_is_redirect' => 'The destination is itself a redirect, so visitors would be sent on twice. Choose the final page instead.',
    'skipped_would_chain' => 'Another redirect already sends visitors to this address, so this would make a chain. Point that redirect at the page directly instead.',
];
