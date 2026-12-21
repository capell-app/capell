<?php

declare(strict_types=1);

use Capell\Admin\Actions\Themes\BuildThemeImpactPreviewAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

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
