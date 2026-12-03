<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Support\Facades\Cache;

uses(CreatesAdminUser::class)
    ->group('page');

/**
 * A listing resource that narrows Pages to one blueprint group, as the Blog
 * package's Articles resource does.
 */
final class SiteTabCountsArticleResource extends PageResource
{
    #[Override]
    public static function applyTypeAdminResourceConstraint(BuilderContract $query, ?bool $systemPages = null): void
    {
        $query->where('group', 'site-tab-counts-article');
    }
}

final class SiteTabCountsListArticles extends ListPages
{
    #[Override]
    public static function getResource(): string
    {
        return SiteTabCountsArticleResource::class;
    }
}

it('counts site tab badges with the listing resource constraint, not every page', function (): void {
    test()->actingAsAdmin();
    Cache::flush();

    $pageType = Blueprint::factory()->page()->createOne(['group' => null]);
    $articleType = Blueprint::factory()->page()->createOne(['group' => 'site-tab-counts-article']);
    $site = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();

    Page::factory()->count(3)->site($site)->type($pageType)->create();
    Page::factory()->site($site)->type($articleType)->createOne();
    Page::factory()->count(2)->site($otherSite)->type($pageType)->create();

    $tabs = resolve(SiteTabCountsListArticles::class)->getTabs();

    expect($tabs[$site->getKey()]->getBadge())->toBe('1')
        ->and($tabs[$otherSite->getKey()]->getBadge())->toBe('0');
});
