<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Contracts\CarriesAggregateState;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\EventSourcing\Events\PageRevisionRecorded;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;

beforeEach(function (): void {
    $this->page = Page::factory()->withTranslations()->createOne();
    $this->saveAs = fn (string $name): bool => $this->page->refresh()->load(['translations', 'pageUrls'])->forceFill(['name' => $name])->save();
    ($this->saveAs)('First');
});

it('saves a page without reading the versions it has', function (): void {
    PageAggregate::retrieve($this->page->uuid)->submitForReview()->persist();
    ($this->saveAs)('Second');

    $history = resolve(RollbackService::class);
    $version = $history->currentVersion($this->page->uuid);
    $page = PageAggregate::retrieve($this->page->uuid);

    // The review step alone.
    expect($page->getAppliedEvents())->toHaveCount(1)
        ->and($page->currentStatus())->toBe(PageWorkflowStatus::InReview);

    ($this->saveAs)('Third');
    expect($history->currentVersion($this->page->uuid))->toBe($version + 1)
        ->and($history->targetStateAt($this->page->uuid, $version + 1)['attributes']['name'])->toBe('Third');
});

it('still refuses to record a version when somebody else stored one meanwhile', function (): void {
    $opened = PageAggregate::retrieve($this->page->uuid);
    ($this->saveAs)('Somebody else');

    expect(fn (): PageAggregate => $opened->recordRevision([])->persist())->toThrow(CouldNotPersistAggregate::class);
});

it('goes on from a snapshot', function (): void {
    PageAggregate::retrieve($this->page->uuid)->submitForReview()->persist()->snapshot();
    ($this->saveAs)('Second');

    $page = PageAggregate::retrieve($this->page->uuid);

    expect($page->getAppliedEvents())->toBe([])
        ->and($page->currentStatus())->toBe(PageWorkflowStatus::InReview)
        ->and($page->approve()->persist()->currentStatus())->toBe(PageWorkflowStatus::Approved);
});

it('passes over every event that holds a whole record', function (): void {
    $namespace = new ReflectionClass(PageRevisionRecorded::class)->getNamespaceName();
    $events = array_map(
        static fn (string $file): string => $namespace . '\\' . basename($file, '.php'),
        (array) glob(dirname((string) new ReflectionClass(PageRevisionRecorded::class)->getFileName()) . '/*.php'),
    );

    expect(new ReflectionMethod(PageAggregate::class, 'versionEvents')->invoke(resolve(PageAggregate::class)))
        ->toEqualCanonicalizing(array_values(array_filter($events, static fn (string $event): bool => is_a($event, CarriesAggregateState::class, true))));
});
