<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildCapellSiteFromSpecAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\CreateThemeAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Models\Theme;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
});

function themeReuseSpec(string $primary = '#123456'): CapellSiteSpecData
{
    return CapellSiteSpecData::validateAndCreate([
        'site' => ['name' => 'Theme Reuse Co', 'businessName' => 'Theme Reuse'],
        'language' => ['code' => 'en'],
        'theme' => ['key' => 'reused-theme', 'colors' => ['primary' => $primary]],
        'pages' => [[
            'name' => 'Home',
            'slug' => 'home',
            'title' => 'Home title',
            'pageType' => 'default',
            'order' => 0,
            'sections' => [['type' => 'content', 'content' => '<p>Copy.</p>']],
        ]],
        'initialVisibility' => 'private',
        'acknowledgePublic' => false,
    ]);
}

/** An installed theme an administrator has renamed and switched the header and footer off on. */
function installedCustomisedTheme(): Theme
{
    $theme = CreateThemeAction::run('reused-theme', 'Our House Theme');
    $meta = $theme->meta ?? [];
    $meta['colors'] = ['primary' => '#123456'];
    $meta['header'] = false;
    $meta['footer'] = false;
    $meta['editor']['header']['enabled'] = false;
    $meta['editor']['footer']['enabled'] = false;
    $theme->forceFill(['meta' => $meta])->save();

    return $theme->refresh();
}

it("keeps an installed theme's name and layout defaults when a spec reuses it", function (): void {
    $before = installedCustomisedTheme()->only(['name', 'default', 'meta']);

    BuildCapellSiteFromSpecAction::run(themeReuseSpec());

    $after = Theme::query()->where('key', 'reused-theme')->firstOrFail();

    expect($after->name)->toBe('Our House Theme')
        ->and($after->only(['name', 'default', 'meta']))->toBe($before)
        ->and(Theme::query()->where('key', 'reused-theme')->count())->toBe(1);
});

it('changes only the settings the spec names when it reuses an installed theme', function (): void {
    $before = installedCustomisedTheme();

    BuildCapellSiteFromSpecAction::run(themeReuseSpec('#abcdef'), overwriteShared: true);

    $after = Theme::query()->where('key', 'reused-theme')->firstOrFail();
    $expected = $before->meta;
    $expected['colors'] = [...($expected['colors'] ?? []), 'primary' => '#abcdef'];

    expect($after->name)->toBe('Our House Theme')
        ->and($after->meta)->toBe($expected);
});

it('still creates a theme the install does not have yet', function (): void {
    BuildCapellSiteFromSpecAction::run(themeReuseSpec());

    $theme = Theme::query()->where('key', 'reused-theme')->firstOrFail();

    expect($theme->name)->toBe('Reused-theme')
        ->and($theme->meta['header'] ?? null)->toBeTrue()
        ->and($theme->meta['footer'] ?? null)->toBeTrue();
});
