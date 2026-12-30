<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Filament\Actions\Page\ReplicateSiteAction;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Support\Schemas\AbstractSiteSchemaExtender;
use Capell\Admin\Tests\Feature\Filament\Resources\Site\Pages\Fixtures\ApiTranslatorContract;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;

use Tanmuhittin\LaravelGoogleTranslate\Translators\ApiTranslate;

uses(CreatesAdminUser::class)
    ->group('site');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('can retrieve data', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => $site->name,
            'language_id' => $site->language_id,
        ]);
});

it('shows the tab an extension adds, and saves it with the rest', function (): void {
    app()->bind('tests.site-tab', fn (): AbstractSiteSchemaExtender => new class extends AbstractSiteSchemaExtender
    {
        #[Override]
        public function extendTabs(Schema $schema, array $tabs): array
        {
            return [...$tabs, Tab::make('Opening times')->statePath('meta')->schema([TextInput::make('opening')])];
        }
    });
    app()->tag('tests.site-tab', SiteSchemaExtender::TAG);

    $site = Site::factory()->createOne(['meta' => ['phone' => '123']]);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSee('Opening times')
        ->fillForm(['meta.opening' => 'Nine to five'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh()->meta)->toMatchArray(['opening' => 'Nine to five', 'phone' => '123']);
});

it('leaves the values of a tab that has a place of its own to its extension, and saves the site', function (): void {
    app()->bind('tests.site-tab', fn (): AbstractSiteSchemaExtender => new class extends AbstractSiteSchemaExtender
    {
        #[Override]
        public function extendTabs(Schema $schema, array $tabs): array
        {
            return [...$tabs, Tab::make('Opening times')->statePath('opening_times')->schema([TextInput::make('monday')])];
        }
    });
    app()->tag('tests.site-tab', SiteSchemaExtender::TAG);

    $site = Site::factory()->createOne();
    Model::preventSilentlyDiscardingAttributes();

    try {
        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->fillForm(['name' => 'Saved all the same', 'opening_times.monday' => 'Nine to five'])
            ->call('save')
            ->assertHasNoFormErrors();
    } finally {
        Model::preventSilentlyDiscardingAttributes(false);
    }

    expect($site->refresh()->name)->toBe('Saved all the same');
});

it('can save', function (): void {
    $site = Site::factory()->disabled()->hasSiteDomains()->create();
    $contactPage = Page::factory()->site($site)->create();
    $newData = Site::factory()->make();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $newData->name,
            'language_id' => $newData->language_id,
            'meta.contact_page_id' => $contactPage->id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh())
        ->name->toBe($newData->name)
        ->language_id->toBe($newData->language_id)
        ->meta->contact_page_id->toBe($contactPage->id);
});

it('shows the built-in social fields unless an installed package declares the site-social-fields role', function (bool $packageInstalled, bool $fieldsVisible): void {
    if ($packageInstalled) {
        registerRolePackage('vendor/site-socials', PackageRole::SiteSocialFields);
    }

    $site = Site::factory()
        ->language(Language::factory()->english()->create())
        ->theme(Theme::factory()->createOne())
        ->create();

    $component = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertSuccessful();

    foreach (['meta.social_links', 'meta.twitter'] as $field) {
        $fieldsVisible
            ? $component->assertFormFieldIsVisible($field)
            : $component->assertFormFieldIsHidden($field);
    }
})->with([
    'no package declares the role' => [false, true],
    'a package declares the role' => [true, false],
]);

it('asks for a brand colour only where a site has one, because themes paint with their own', function (): void {
    $site = Site::factory()->disabled()->hasSiteDomains()->create();
    $siteWithColour = Site::factory()->disabled()->hasSiteDomains()->create(['meta' => ['brand_color' => '#123456']]);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertFormFieldIsHidden('meta.brand_color');

    Livewire::test(EditSite::class, ['record' => $siteWithColour->getRouteKey()])
        ->assertFormFieldIsVisible('meta.brand_color')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($siteWithColour->refresh()->getMeta('brand_color'))->toBe('#123456');
});

it('adds an empty social link, and one of a kind of its own, without an error', function (): void {
    $site = Site::factory()
        ->language(Language::factory()->english()->create())
        ->theme(Theme::factory()->createOne())
        ->create(['meta' => ['social_links' => [['type' => 'forum', 'url' => 'https://forum.example.test']]]]);

    $component = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSee('forum')
        ->callAction(TestAction::make('add')->schemaComponent('meta.social_links'))
        ->assertHasNoErrors();

    $items = $component->get('data.meta.social_links');
    $added = array_key_last($items);

    expect($items)->toHaveCount(2)
        ->and($items[$added]['type'])->toBeNull();

    $component->set('data.meta.social_links.' . $added . '.type', 'custom')->assertOk()
        ->set('data.meta.social_links.' . $added . '.type', 'youtube')->assertOk()
        ->assertSet('data.meta.social_links.' . $added . '.url', config('capell-admin.social_types.youtube.url'));
});

it('does not treat a package called socials as owning the social fields', function (): void {
    CapellCore::registerPackage('capell-app/socials');
    CapellCore::forcePackageInstalled('capell-app/socials');

    $site = Site::factory()
        ->language(Language::factory()->english()->create())
        ->theme(Theme::factory()->createOne())
        ->create();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertFormFieldIsVisible('meta.social_links')
        ->assertFormFieldIsVisible('meta.twitter');
});

it('can edit database-backed site fields from the admin form', function (): void {
    // The default social icons use the `fab` set, which this suite never registers: saving must not depend on it.
    $language = Language::factory()->english()->create();
    $newLanguage = Language::factory()->german()->create();
    $theme = Theme::factory()->createOne();
    $newTheme = Theme::factory()->createOne();
    $relatedSite = Site::factory()->createOne();

    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations([$language, $newLanguage])
        ->create([
            'name' => 'Example Site',
            'meta' => [
                'business_name' => 'Example Site Ltd',
                'email' => 'hello@example.com',
                'phone' => '0123456789',
                'social_links' => [
                    [
                        'type' => 'facebook',
                        'url' => 'https://facebook.com',
                        'icon' => config('capell-admin.social_types.facebook.icon'),
                    ],
                ],
                'related' => [],
            ],
            'admin' => [
                'require_translations' => [$language->code],
            ],
            'order' => 3,
            'default' => true,
            'status' => true,
        ]);

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet(function (array $state) use ($language, $theme): array {
            expect($state['name'])->toBe('Example Site')
                ->and((int) $state['theme_id'])->toBe($theme->getKey())
                ->and((int) $state['language_id'])->toBe($language->getKey())
                ->and($state['meta']['business_name'])->toBe('Example Site Ltd')
                ->and($state['meta']['email'])->toBe('hello@example.com')
                ->and($state['meta']['phone'])->toBe('0123456789')
                ->and(collect($state['meta']['social_links'])->first()['type'])->toBe('facebook')
                ->and($state['admin']['require_translations'])->toBe([$language->code])
                ->and($state['order'])->toBe(3.0)
                ->and((bool) $state['default'])->toBeTrue()
                ->and((bool) $state['status'])->toBeTrue();

            return [];
        })
        ->fillForm([
            'name' => 'Example Site Edited',
            'theme_id' => $newTheme->getKey(),
            'language_id' => $newLanguage->getKey(),
            'meta' => [
                'business_name' => 'Example Site Studio',
                'email' => 'studio@example.com',
                'phone' => '02000000000',
                'social_links' => [
                    [
                        'type' => 'instagram',
                        'url' => 'https://instagram.com/capell',
                        'icon' => config('capell-admin.social_types.instagram.icon'),
                        'title' => 'Instagram',
                    ],
                ],
                'related' => [$relatedSite->getKey()],
            ],
            'admin' => [
                'require_translations' => [],
            ],
            'order' => 8,
            'default' => false,
            'status' => '0',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh())
        ->name->toBe('Example Site Edited')
        ->theme_id->toBe($newTheme->getKey())
        ->language_id->toBe($newLanguage->getKey())
        ->order->toBe(8)
        // The default moves to another site; it is not switched off here.
        ->default->toBeTrue()
        ->status->toBeFalse()
        ->meta->toMatchArray([
            'business_name' => 'Example Site Studio',
            'email' => 'studio@example.com',
            'phone' => '02000000000',
            'social_links' => [
                [
                    'type' => 'instagram',
                    'url' => 'https://instagram.com/capell',
                    'icon' => config('capell-admin.social_types.instagram.icon'),
                    'title' => 'Instagram',
                ],
            ],
            'related' => [$relatedSite->getKey()],
        ])
        ->admin->toMatchArray([
            'require_translations' => [],
        ]);
});

it('can save with the default language marked as a required translation', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()
        ->language($language)
        ->withTranslations($language)
        ->create([
            'admin' => [
                'require_translations' => [$language->code],
            ],
        ]);

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh()->admin)
        ->toHaveKey('require_translations', [$language->code]);
});

it('keeps the logo in the emails of a site that never chose, when something else is saved', function (?bool $chosen, bool $isShown): void {
    // Bug caught: a missing choice counts as on, but the form showed it as off and saved that.
    $site = Site::factory()->withTranslations()->create(['meta' => $chosen === null ? ['phone' => '0123'] : ['mail' => ['use_site_logo' => $chosen]]]);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->call('save')->assertHasNoFormErrors();

    expect(data_get($site->refresh()->meta, 'mail.use_site_logo', true))->toBe($isShown);
})->with(['never chosen' => [null, true], 'off' => [false, false], 'on' => [true, true]]);

it('validates edit site', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => '',
            'language_id' => '',
        ])
        ->call('save')
        ->assertHasFormErrors([
            'name' => 'required',
            'language_id' => 'required',
        ]);
});

it('can replicate site', function (): void {
    $site = Site::factory()->withTranslations()->create();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->mountAction(ReplicateSiteAction::class)
        ->assertSchemaStateSet([
            'name' => $site->name . ' (' . __('capell-admin::generic.copy') . ')',
            'language_id' => $site->language->getKey(),
        ])
        ->goToNextWizardStep()
        ->fillForm([
            'site_domains' => $site->siteDomains->map(
                fn (SiteDomain $domain, int $index): array => [
                    'url' => $domain->scheme . '://' . $domain->domain . $domain->path . '/replicated',
                    'language_id' => $domain->language_id,
                    'default' => $domain->default,
                ],
            )
                ->all(),
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    assertDatabaseHas(
        Site::class,
        [
            'name' => $site->name . ' (' . __('capell-admin::generic.copy') . ')',
        ],
    );
});

it('can delete', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction(DeleteAction::class)
        ->assertHasNoFormErrors();

    assertSoftDeleted($site, ['id' => $site]);
});

it('delete modal warns about affected pages', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    Page::factory()->site($site)->layout($layout)->withTranslations()->create();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->mountAction(DeleteAction::class)
        ->assertMountedActionModalSee('1 page');
});

it('delete action cascades through site-owned records', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $pageUrl = PageUrl::factory()
        ->site($site)
        ->page($page)
        ->state(['language_id' => $site->language_id])
        ->create();

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction(DeleteAction::class)
        ->assertHasNoFormErrors();

    assertSoftDeleted($site);
    assertSoftDeleted($layout);
    assertSoftDeleted($page);
    assertSoftDeleted($pageUrl);
});

it('can translate translations', function (): void {
    $fakeTranslator = new ApiTranslatorContract;
    app()->bind(ApiTranslate::class, fn (): ApiTranslate => new ApiTranslate($fakeTranslator, 1000, 0));

    // The auto-translate action stays disabled until a translation API key is
    // configured. Binding a translator is standing in for exactly that
    // configured state, so declare the key too.
    config()->set('laravel_google_translate.google_translate_api_key', 'test-key');

    $languages = [
        Language::factory()->english()->create(),
        Language::factory()->german()->create(),
    ];
    $site = Site::factory()
        ->has(
            Translation::factory()
                ->forEachSequence(
                    ['language_id' => $languages[0]->getKey(), 'title' => 'Test Title'],
                    ['language_id' => $languages[1]->getKey(), 'title' => ''],
                ),
        )
        ->create();
    $translations = $site->translations->values();
    $englishStatePath = 'translations.record-' . $translations->get(0)?->getKey() . '.title';
    $germanStatePath = 'translations.record-' . $translations->get(1)?->getKey() . '.title';

    Livewire::test(EditSite::class, [
        'record' => $site->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaComponentStateSet($englishStatePath, 'Test Title')
        ->assertSchemaComponentStateSet($germanStatePath, '')
        ->callAction(TestAction::make('translate')->schemaComponent('translations', schema: 'form'))
        ->assertHasNoFormErrors()
        ->assertSchemaComponentStateSet($englishStatePath, 'Test Title')
        ->assertSchemaComponentStateSet($germanStatePath, 'FAKE_TRANSLATION')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh())
        ->translations->get(0)->title->toBe('Test Title')
        ->translations->get(1)->title->toBe('FAKE_TRANSLATION');
});

it('keeps each site favicon when two sites upload files with the same name', function (): void {
    Storage::fake('public');
    $sites = Site::factory()->count(2)->hasSiteDomains()->create();

    foreach ($sites as $site) {
        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->fillForm(['meta.favicon' => UploadedFile::fake()->image('favicon.png', 32, 32)])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    $stored = $sites->map(fn (Site $site): mixed => data_get($site->refresh()->meta, 'favicon'))->all();

    expect($stored[0])->toBeString()->not->toBe($stored[1])
        ->and(Storage::disk('public')->exists((string) $stored[0]))->toBeTrue()
        ->and(Storage::disk('public')->exists((string) $stored[1]))->toBeTrue();
});
