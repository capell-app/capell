<?php

declare(strict_types=1);

use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\HasRetainedDeletionDependenciesAction;
use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Actions\SiteReplicatedAction;
use Capell\Core\Actions\ValidatePageHierarchyAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * Two people creating pages at the same moment used to give two pages the same place. Here the tree says
 * the other site's page is beneath this site's page, and that this page's own child is somewhere else.
 *
 * @return array{page: Page, child: Page, other: Page, otherChild: Page}
 */
function damagedPageTree(): array
{
    [$site, $otherSite] = [Site::factory()->withTranslations()->createOne(), Site::factory()->withTranslations()->createOne()];
    $page = Page::factory()->site($site)->withTranslations($site->siteDomains->first()->language)->createOne(['name' => 'Services']);
    $child = Page::factory()->parent($page)->withTranslations($site->siteDomains->first()->language)->createOne(['name' => 'Repairs']);
    $other = Page::factory()->site($otherSite)->withTranslations($otherSite->siteDomains->first()->language)->createOne(['name' => 'Other site']);
    $otherChild = Page::factory()->parent($other)->withTranslations($otherSite->siteDomains->first()->language)->createOne(['name' => 'Other site child']);

    foreach ([[$page, 1, 6, 0], [$other, 2, 5, 0], [$otherChild, 3, 4, 1], [$child, 7, 8, 1]] as [$record, $left, $right, $depth]) {
        DB::table('pages')->where('id', $record->id)->update(['_lft' => $left, '_rgt' => $right, 'depth' => $depth]);
    }

    return array_map(static fn (Page $record): Page => $record->refresh(), ['page' => $page, 'child' => $child, 'other' => $other, 'otherChild' => $otherChild]);
}

it('deletes and restores only the pages of its own site that belong to the page', function (): void {
    ['page' => $page, 'child' => $child, 'other' => $other, 'otherChild' => $otherChild] = damagedPageTree();

    $page->delete();

    expect(Page::onlyTrashed()->pluck('id')->all())->toEqualCanonicalizing([$page->id, $child->id])
        ->and($other->refresh()->trashed())->toBeFalse()
        ->and($otherChild->refresh()->trashed())->toBeFalse();

    $other->delete();
    $page->refresh()->restore();

    expect(Page::onlyTrashed()->pluck('id')->all())->toEqualCanonicalizing([$other->id, $otherChild->id])
        ->and($child->refresh()->trashed())->toBeFalse();
});

it('deletes for good only the pages of its own site and leaves the places of the others alone', function (): void {
    ['page' => $page, 'child' => $child, 'other' => $other, 'otherChild' => $otherChild] = damagedPageTree();

    $page->forceDelete();

    expect(Page::withTrashed()->pluck('id')->all())->toEqualCanonicalizing([$other->id, $otherChild->id])
        ->and($child->fresh())->toBeNull()
        ->and([$other->refresh()->getLft(), $other->getRgt()])->toBe([2, 5]);
});

it('deletes only its own pages when a site is deleted', function (): void {
    ['page' => $page, 'child' => $child] = damagedPageTree();

    expect(DeleteSiteAction::run($page->site))->toBeTrue()
        ->and(Page::onlyTrashed()->pluck('id')->all())->toEqualCanonicalizing([$page->id, $child->id]);
});

it('does not count a page of another site as a reason to keep this one', function (): void {
    ['page' => $page, 'child' => $child] = damagedPageTree();

    expect(HasRetainedDeletionDependenciesAction::run($page))->toBeTrue();

    $child->forceDelete();

    expect(HasRetainedDeletionDependenciesAction::run($page->refresh()))->toBeFalse();
});

it('changes only the addresses beneath the page when its address changes', function (): void {
    ['page' => $page, 'child' => $child, 'otherChild' => $otherChild] = damagedPageTree();
    $address = static fn (Page $record): string => (string) $record->fresh()?->pageUrl?->url;
    $otherAddress = $address($otherChild);

    $translation = $page->translations()->firstOrFail();
    $translation->meta = [...$translation->meta ?? [], 'slug' => 'what-we-do'];
    $translation->save();

    expect($otherAddress)->not->toBe('')
        ->and($address($child))->toStartWith('/what-we-do/')
        ->and($address($otherChild))->toBe($otherAddress);
});

it('finds the pages above and beneath a page through its parent', function (): void {
    ['page' => $page, 'child' => $child, 'other' => $other, 'otherChild' => $otherChild] = damagedPageTree();
    $loaded = Page::query()->with(['ancestors', 'descendants'])->get()->keyBy('id');

    expect($child->ancestors()->getQuery()->pluck('id')->all())->toBe([$page->id])
        ->and($page->descendants()->getQuery()->pluck('id')->all())->toBe([$child->id])
        ->and($loaded->firstOrFail('id', $child->id)->ancestors->modelKeys())->toBe([$page->id])
        ->and($loaded->firstOrFail('id', $page->id)->descendants->modelKeys())->toBe([$child->id])
        ->and($loaded->firstOrFail('id', $other->id)->ancestors->modelKeys())->toBe([])
        ->and($otherChild->isDescendantOf($page))->toBeFalse()
        ->and($child->isDescendantOf($page))->toBeTrue()
        ->and(Page::query()->whereDescendantOf($page, not: true)->pluck('id')->all())->toEqualCanonicalizing([$page->id, $other->id, $otherChild->id]);
});

it('ends when a page leads back to itself', function (): void {
    $first = Page::factory()->createOne();
    $second = Page::factory()->parent($first)->createOne();
    DB::table('pages')->where('id', $first->id)->update(['parent_id' => $second->id]);

    expect($first->fresh()->ancestors()->getQuery()->pluck('id')->all())->toContain($second->id)
        ->and($first->fresh()->descendants()->getQuery()->pluck('id')->all())->toContain($second->id)
        ->and(CheckPageTreeAction::run()->brokenParentIds)->toHaveCount(1);

    $first->fresh()->delete();

    expect(Page::query()->count())->toBe(0);
});

it('moves a page whose place in the tree is wrong', function (): void {
    ['page' => $page, 'child' => $child] = damagedPageTree();
    $target = Page::factory()->site($page->site)->createOne();

    // The page now sits inside a page it is about to be moved around, which the numbers alone cannot do.
    DB::table('pages')->where('id', $child->id)->update(['_lft' => 9, '_rgt' => 9]);
    $child->refresh()->appendToNode($target)->save();

    expect($child->refresh()->parent_id)->toBe($target->id)
        ->and(ValidatePageHierarchyAction::run())->toBeFalse();
});

it('copies every page of a site whose tree is wrong', function (): void {
    ['page' => $page, 'child' => $child] = damagedPageTree();
    // The child is listed before its parent, so the tree looks as if it starts at the child.
    DB::table('pages')->where('id', $child->id)->update(['_lft' => 0, '_rgt' => 1]);

    $replica = SiteReplicatedAction::run($page->site, ['copy_pages' => true]);

    $copies = Page::query()->where('site_id', $replica->id)->get()->keyBy('name');

    expect($copies->keys()->all())->toEqualCanonicalizing(['Services', 'Repairs'])
        ->and($copies->firstOrFail('name', 'Repairs')->parent_id)->toBe($copies->firstOrFail('name', 'Services')->id);
});

it('leaves the tree right after a site is copied', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Page::factory()->parent($page)->count(2)->withTranslations()->create();

    SiteReplicatedAction::run($page->site, ['copy_pages' => true]);

    expect(Page::query()->count())->toBe(6)
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
});
