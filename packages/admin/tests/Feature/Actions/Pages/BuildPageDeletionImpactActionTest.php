<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildPageDeletionImpactAction;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Admin\Tests\Unit\Support\Pages\Fixtures\NonPageablePageForResolverTest;
use Capell\Core\Actions\ContentGraph\StoreContentGraphEdgeAction;
use Capell\Core\Data\ContentGraph\ContentGraphEdgeData;
use Capell\Core\Data\ContentGraph\ContentGraphNodeData;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeStrength;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Exceptions;

uses(CreatesAdminUser::class);

/** Stores the link the way Capell records it, so a change in how links are stored fails here. */
function linkTo(Model $target, Page $source, ?int $siteId = null): void
{
    StoreContentGraphEdgeAction::run(new ContentGraphEdgeData(
        source: ContentGraphNodeData::fromModel($source),
        target: ContentGraphNodeData::fromModel($target),
        kind: ContentGraphEdgeKind::LinksToPage,
        strength: ContentGraphEdgeStrength::Strong,
        sourcePackage: 'capell/core',
        siteId: $siteId ?? (int) $target->getAttribute('site_id'),
    ));
}

it('reports URLs and incoming links with a safe pageable URL filter', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    PageUrl::factory()->page($page)->site($page->site)->language($page->site->language)->count(2)->create();
    Page::factory()->count(2)->create(['parent_id' => $page->getKey(), 'site_id' => $page->site_id]);
    linkTo($page, Page::factory()->createOne(['site_id' => $page->site_id]));

    $impact = BuildPageDeletionImpactAction::run($page->loadCount(['pageUrls', 'children']));

    expect($impact->knownReferenceCount)->toBe(3)
        ->and($impact->authoritative)->toBeFalse()
        ->and($impact->affectedLabel)->not->toContain('child page')->toContain('2 known page URLs')->toContain('1 page or block links here')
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
        ->and($bulk->affectedLabel)->toContain('1 page or block links here')
        ->and($bulk->authoritative)->toBeFalse();
});

it('names addresses, redirects, menus and pages apart, for one page and for several', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    $page->pageUrls()->delete();
    PageUrl::factory()->page($page)->site($page->site)->language($page->site->language)->createOne();
    PageUrl::factory()->page($page)->site($page->site)->language($page->site->language)->count(2)->create(['type' => UrlTypeEnum::Redirect, 'target_url' => '/new']);
    linkTo($page, Page::factory()->createOne(['site_id' => $page->site_id]));

    app()->instance(BuildPageDeletionImpactAction::MENU_COUNTER, static fn (array $pages): int => count($pages) + 1);

    $one = BuildPageDeletionImpactAction::run($page->refresh());

    expect($one->affectedLabel)->toBe('1 known page URL, 2 redirects, 2 menus link here, 1 page or block links here')
        ->and($one->knownReferenceCount)->toBe(6)
        ->and(BuildPageDeletionImpactAction::make()->handleMany([$page])->affectedLabel)->toBe($one->affectedLabel);
});

it('still describes the delete when the package that has the menus cannot count them', function (): void {
    $this->actingAsAdmin();
    Exceptions::fake();
    $page = Page::factory()->createOne();
    $page->pageUrls()->delete();
    linkTo($page, Page::factory()->createOne(['site_id' => $page->site_id]));

    app()->instance(BuildPageDeletionImpactAction::MENU_COUNTER, static fn (): int => throw new RuntimeException('The menus cannot be read.'));

    expect(BuildPageDeletionImpactAction::run($page->refresh())->affectedLabel)->toBe('1 page or block links here');

    Exceptions::assertReported(RuntimeException::class);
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

    linkTo($article, $page);

    $impact = BuildPageDeletionImpactAction::run($article);

    expect($impact->knownReferenceCount)->toBe(1)
        ->and($impact->affectedLabel)->toContain('1 page or block links here')->not->toContain('child page')
        ->and(resolve(BuildPageDeletionImpactAction::class)->handleMany([$article])->knownReferenceCount)->toBe(1);
});

/** @return list<Page> */
function pagesUnder(Page $parent, string ...$names): array
{
    return array_map(static fn (string $name): Page => Page::factory()->createOne([
        'name' => $name,
        'parent_id' => $parent->getKey(),
        'site_id' => $parent->site_id,
    ]), array_values($names));
}

it('names every page that goes with a deleted page, however deep, and says where to get them back', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne(['name' => 'Services']);
    [$weddings] = pagesUnder($page, 'Weddings');

    expect(BuildPageDeletionImpactAction::run($page->refresh())->pagesLabel)
        ->toBe('This also deletes the page under it: Weddings. You can bring it back from the deleted pages in the list.');

    pagesUnder($weddings, 'Prices');
    $impact = BuildPageDeletionImpactAction::run($page->refresh());

    expect($impact->pagesLabel)
        ->toBe('This also deletes the 2 pages under it: Weddings, Prices. You can bring them back from the deleted pages in the list.')
        ->and((string) $impact->affectedLabel)->not->toContain('child page');
});

it('names the first pages and counts the rest', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    pagesUnder($page, ...array_map(static fn (int $number): string => 'Page ' . $number . '.', range(1, 17)));

    expect(BuildPageDeletionImpactAction::run($page->refresh())->pagesLabel)
        ->toContain('the 17 pages under it: Page 1., Page 2., Page 3., Page 4., Page 5. and 12 more')
        ->not->toContain('Page 6.');
});

it('leaves pages that were selected themselves out of the pages that also go', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->createOne();
    [$selected] = pagesUnder($page, 'Selected child', 'Other child');

    $impact = BuildPageDeletionImpactAction::make()->handleMany([$page->refresh(), $selected->refresh()]);

    expect($impact->pagesLabel)->toContain('This also deletes the page under them: Other child.')
        ->and($impact->pagesLabel)->not->toContain('Selected child');
});

it('says nothing about other pages when none go', function (): void {
    $this->actingAsAdmin();

    expect(BuildPageDeletionImpactAction::run(Page::factory()->createOne())->pagesLabel)->toBeNull();
});

it('names only the pages under it that the person can open', function (): void {
    $page = Page::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    pagesUnder($page, 'Weddings');
    [$elsewhere] = pagesUnder($page, 'Private plans');
    // The page tree keeps a page on its parent's site, so an older record is made by hand.
    Page::query()->whereKey($elsewhere->getKey())->toBase()->update(['site_id' => $otherSite->getKey()]);
    $this->actingAs(ScopedAdminUser::make(collect([$page->site_id])));

    expect(BuildPageDeletionImpactAction::run($page->refresh())->pagesLabel)
        ->toContain('This also deletes the page under it: Weddings.')
        ->not->toContain('Private plans');
});
