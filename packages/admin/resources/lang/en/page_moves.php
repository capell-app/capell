<?php

declare(strict_types=1);

return [
    'batch' => 'the selected batch',
    'failed_rollback' => 'Nothing from this batch was changed.',
    'target_help' => 'Only valid parents are listed. Pages from other sites, or that you cannot edit, are skipped.',
    'skipped' => ':page was skipped: :reason.',
    'moved' => ':page was moved under :parent.',
    'reasons' => [
        'unavailable' => 'the move is no longer available',
        'cross_sites' => 'the parent belongs to another site',
        'cycle' => 'the parent is this page or one of its descendants',
        'unauthorized' => 'you cannot update this page',
        'target_parent_denied' => 'you cannot update the chosen parent',
        'needs_review' => 'visitors see this page and moving it changes its web addresses, which needs review',
    ],
];
