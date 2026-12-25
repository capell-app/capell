<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Events\PublicationTransitioned;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Support\Publishing\ReviewableRecords;

/**
 * Publishing or scheduling a page that is waiting for review is the answer to that review.
 * Without this the page would be waiting again as soon as it came off the site.
 */
final class ApproveReviewOnPublication
{
    public function __construct(
        private readonly PageVersionContext $versions,
    ) {}

    public function handle(PublicationTransitioned $event): void
    {
        $record = $event->request->record;

        if (! ReviewableRecords::includes($record)
            || ! in_array($event->request->transition, [PublicationTransition::PublishNow, PublicationTransition::SchedulePublish], true)
            || ! PageWorkflowState::query()->where('page_uuid', $record->getAttribute('uuid'))->where('status', PageWorkflowStatus::InReview)->exists()) {
            return;
        }

        $this->versions->recordingFor($record, static fn (): PageAggregate => PageAggregate::retrieve((string) $record->getAttribute('uuid'))->approve()->persist());
    }
}
