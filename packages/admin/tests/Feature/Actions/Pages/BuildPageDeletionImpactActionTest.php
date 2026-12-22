<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildPageDeletionImpactAction;
use Capell\Admin\Tests\Unit\Support\Pages\Fixtures\NonPageablePageForResolverTest;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

uses(CreatesAdminUser::class);

function linkTo(Page $target, Page $source, ?int $siteId = null): void
{
    ContentGraphEdge::query()->create([
        'source_type' => $source->getMorphClass(),
        'source_id' => $source->getKey(),
        'target_type' => $target->getMorphClass(),
        'target_id' => $target->getKey(),
        'kind' => ContentGraphEdgeKind::LinksToPage->value,
        'strength' => 'strong',
        'source_package' => 'capell/core',
        'site_id' => $siteId ?? $target->site_id,
    ]);
}

it('reports child pages, URLs and incoming links with a safe pageable URL filter', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    PageUrl::factory()->page($page)->site($page->site)->language($page->site->language)->count(2)->create();
    Page::factory()->count(2)->create(['parent_id' => $page->getKey(), 'site_id' => $page->site_id]);
    linkTo($page, Page::factory()->createOne(['site_id' => $page->site_id]));

    $impact = BuildPageDeletionImpactAction::run($page->loadCount(['pageUrls', 'children']));

    expect($impact->knownReferenceCount)->toBe(5)
        ->and($impact->authoritative)->toBeFalse()
        ->and($impact->affectedLabel)->toContain('2 child pages')->toContain('2 known page URLs')->toContain('1 page or menu links here')
        ->and(urldecode((string) $impact->referencesUrl))
        ->toContain('filters[pageable][pageable_type]=' . $page->getMorphClass())
        ->toContain('filters[pageable][pageable_id]=' . $page->getKey());
});

it('gives bulk deletion the same consequences and counts a shared link once', function (): void {
    $this->actingAsAdmin();
    $first = Page::factory()->createOne();
    $second = Page::factory()->createOne(['site_id' => $first->site_id]);
    $linker = Page::factory()->createOne(['site_id' => $first->site_id]);
    linkTo($first, $linker);
    linkTo($second, $linker);

    $impact = BuildPageDeletionImpactAction::run($first)->knownReferenceCount;
    $bulk = BuildPageDeletionImpactAction::make()->handleMany([$first, $second]);

    expect($impact)->toBeGreaterThanOrEqual(1)
        ->and($bulk->affectedLabel)->toContain('1 page or menu links here')
        ->and($bulk->authoritative)->toBeFalse();
});

it('does not count links from pages in the same delete', function (): void {
    $this->actingAsAdmin();
    $first = Page::factory()->createOne();
    $second = Page::factory()->createOne(['site_id' => $first->site_id]);
    linkTo($first, $second);

    $impact = BuildPageDeletionImpactAction::make()->handleMany([$first, $second]);

    expect($impact->affectedLabel ?? '')->not->toContain('link');
});

it('does not claim links or a URL filter when nothing is affected', function (): void {
    $page = Page::factory()->createOne();
    $page->pageUrls()->delete();

    $impact = BuildPageDeletionImpactAction::run($page);

    expect($impact->knownReferenceCount)->toBe(0)
        ->and($impact->affectedLabel)->toBeNull()
        ->and($impact->referencesUrl)->toBeNull();
});

it('describes deleting a page type that is not a Page model, such as a blog article', function (): void {
    $morphMap = Relation::morphMap();
    Relation::morphMap(['custom-page-type' => NonPageablePageForResolverTest::class]);
    $this->beforeApplicationDestroyed(static function () use ($morphMap): void {
        Relation::morphMap($morphMap, false);
    });

    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    // Even if a Page happens to share its number as a parent, this page type has no child pages.
    Page::factory()->createOne(['parent_id' => $page->getKey(), 'site_id' => $page->site_id]);

    $article = NonPageablePageForResolverTest::query()->whereKey($page->getKey())->firstOrFail();
    $article->setRelation('pageUrls', new Collection);

    ContentGraphEdge::query()->create([
        'source_type' => $page->getMorphClass(),
        'source_id' => $page->getKey(),
        'target_type' => $article->getMorphClass(),
        'target_id' => $article->getKey(),
        'kind' => ContentGraphEdgeKind::LinksToPage->value,
        'strength' => 'strong',
        'source_package' => 'capell/core',
        'site_id' => $page->site_id,
    ]);

    $impact = BuildPageDeletionImpactAction::run($article);

    expect($impact->knownReferenceCount)->toBe(1)
        ->and($impact->affectedLabel)->toContain('1 page or menu links here')->not->toContain('child page')
        ->and(resolve(BuildPageDeletionImpactAction::class)->handleMany([$article])->knownReferenceCount)->toBe(1);
});
