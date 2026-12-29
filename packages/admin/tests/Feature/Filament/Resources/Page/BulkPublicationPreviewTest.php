<?php

declare(strict_types=1);

use Capell\Admin\Data\Publishing\BulkPublicationPreviewData;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Enums\PublishVisibilityStateEnum;

it('renders accurate changed unchanged and blocked preview totals', function (): void {
    $result = fn (PublicationTransitionOutcome $outcome): PublicationTransitionResultData => new PublicationTransitionResultData(
        outcome: $outcome,
        beforeState: PublishVisibilityStateEnum::draft,
        afterState: PublishVisibilityStateEnum::draft,
        visibleFrom: null,
        visibleUntil: null,
        reasonKey: 'publication.transition.' . $outcome->value,
    );
    $preview = new BulkPublicationPreviewData(
        records: [
            ['id' => 1, 'label' => 'Spring offer', 'result' => $result(PublicationTransitionOutcome::Changed)],
            ['id' => 2, 'label' => 'Already live', 'result' => $result(PublicationTransitionOutcome::AlreadyCorrect)],
            ['id' => 3, 'label' => 'Already live too', 'result' => $result(PublicationTransitionOutcome::AlreadyCorrect)],
            ['id' => 4, 'label' => 'No permission', 'result' => $result(PublicationTransitionOutcome::Unauthorized)],
            ['id' => 5, 'label' => 'Wrong state', 'result' => $result(PublicationTransitionOutcome::InvalidTransition)],
            ['id' => 6, 'label' => 'Could not save', 'result' => $result(PublicationTransitionOutcome::Failed)],
        ],
        counts: [
            'changed' => 1,
            'already-correct' => 2,
            'unauthorized' => 1,
            'invalid-transition' => 1,
            'failed' => 1,
        ],
    );

    $text = (string) preg_replace('/\s+/', ' ', strip_tags(
        view('capell-admin::filament.actions.bulk-publication-preview', ['preview' => $preview])->render(),
    ));

    expect($text)->toContain('Will change 1 Unchanged 2 Blocked 3')
        ->toContain('No permission —', 'Wrong state —', 'Could not save —')
        ->not->toContain('Spring offer')
        ->not->toContain('Already live');
});
