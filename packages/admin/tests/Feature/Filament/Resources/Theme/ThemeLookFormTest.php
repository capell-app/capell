<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('theme');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->theme()->default()->create();

    $preset = static fn (string $key, array $values): ThemePresetData => new ThemePresetData(
        key: $key,
        name: ucfirst($key),
        description: '',
        previewImage: '/themes/harbour.jpg',
        values: $values,
    );
    $registry = new ThemeRegistry;
    $registry->register(definition: new ThemeDefinitionData(
        key: 'harbour',
        name: 'Harbour',
        description: 'A theme for the tests.',
        package: 'capell-app/harbour',
        previewImage: '/themes/harbour.jpg',
        tags: [],
        bestFit: [],
        presets: [
            $preset('day', ['primaryColor' => '#241A2B', 'accentColor' => '#4a2157', 'surfaceColor' => '#fdfdfd', 'headingFont' => 'sora', 'radius' => 'none']),
            $preset('night', ['primaryColor' => '#f4f1ea', 'accentColor' => '#e6b17a', 'surfaceColor' => '#141110', 'headingFont' => 'fraunces', 'radius' => 'lg']),
        ],
        includedSections: ['navigation', 'footer'],
        assets: ['css' => 'harbour.css'],
    ));
    app()->instance(ThemeRegistry::class, $registry);
});

/** @param array<string, mixed> $editor */
function harbourTheme(array $editor = []): Theme
{
    return Theme::factory()->createOne(['key' => 'harbour', 'name' => 'Harbour', 'meta' => $editor === [] ? [] : ['editor' => $editor], 'admin' => []]);
}

/** @param array<string, mixed> $editor */
function foundationTheme(array $editor): Theme
{
    resolve(ThemeRegistry::class)->register(definition: new ThemeDefinitionData(
        key: 'default',
        name: 'Foundation',
        description: 'Foundation, as far as the tests need it.',
        package: 'capell-app/theme-foundation',
        previewImage: '/themes/foundation.jpg',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(
            key: 'default',
            name: 'Foundation',
            description: '',
            previewImage: '/themes/foundation.jpg',
            values: ['primaryColor' => '#241a2b', 'accentColor' => '#4a2157', 'surfaceColor' => '#ffffff'],
        )],
        includedSections: ['navigation', 'footer'],
        assets: ['css' => 'foundation.css'],
    ));

    return Theme::factory()->createOne(['key' => 'default', 'name' => 'Foundation', 'meta' => ['editor' => $editor], 'admin' => []]);
}

/** @param array<string, mixed> $values */
function overrideHarbour(array $values): void
{
    $settings = resolve(ThemeStudioSettings::class);
    $settings->themeOverrides = [...$settings->themeOverrides, 'harbour' => $values];
    $settings->save();
}

/** @return array<string, mixed> */
function harbourOverrides(): array
{
    return resolve(ThemeStudioSettings::class)->refresh()->themeOverrides['harbour'] ?? [];
}

function openThemeForm(Theme $theme): Testable
{
    return Livewire::test(ManageThemes::class)->mountTableAction(EditAction::class, $theme);
}

it('opens with colours, fonts, header, page and footer, and keeps the rest in one closed part at the end', function (): void {
    $words = [
        __('capell-admin::theme-editor.descriptions.colours'),
        __('capell-admin::theme-editor.sections.fonts'),
        __('capell-admin::theme-editor.descriptions.header'),
        __('capell-admin::theme-editor.descriptions.surface'),
        __('capell-admin::theme-editor.descriptions.footer'),
        __('capell-admin::theme-editor.descriptions.advanced'),
        __('capell-admin::form.theme_identity'),
        __('capell-admin::theme-library.labels.presets'),
        __('capell-admin::theme-editor.fields.neutral_color'),
        __('capell-admin::theme-editor.fields.asset_paths'),
        __('capell-admin::theme-editor.fields.build_path'),
        __('capell-admin::form.main_class'),
    ];

    openThemeForm(harbourTheme())->assertSeeInOrder($words);
});

it('shows what visitors see now, not colours the site does not use', function (): void {
    // The former form stored its defaults for every theme that was saved once.
    $theme = harbourTheme(['brand' => ['primaryColor' => '#0f766e', 'accentColor' => '#f59e0b', 'neutralColor' => '#111827', 'headingFont' => 'inter', 'radius' => 'md']]);

    openThemeForm($theme)
        ->assertSchemaStateSet([
            'meta.editor.brand.primaryColor' => '#241A2B',
            'meta.editor.brand.accentColor' => '#4a2157',
            'meta.editor.brand.neutralColor' => null,
            'meta.editor.brand.radius' => null,
            'meta.editor.tokens.headingFont' => null,
        ])
        ->assertMountedActionModalSee(__('capell-admin::theme-editor.options.themes_own_colour'))
        ->assertMountedActionModalSee(__('capell-admin::theme-editor.options.themes_own_named', ['name' => 'Sora']));
});

it('shows a colour chosen in the visual editor or in guided setup, and lets the form change it', function (string $page, string $action): void {
    overrideHarbour(['primaryColor' => '#334455', 'headingScale' => 'compact']);
    $theme = harbourTheme();
    $record = $page === ListSites::class ? Site::factory()->theme($theme)->createOne() : $theme;

    Livewire::test($page)
        ->mountTableAction($action, $record)
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#334455'])
        ->fillForm(['meta' => ['editor' => ['brand' => ['primaryColor' => '#aa3300']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toEqual(['primaryColor' => '#aa3300', 'headingScale' => 'compact'])
        ->and(data_get($theme->refresh()->meta, 'editor.brand.primaryColor'))->toBe('#aa3300');
})->with([
    'Themes' => [ManageThemes::class, EditAction::class],
    'a site row' => [ListSites::class, 'edit-theme'],
]);

it('stores the one colour somebody chose and nothing else', function (): void {
    $theme = harbourTheme();

    openThemeForm($theme)
        ->fillForm(['meta' => ['editor' => ['brand' => ['accentColor' => '#aa3300']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(data_get($theme->refresh()->meta, 'editor'))->toBe(['brand' => ['accentColor' => '#aa3300']])
        ->and(data_get($theme->admin, 'editor', []))->toBe([])
        ->and(harbourOverrides())->toBe(['accentColor' => '#aa3300']);
});

it('counts a chosen colour that equals the old default', function (): void {
    $theme = harbourTheme();

    openThemeForm($theme)
        ->fillForm(['meta' => ['editor' => ['brand' => ['primaryColor' => '#0f766e']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toBe(['primaryColor' => '#0f766e']);

    openThemeForm($theme->refresh())->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#0f766e']);
});

it('gives a chosen colour back to the theme', function (): void {
    overrideHarbour(['primaryColor' => '#334455', 'neutralColor' => '#667788']);
    $theme = harbourTheme(['brand' => ['primaryColor' => '#334455', 'neutralColor' => '#667788']]);
    $back = static fn (string $colour): TestAction => TestAction::make('backToTheThemesOwn')->schemaComponent('meta.editor.brand.' . $colour);

    openThemeForm($theme)
        ->assertActionDoesNotExist($back('accentColor'))
        ->callAction($back('primaryColor'))
        ->callAction($back('neutralColor'))
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#241A2B', 'meta.editor.brand.neutralColor' => null])
        ->assertActionDoesNotExist($back('primaryColor'))
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toBe([])
        ->and(data_get($theme->refresh()->meta, 'editor.brand.primaryColor'))->toBeNull()
        ->and(data_get($theme->meta, 'editor.brand.neutralColor'))->toBeNull();
});

it('keeps a chosen font where the site reads it', function (): void {
    $theme = harbourTheme();

    openThemeForm($theme)
        ->fillForm(['meta' => ['editor' => ['tokens' => ['headingFont' => 'fraunces']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(data_get($theme->refresh()->meta, 'editor'))->toBe(['tokens' => ['headingFont' => 'fraunces']]);

    openThemeForm($theme)->assertSchemaStateSet(['meta.editor.tokens.headingFont' => 'fraunces']);
});

it('lets the colours nobody chose follow another preset', function (): void {
    overrideHarbour(['accentColor' => '#aa3300']);

    openThemeForm(harbourTheme())
        ->set('mountedActions.0.data.meta.editor.preset.active', 'night')
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#f4f1ea', 'meta.editor.brand.accentColor' => '#aa3300'])
        ->assertMountedActionModalSee(__('capell-admin::theme-editor.options.themes_own_named', ['name' => 'Fraunces']));
});

it('saves a theme whose stored preset it does not have, as visitors see it', function (): void {
    $theme = harbourTheme(['preset' => ['active' => 'default']]);

    openThemeForm($theme)
        ->assertSchemaStateSet(['meta.editor.preset.active' => 'day', 'meta.editor.brand.accentColor' => '#4a2157'])
        ->fillForm(['meta' => ['editor' => ['brand' => ['accentColor' => '#aa3300']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toBe(['accentColor' => '#aa3300']);
});

it('refreshes the cached pages when a colour changed', function (): void {
    Site::factory()->createOne();
    $theme = harbourTheme();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    openThemeForm($theme)
        ->fillForm(['meta' => ['editor' => ['brand' => ['accentColor' => '#aa3300']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toBe(['accentColor' => '#aa3300']);
    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class);
});

it('leaves what visitors see alone when somebody saves something else', function (): void {
    // The former form stored these, and no page of this theme ever showed them. The accent is the theme's own, kept on purpose.
    $stored = ['primaryColor' => '#334455', 'neutralColor' => '#111827', 'radius' => 'xl'];
    $overrides = ['accentColor' => '#4a2157'];
    overrideHarbour($overrides);
    $theme = harbourTheme(['brand' => $stored]);

    openThemeForm($theme)
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#241A2B', 'meta.editor.brand.radius' => null])
        ->fillForm(['meta' => ['editor' => ['footer' => ['copy' => 'Open every day']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(harbourOverrides())->toBe($overrides)
        ->and(data_get($theme->refresh()->meta, 'editor.brand'))->toEqual($stored)
        ->and(data_get($theme->meta, 'editor.footer.copy'))->toBe('Open every day');
});

it('shows the accent that follows a primary colour stored alone for Foundation, and keeps both', function (): void {
    $theme = foundationTheme(['brand' => ['primaryColor' => '#225577', 'accentColor' => '#f59e0b']]);

    openThemeForm($theme)
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#225577', 'meta.editor.brand.accentColor' => '#225577'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(resolve(ThemeStudioSettings::class)->refresh()->themeOverrides)->toBe([])
        ->and(data_get($theme->refresh()->meta, 'editor.brand'))->toEqual(['primaryColor' => '#225577', 'accentColor' => '#f59e0b']);
});

it('lets the accent of Foundation follow the primary colour, and gives it back to the theme', function (): void {
    $theme = foundationTheme(['brand' => ['primaryColor' => '#225577']]);
    $primary = 'mountedActions.0.data.meta.editor.brand.primaryColor';

    openThemeForm($theme)
        ->set($primary, '#aa3300')
        ->assertSchemaStateSet(['meta.editor.brand.accentColor' => '#aa3300'])
        ->callAction(TestAction::make('backToTheThemesOwn')->schemaComponent('meta.editor.brand.accentColor'))
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#aa3300', 'meta.editor.brand.accentColor' => '#4a2157'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    // On the record a primary colour without an accent would colour the buttons and links as well.
    expect(resolve(ThemeStudioSettings::class)->refresh()->themeOverrides)->toBe(['default' => ['primaryColor' => '#aa3300']])
        ->and(data_get($theme->refresh()->meta, 'editor.brand'))->toBeNull();

    openThemeForm($theme)->assertSchemaStateSet(['meta.editor.brand.accentColor' => '#4a2157']);
});

it('says so when a chosen colour is hard to read on the background', function (): void {
    openThemeForm(harbourTheme())
        ->assertDontSee(__('capell-admin::theme-editor.help.hard_to_read'))
        ->set('mountedActions.0.data.meta.editor.brand.accentColor', '#ffee88')
        ->assertMountedActionModalSee(__('capell-admin::theme-editor.help.hard_to_read'));
});

it('has every word of the form in German', function (): void {
    $words = static fn (string $language): array => array_keys(Arr::dot(require dirname(__DIR__, 5) . '/resources/lang/' . $language . '/theme-editor.php'));

    expect($words('de'))->toBe($words('en'));
});

it('does not open the colour picker by Tab, only by a click', function (): void {
    openThemeForm(harbourTheme())
        ->assertMountedActionModalSeeHtml('x-on:focus.capture.stop=""')
        ->assertMountedActionModalSeeHtml('x-on:click="isOpen() || $refs.panel.open($refs.input)"')
        ->assertMountedActionModalSeeHtml('x-on:change="$nextTick(() => commitState())"');
});
