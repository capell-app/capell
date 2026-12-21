<?php

declare(strict_types=1);

use Capell\Admin\Actions\Themes\BuildThemeImpactPreviewAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;

uses(CreatesAdminUser::class)
    ->group('theme');

it('lists the pages that use a theme through their site or layout, and no others', function (): void {
    test()->actingAsAdmin();

    $theme = Theme::factory()->createOne();
    $otherTheme = Theme::factory()->createOne();

    $themedSite = Site::factory()->withTranslations()->createOne(['theme_id' => $theme->getKey()]);
    $otherSite = Site::factory()->withTranslations()->createOne(['theme_id' => $otherTheme->getKey()]);

    Page::factory()->site($themedSite)->createOne(['name' => 'Via site']);
    $themedLayout = Layout::factory()->site($otherSite)->createOne(['theme_id' => $theme->getKey()]);
    Page::factory()->site($otherSite)->layout($themedLayout)->createOne(['name' => 'Via layout']);
    Page::factory()->site($otherSite)->createOne(['name' => 'Unrelated']);

    $preview = BuildThemeImpactPreviewAction::run($theme);

    expect($preview->pageCount)->toBe(2)
        ->and($preview->siteCount)->toBe(2)
        ->and(collect($preview->pages)->pluck('name')->sort()->values()->all())->toBe(['Via layout', 'Via site']);
});

it('fails closed without update access to the theme', function (): void {
    $theme = Theme::factory()->createOne();

    expect(BuildThemeImpactPreviewAction::run($theme))->toBeNull();
});

it('leaves out pages whose layout names a different theme', function (): void {
    test()->actingAsAdmin();

    $theme = Theme::factory()->createOne();
    $otherTheme = Theme::factory()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['theme_id' => $theme->getKey()]);

    $otherLayout = Layout::factory()->site($site)->createOne(['theme_id' => $otherTheme->getKey()]);
    $plainLayout = Layout::factory()->site($site)->createOne(['theme_id' => null]);
    Page::factory()->site($site)->layout($otherLayout)->createOne(['name' => 'Other theme layout']);
    Page::factory()->site($site)->layout($plainLayout)->createOne(['name' => 'Unthemed layout']);
    Page::factory()->site($site)->createOne(['name' => 'No layout']);

    $names = collect(BuildThemeImpactPreviewAction::run($theme)->pages)->pluck('name')->sort()->values()->all();

    expect($names)->toBe(['No layout', 'Unthemed layout']);
});

it('does not rebuild the list on a repeat render such as a live field update', function (): void {
    test()->actingAsAdmin();

    $theme = Theme::factory()->createOne();
    Page::factory()->site(Site::factory()->withTranslations()->createOne(['theme_id' => $theme->getKey()]))->createOne();

    BuildThemeImpactPreviewAction::run($theme);

    DB::enableQueryLog();
    BuildThemeImpactPreviewAction::run($theme);
    $pageQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'pages'))->count();
    DB::disableQueryLog();

    expect($pageQueries)->toBe(0);
});
