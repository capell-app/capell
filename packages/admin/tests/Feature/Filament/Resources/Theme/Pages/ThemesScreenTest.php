<?php

declare(strict_types=1);

use Capell\Admin\Actions\Themes\CreateThemePreviewUrlAction;
use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Admin\Data\Themes\ThemeDiagnosticsData;
use Capell\Admin\Data\Themes\ThemeLibraryCardData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('theme');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->theme()->default()->create();
});

/** @param  array<string, mixed>  $values */
function themesScreenDefinition(string $key, string $name, string $picture = '', array $values = [], ?string $description = null): ThemeDefinitionData
{
    $registry = app()->bound(ThemeRegistry::class) ? resolve(ThemeRegistry::class) : new ThemeRegistry;
    $definition = new ThemeDefinitionData(
        key: $key,
        name: $name,
        description: $description ?? 'For ' . $name . ' people.',
        package: 'vendor/theme-' . $key,
        previewImage: $picture,
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(key: 'first', name: 'First', description: '', previewImage: '', values: $values)],
        assets: ['frontend' => '/' . $key . '.css'],
    );
    $registry->register(definition: $definition);
    app()->instance(ThemeRegistry::class, $registry);

    return $definition;
}

/** @return array{business: Theme, blog: Theme, site: Site, home: Page} */
function themesScreenRecords(): array
{
    themesScreenDefinition('business', 'Business', values: ['primaryColor' => '#1f4d3a', 'surfaceColor' => '#fefefe', 'foregroundColor' => '#1b211e']);
    themesScreenDefinition('blog', 'Blog', '/pictures/blog.webp');
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business', 'default' => true, 'meta' => []]);
    $blog = Theme::factory()->createOne(['key' => 'blog', 'name' => 'Blog', 'default' => false, 'meta' => []]);
    $site = Site::factory()->theme($business)->default()->withTranslations()->create(['name' => 'Hartley']);
    $home = Page::factory()->site($site)->home()->withTranslations(languages: $site->language, slug: '/')->create();

    return ['business' => $business, 'blog' => $blog, 'site' => $site, 'home' => $home];
}

/**
 * Somebody who is not an administrator, signed in, with these rights to themes and access to these websites.
 *
 * @param  list<Site>  $sites
 * @param  array<mixed>  $rights  The affixes, such as view or update
 */
function themesScreenActAs(array $sites, array $rights): User
{
    $user = User::factory()->createOne();
    $user->assignedSiteIds = collect($sites)->map(fn (Site $site): mixed => $site->getKey());
    foreach (array_filter($rights, is_string(...)) as $right) {
        $user->givePermissionTo(Permission::findOrCreate(ResourceEnum::Theme->permission($right), 'web'));
    }

    test()->actingAs($user);

    return $user;
}

/** The part everybody sees, without the developer tools below it. */
function themesScreenOwnerPart(Testable $page): string
{
    return str($page->html())->after('class="capell-themes"')->before(__('capell-admin::themes_screen.developers'))->toString();
}

it('shows the theme in use on top and the others below, in words for the owner', function (): void {
    themesScreenRecords();
    themesScreenDefinition('shop', 'Shop');

    $page = Livewire::test(ManageThemes::class)->assertSuccessful();

    $page->assertSeeInOrder([
        __('capell-admin::themes_screen.in_use'),
        'Business',
        'For Business people.',
        __('capell-admin::themes_screen.change_look'),
        __('capell-admin::themes_screen.others'),
        'Blog',
        'For Blog people.',
        __('capell-admin::themes_screen.use'),
        __('capell-admin::themes_screen.preview'),
        'Shop',
        __('capell-admin::themes_screen.developers'),
    ]);

    $owner = themesScreenOwnerPart($page);
    expect($owner)
        ->toContain('/pictures/blog.webp', 'background: #1f4d3a')
        ->not->toContain('vendor/theme-')
        ->not->toContain(__('capell-admin::theme-library.sections.diagnostics'))
        ->not->toContain('capell-theme-card-record');
});

it('asks for the home page in the theme in use, for this person and without the bar', function (): void {
    ['business' => $business, 'site' => $site, 'home' => $home] = themesScreenRecords();

    $address = Livewire::test(ManageThemes::class)->instance()->getThemesScreen()->homePictureUrl;

    expect($address)->toContain(
        sprintf('/theme-preview/%s/%s/%s?', $business->getKey(), $site->getKey(), $home->getKey()),
        CreateThemePreviewUrlAction::PICTURE . '=1',
        CreateThemePreviewUrlAction::VIEWER . '=' . auth()->id(),
        'signature=',
    );
});

it('opens without a picture of the home page when the site has none', function (): void {
    themesScreenDefinition('business', 'Business');
    $theme = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    Site::factory()->theme($theme)->default()->create();

    $page = Livewire::test(ManageThemes::class)->assertSuccessful()->assertDontSeeHtml('<iframe');

    expect($page->instance()->getThemesScreen()->homePictureUrl)->toBeNull();
});

it('leaves out themes that cannot be used', function (): void {
    themesScreenRecords();
    themesScreenDefinition('resting', 'Resting');
    Theme::factory()->createOne(['key' => 'resting', 'name' => 'Resting', 'status' => false]);
    Theme::factory()->createOne(['key' => 'broken', 'name' => 'Broken']);

    $names = collect(Livewire::test(ManageThemes::class)->instance()->getThemesScreen()->others)->pluck('title');

    expect($names->all())->toBe(['Blog']);
});

it('asks before it switches, and then switches the only site there is', function (): void {
    ['blog' => $blog, 'site' => $site] = themesScreenRecords();

    $page = Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->assertMountedActionModalSee([
            __('capell-admin::themes_screen.switch_heading', ['theme' => 'Blog']),
            __('capell-admin::themes_screen.switch_body'),
            __('capell-admin::themes_screen.switch_now'),
            __('capell-admin::themes_screen.preview_first'),
        ])
        ->assertMountedActionModalDontSee(__('capell-admin::themes_screen.switch_sites'));

    expect($site->refresh()->theme_id)->not->toBe($blog->getKey());

    $page->callMountedAction()->assertHasNoFormErrors()->assertNotified();

    expect($site->refresh()->theme_id)->toBe($blog->getKey())
        ->and($page->instance()->getThemesScreen()->current?->title)->toBe('Blog')
        ->and(collect($page->instance()->getThemesScreen()->others)->pluck('title')->all())->toBe(['Business']);
});

it('draws its questions outside the closed developer section, where they can be seen', function (): void {
    ['blog' => $blog] = themesScreenRecords();

    $html = Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->html();

    expect(substr_count((string) $html, 'wire:partial="action-modals"'))->toBe(1)
        ->and($html)->toContain('themes-for-developers')
        ->and(str($html)->before('themes-for-developers')->toString())->toContain('wire:partial="action-modals"');
});

it('says in one sentence whom a theme is for', function (string $description, string $summary): void {
    $card = ThemeLibraryCardData::forAvailableDefinition(
        themesScreenDefinition('shop', 'Shop', description: $description),
        new ThemeDiagnosticsData(themeKey: 'shop', installed: false, hasDefinition: true, extendsResolved: true, hasPresets: true, hasPreviewImage: false),
    );

    expect($card->summary())->toBe($summary);
})->with([
    'one sentence' => ['For shops.', 'For shops.'],
    'the first of several' => ['For shops with stock. It has a basket.', 'For shops with stock.'],
    'an abbreviation' => ['For shops, e.g. bakeries, with stock. It has a basket.', 'For shops, e.g. bakeries, with stock.'],
    'no full stop' => ['For shops', 'For shops'],
    'nothing' => ['', ''],
]);

it('asks which website when there are several', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = themesScreenRecords();
    $second = Site::factory()->theme($business)->create(['name' => 'Second']);

    $page = Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->assertMountedActionModalSee(__('capell-admin::themes_screen.switch_sites'))
        ->callMountedAction()
        ->assertHasFormErrors(['site_ids']);

    $page->fillForm(['site_ids' => [$second->getKey()]])->callMountedAction()->assertHasNoFormErrors();

    expect($second->refresh()->theme_id)->toBe($blog->getKey())
        ->and($site->refresh()->theme_id)->toBe($business->getKey())
        ->and($page->instance()->getThemesScreen()->siteId)->toBe($second->getKey());
});

it('names the website when it switches one of several without asking', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = themesScreenRecords();
    $second = Site::factory()->theme($business)->create(['name' => 'Second']);
    themesScreenActAs([$site, $second], ['view_any', 'view', 'update']);
    Gate::before(fn (mixed $user, string $ability, array $arguments = []): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Site
        ? $arguments[0]->is($second)
        : null);

    Livewire::test(ManageThemes::class)
        ->set('shownSiteId', $site->getKey())
        ->mountAction('useTheme', ['theme' => $blog->getKey(), 'site' => $site->getKey()])
        ->assertMountedActionModalSee(__('capell-admin::themes_screen.switch_heading_site', ['site' => 'Second', 'theme' => 'Blog']))
        ->assertMountedActionModalDontSee(__('capell-admin::themes_screen.switch_sites'))
        ->callMountedAction();

    expect($second->refresh()->theme_id)->toBe($blog->getKey())
        ->and($site->refresh()->theme_id)->toBe($business->getKey());
});

it('starts the question with the website the screen shows', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = themesScreenRecords();
    $second = Site::factory()->theme($business)->create(['name' => 'Second']);

    $page = Livewire::test(ManageThemes::class)->set('shownSiteId', $second->getKey());

    expect(html_entity_decode(themesScreenOwnerPart($page), ENT_QUOTES))
        ->toContain("mountAction('useTheme', " . Js::from(['theme' => $blog->getKey(), 'site' => $second->getKey()]));

    $page->mountAction('useTheme', ['theme' => $blog->getKey(), 'site' => $second->getKey()])
        ->assertMountedActionModalSee(__('capell-admin::themes_screen.switch_sites'))
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($second->refresh()->theme_id)->toBe($blog->getKey())
        ->and($site->refresh()->theme_id)->toBe($business->getKey());
});

it('brings a deleted theme back with its colours', function (bool $wasSwitchedOff): void {
    ['blog' => $blog, 'site' => $site] = themesScreenRecords();
    $blog->update(['status' => ! $wasSwitchedOff, 'default' => true, 'meta' => ['colors' => ['primary' => '12, 34, 56']]]);
    $blog->delete();

    Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => 'blog'])
        ->callMountedAction();

    $theme = Theme::query()->where('key', 'blog')->sole();
    expect($theme->getKey())->toBe($blog->getKey())
        ->and($theme->colors['primary'] ?? null)->toBe('12, 34, 56')
        ->and($theme->status)->toBeTrue()
        ->and(Theme::query()->default()->pluck('key')->all())->toBe(['business'])
        ->and($site->refresh()->theme_id)->toBe($blog->getKey());
})->with(['as it was' => false, 'switched off before it was deleted' => true]);

it('leaves a deleted theme where it is for somebody who may not bring one back', function (): void {
    ['blog' => $blog, 'site' => $site] = themesScreenRecords();
    $blog->delete();
    themesScreenActAs([$site], ['view_any', 'view', 'create', 'update']);
    Gate::before(fn (mixed $user, string $ability, array $arguments = []): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Site ? true : null);

    Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => 'blog'])
        ->callMountedAction();

    expect($blog->refresh()->trashed())->toBeTrue()
        ->and($site->refresh()->theme?->key)->toBe('blog');
});

it('sets a theme up when it is used for the first time', function (): void {
    ['site' => $site] = themesScreenRecords();
    themesScreenDefinition('shop', 'Shop');

    Livewire::test(ManageThemes::class)->callAction('useTheme', arguments: ['theme' => 'shop'])->assertHasNoFormErrors();

    expect($site->refresh()->theme?->key)->toBe('shop');
});

it('previews first without switching', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site, 'home' => $home] = themesScreenRecords();
    $preview = sprintf('/theme-preview/%s/%s/%s?', $blog->getKey(), $site->getKey(), $home->getKey());

    $fromDialog = Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->call('callMountedAction', ['preview' => true]);
    $fromCard = Livewire::test(ManageThemes::class)->call('previewTheme', $blog->getKey());

    expect($fromDialog->effects['redirect'] ?? '')->toContain($preview)
        ->and($fromCard->effects['redirect'] ?? '')->toContain($preview)->not->toContain(CreateThemePreviewUrlAction::PICTURE . '=')
        ->and($site->refresh()->theme_id)->toBe($business->getKey());
});

it('opens the question from a link, which changes nothing by itself', function (): void {
    ['business' => $business, 'blog' => $blog] = themesScreenRecords();
    $second = Site::factory()->theme($business)->create();

    Livewire::withQueryParams([
        'site' => (string) $second->getKey(),
        'action' => 'useTheme',
        'actionArguments' => ['theme' => (string) $blog->getKey(), 'site' => (string) $second->getKey()],
    ])
        ->test(ManageThemes::class)
        ->assertSet('shownSiteId', $second->getKey())
        ->call('mountAction', 'useTheme', ['theme' => (string) $blog->getKey(), 'site' => (string) $second->getKey()])
        ->assertSchemaStateSet(['site_ids' => [$second->getKey()]]);

    expect(Site::query()->pluck('theme_id')->unique()->all())->toBe([$business->getKey()]);
});

it('is there only for people who may change themes', function (array $rights, bool $mayOpen): void {
    ['site' => $site] = themesScreenRecords();
    themesScreenActAs([$site], $rights);

    expect(ThemeResource::canAccess())->toBe($mayOpen);
    $page = Livewire::test(ManageThemes::class);
    $mayOpen ? $page->assertSuccessful() : $page->assertForbidden();
})->with([
    'looking only' => [['view_any', 'view'], false],
    'changing' => [['view_any', 'view', 'update'], true],
]);

it('offers no switch to somebody who may not change the site', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = themesScreenRecords();
    themesScreenActAs([$site], ['view_any', 'view', 'update']);

    $page = Livewire::test(ManageThemes::class);
    expect(themesScreenOwnerPart($page))->toContain('Blog')->not->toContain(__('capell-admin::themes_screen.use'));

    $page->callAction('useTheme', arguments: ['theme' => $blog->getKey()]);

    expect($site->refresh()->theme_id)->toBe($business->getKey());
});

it('has the same texts in English and German', function (): void {
    $texts = static fn (string $locale): array => require dirname(__DIR__, 6) . '/resources/lang/' . $locale . '/themes_screen.php';
    $placeholders = static fn (string $text): array => str($text)->matchAll('/:[a-z]+/')->sort()->values()->all();

    expect(array_keys($texts('de')))->toBe(array_keys($texts('en')))
        ->and(array_map($placeholders, $texts('de')))->toBe(array_map($placeholders, $texts('en')));
});

/** A package that knows two things about a change of theme: one before it, and one that stays. */
function themesScreenNotes(): object
{
    $provider = new class implements ThemeChangeNoteProvider
    {
        /** @var list<array{string, list<int>}> */
        public array $asked = [];

        /** @return list<ThemeChangeNoteData> */
        #[Override]
        public function themeChangeNotes(string $themeKey, array $siteIds): array
        {
            $this->asked[] = [$themeKey, $siteIds];

            return [
                new ThemeChangeNoteData('Two sections will look simpler', ['Prices, on 3 pages', '<b>Team</b>, on 1 page']),
                new ThemeChangeNoteData('One page keeps its own theme', ['Winter sale'], remains: true),
            ];
        }
    };
    app()->instance('test.theme-change-notes', $provider);
    app()->tag(['test.theme-change-notes'], ThemeChangeNoteProvider::TAG);

    return $provider;
}

it('says before the switch what it does to the pages, and afterwards what stays that way', function (): void {
    ['blog' => $blog, 'site' => $site] = themesScreenRecords();
    $provider = themesScreenNotes();

    $page = Livewire::test(ManageThemes::class);
    expect(themesScreenOwnerPart($page))->toContain('One page keeps its own theme', 'Winter sale')->not->toContain('look simpler');

    $page->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->assertMountedActionModalSee(['Two sections will look simpler', 'Prices, on 3 pages', 'One page keeps its own theme', 'Winter sale'])
        ->assertMountedActionModalSeeHtml('&lt;b&gt;Team&lt;/b&gt;, on 1 page')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($provider->asked)->toContain(['business', [$site->getKey()]], ['blog', [$site->getKey()]])
        ->and($page->instance()->getThemesScreen()->notes)->toHaveCount(1);
});

it('asks a package only about the websites that were chosen and that the person may change', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = themesScreenRecords();
    [$second, $third] = [Site::factory()->theme($business)->createOne(['name' => 'Second']), Site::factory()->theme($business)->createOne(['name' => 'Third'])];
    themesScreenActAs([$site, $second, $third], ['view_any', 'view', 'update']);
    Gate::before(fn (mixed $user, string $ability, array $arguments = []): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Site
        ? ! $arguments[0]->is($third)
        : null);
    $provider = themesScreenNotes();
    $askedAboutBlog = static fn (): array => array_values(array_unique(array_column(array_filter($provider->asked, static fn (array $asked): bool => $asked[0] === 'blog'), 1), SORT_REGULAR));

    $page = Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->assertMountedActionModalDontSee('Two sections will look simpler');
    expect($askedAboutBlog())->toBe([]);

    $page->fillForm(['site_ids' => [$second->getKey(), $third->getKey()]])
        ->assertMountedActionModalSee('Two sections will look simpler');
    expect($askedAboutBlog())->toBe([[$second->getKey()]]);
});

it('still switches when a package cannot say what changes', function (): void {
    ['blog' => $blog, 'site' => $site] = themesScreenRecords();
    app()->bind('test.broken-notes', fn (): ThemeChangeNoteProvider => new class implements ThemeChangeNoteProvider
    {
        #[Override]
        public function themeChangeNotes(string $themeKey, array $siteIds): array
        {
            throw new RuntimeException('No notes today.');
        }
    });
    app()->tag(['test.broken-notes'], ThemeChangeNoteProvider::TAG);

    Livewire::test(ManageThemes::class)
        ->mountAction('useTheme', ['theme' => $blog->getKey()])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($site->refresh()->theme_id)->toBe($blog->getKey());
});
