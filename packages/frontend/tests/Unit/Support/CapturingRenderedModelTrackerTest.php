<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\RenderedModelIdentitiesData;
use Capell\Frontend\Support\ModelServing\CapturingRenderedModelTracker;
use Capell\Frontend\Tests\Fixtures\PublicNotice;

it('is the tracker of a site with no package that stores pages', function (): void {
    expect(resolve(RenderedModelTracker::class))->toBeInstanceOf(CapturingRenderedModelTracker::class);
});

it('collects the declared models and everything loaded on them, only while capturing', function (): void {
    $page = (new Page)->forceFill(['id' => 7]);
    $translation = (new Translation)->forceFill(['id' => 9]);
    // A model may point back at the one that holds it.
    $page->setRelation('translations', collect([$translation]));
    $translation->setRelation('translatable', $page);
    $tracker = new CapturingRenderedModelTracker;

    $tracker->track($page);
    $tracker->startCapturingIdentities();
    $tracker->startCapturingIdentities();
    $tracker->track($page);

    $inner = $tracker->stopCapturingIdentities();
    $tracker->trackIdentities(new RenderedModelIdentitiesData(['language' => ['3']]));
    $outer = $tracker->stopCapturingIdentities();

    $shown = [$page->getMorphClass() => ['7'], $translation->getMorphClass() => ['9']];
    expect($inner->keysByType)->toBe($shown)
        ->and($outer->keysByType)->toBe([...$shown, 'language' => ['3']])
        ->and($tracker->tracked($page->getMorphClass()))->toBe(0);
});

it('names a model without a morph alias by its class', function (): void {
    $notice = (new PublicNotice)->forceFill(['id' => 4]);
    $tracker = new CapturingRenderedModelTracker;

    $tracker->startCapturingIdentities();
    $tracker->track($notice);
    $tracker->trackByClass((new PublicNotice)->forceFill(['id' => 5]), PublicNotice::class);
    $tracker->track(new PublicNotice);

    expect($tracker->stopCapturingIdentities()->keysByType)->toBe([PublicNotice::class => ['4', '5']]);
});
