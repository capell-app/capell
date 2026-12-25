<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\EditAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('theme');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->theme()->default()->create();

    $registry = new ThemeRegistry;
    $registry->register(definition: new ThemeDefinitionData(
        key: 'harbour',
        name: 'Harbour',
        description: 'Theme test definition.',
        package: 'capell-app/harbour',
        previewImage: '/themes/harbour.jpg',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(key: 'default', name: 'Default', description: 'Default preset.', previewImage: '/themes/harbour.jpg', values: [])],
        includedSections: ['navigation', 'footer'],
        assets: [],
        frontend: ['editor' => [
            'groups' => ['layout' => ['cardStyle']],
            'tokens' => ['cardStyle' => ['options' => ['flat', 'raised']]],
        ]],
    ));
    app()->instance(ThemeRegistry::class, $registry);
});

/** @return array<string, mixed> */
function olderThemeSettings(): array
{
    return [
        'footer_background' => '#101010',
        'footer_spacing' => 'compact',
        'header_background' => '#202020',
        'header_divider' => false,
        'header_position' => 'sticky',
        'sticky_header' => true,
        'link_color' => '#303030',
        'divider_color' => '#404040',
        'dark_mode_toggle' => 'off',
        'secondary_containers' => ['sidebar', 'aside'],
        'colors' => ['primary' => '#505050', 'black' => '#000000'],
    ];
}

it('keeps every stored setting that the theme form does not show', function (string $page, string $action): void {
    $theme = Theme::factory()->createOne([
        'key' => 'harbour',
        'name' => 'Harbour',
        'meta' => [
            ...olderThemeSettings(),
            'editor' => [
                'brand' => ['primaryColor' => '#0f766e', 'spacing' => 'airy'],
                'surface' => ['headingScale' => 'expressive'],
                'tokens' => ['headingFont' => 'sora', 'cardStyle' => 'raised'],
                'assets' => ['paths' => ['one.css', 'two.css']],
            ],
        ],
        'admin' => ['image' => 'themes/harbour.png', 'note' => 'Kept', 'editor' => ['description' => 'Old words']],
    ]);
    $record = $page === ListSites::class ? Site::factory()->theme($theme)->createOne() : $theme;

    Livewire::test($page)
        ->mountTableAction($action, $record)
        ->fillForm([
            'meta' => ['editor' => [
                'brand' => ['primaryColor' => '#123456'],
                'tokens' => ['cardStyle' => null],
                'assets' => ['paths' => 'two.css'],
            ]],
            'admin' => ['editor' => ['description' => 'New words']],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $meta = $theme->refresh()->meta;

    expect($meta)->toMatchArray(olderThemeSettings())
        ->and(data_get($meta, 'editor.brand.spacing'))->toBe('airy')
        ->and(data_get($meta, 'editor.surface.headingScale'))->toBe('expressive')
        ->and(data_get($meta, 'editor.tokens'))->toBe(['headingFont' => 'sora'])
        // What the form does show is the person's to change, also to empty or shorten.
        ->and(data_get($meta, 'editor.brand.primaryColor'))->toBe('#123456')
        ->and(data_get($meta, 'editor.assets.paths'))->toBe(['two.css'])
        ->and(data_get($theme->admin, 'image'))->toBe('themes/harbour.png')
        ->and(data_get($theme->admin, 'note'))->toBe('Kept')
        ->and(data_get($theme->admin, 'editor.description'))->toBe('New words');
})->with([
    'Themes' => [ManageThemes::class, EditAction::class],
    'a site row' => [ListSites::class, 'edit-theme'],
]);
