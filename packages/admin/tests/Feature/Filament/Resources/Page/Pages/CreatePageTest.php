<?php

declare(strict_types=1);

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Filament\Actions\Page\CreatePageAction;
use Capell\Admin\Filament\Components\Forms\Page\ParentSelect;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Admin\Tests\Support\SentNotifications;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

use Spatie\Permission\Models\Permission;

require_once dirname(__DIR__, 8) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('renders guided setup and publish sections on the create page form', function (): void {
    Language::factory()->createOne();
    // Two sites, so the site choice and its guidance are shown.
    Site::factory()->count(2)->withTranslations()->create();
    Blueprint::factory()->page()->default()->createOne();

    $form = Livewire::test(CreatePage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.page_setup'))
        ->assertSee(__('capell-admin::generic.page_setup_description'))
        ->assertSee(__('capell-admin::generic.page_site_info'))
        ->assertSee(__('capell-admin::generic.parent_page_info'))
        ->assertSee(__('capell-admin::form.publish_setup'))
        ->assertSee(__('capell-admin::generic.publish_setup_description'))
        ->assertSee(__('capell-admin::generic.page_layout_select_info'))
        ->assertSee('Save draft');

    $document = domXPath($form->html());
    $label = domElement($document, '//label[@for="form.visible_from"]');
    expect(trim(domText($label)))->toBe(__('capell-admin::publish_panel.published_label'));

    expect(strip_tags($form->html()))->toContain(e(__('capell-admin::generic.visible_from_create_info')));
});

it('can search parent results', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $parent = Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Opening hours']);
    $other = Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Contact']);

    $livewire = Livewire::test(CreatePage::class);
    $instance = $livewire->instance();
    assert($instance instanceof CreatePage);
    $schemaName = expectPresent($instance->getDefaultTestingSchemaName());
    $configurator = expectPresent($instance->getSchema($schemaName));
    $component = expectPresent($configurator->getComponent('parent_id'));
    assert($component instanceof ParentSelect);

    expect($component->getSearchResults('Opening'))->toHaveKey($parent->getKey())
        ->not->toHaveKey($other->getKey());
});

test(
    'can create new page',
    /** @param class-string<ConfiguratorInterface> $configurator */
    function (string $configurator): void {
        $language = Language::factory()->createOne();
        $site = Site::factory()->recycle($language)->withTranslations()->create();
        $type = Blueprint::factory()->page()->admin('configurator', $configurator::getKey())->create();
        Layout::factory()->site($site)->createOne();
        $name = 'New page';

        Livewire::test(CreatePage::class)
            ->assertSuccessful()
            ->set('data.translations', [])
            ->fillForm([
                'name' => $name,
                'blueprint_id' => $type->id,
                'translations' => [
                    (string) Str::uuid() => [
                        'language_id' => $language->id,
                        'title' => $name,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        assertDatabaseHas(Page::class, [
            'name' => $name,
            'site_id' => $site->id,
        ]);

        assertDatabaseHas(Translation::class, [
            'title' => $name,
            'language_id' => $language->id,
        ]);
    },
)->with([
    [DefaultPageConfigurator::class],
    [LandingPageConfigurator::class],
    [ResultsPageConfigurator::class],
]);

// Regression guard for CreatePage::hasDatabaseTransactions(): Filament opens its
// transaction in CreateRecord::create() and calls afterCreate() inside it, so the whole
// SavePageAuthoringAction/PageSaved listener chain is atomic with the pages row. Nothing
// else asserts that, so dropping the override would otherwise leave the suite green.
it('rolls back the page when the filament create page fails saving authoring data', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $type = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->create();
    Layout::factory()->site($site)->createOne();
    $name = 'New page';

    Event::listen('eloquent.creating: ' . Translation::class, function (): void {
        throw new RuntimeException('Translation creation failed.');
    });

    expect(function () use ($language, $type, $name): void {
        Livewire::test(CreatePage::class)
            ->assertSuccessful()
            ->set('data.translations', [])
            ->fillForm([
                'name' => $name,
                'blueprint_id' => $type->id,
                'translations' => [
                    (string) Str::uuid() => [
                        'language_id' => $language->id,
                        'title' => $name,
                    ],
                ],
            ])
            ->call('create');
    })->toThrow(RuntimeException::class, 'Translation creation failed.');

    assertDatabaseMissing(Page::class, ['name' => $name]);
});

it('prevents creating a page if parent missing languages', function (): void {
    $languages = Language::factory()->count(2)->create();
    $language1 = $languages->first();
    $language2 = $languages->get(1);
    $site = Site::factory()->language($language1)->withTranslations($languages)->create();

    $parent = Page::factory()->site($site)->withTranslations($language1)->create();

    $name = 'New page';

    assertDatabaseCount(Language::class, 2);

    Livewire::test(CreatePage::class)
        ->assertSuccessful()
        ->set('data.translations', [])
        ->fillForm([
            'name' => $name,
            'site_id' => $site->id,
            'parent_id' => $parent->id,
            'translations' => [
                (string) Str::uuid() => ['language_id' => $language1->id, 'title' => $name, 'meta' => ['slug' => 'new-page']],
                (string) Str::uuid() => ['language_id' => $language2->id, 'title' => $name, 'meta' => ['slug' => 'new-page']],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['parent_id'])
        ->assertSee(__('capell-admin::parent_languages.missing', ['languages' => $language2->name]));

    assertDatabaseMissing(Page::class, [
        'name' => $name,
        'parent_id' => $parent->id,
    ]);
});

describe('from edit page', function (): void {
    test(
        'can create new page',
        /** @param class-string<ConfiguratorInterface> $configurator */
        function (string $configurator): void {
            $page = Page::factory()->withTranslations()->create();
            $type = Blueprint::factory()->page()->admin('configurator', $configurator::getKey())->create();
            $language = $page->site->language;
            $originalTranslation = $page->translations()->where('language_id', $language->id)->firstOrFail();

            $name = 'New page';
            $slug = str($name)->slug()->toString();

            Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
                ->assertSuccessful()
                ->mountAction(TestAction::make(CreatePageAction::class))
                ->set('mountedActions.0.data.translations', [])
                ->fillForm([
                    'blueprint_id' => $type->id,
                    'name' => $name,
                    'parent_id' => null,
                    'translations' => [
                        (string) Str::uuid() => [
                            'language_id' => $language->id,
                            'title' => $name,
                            'meta' => [
                                'slug' => $slug,
                            ],
                        ],
                    ],
                ])
                ->set('mountedActions.0.data.hide_system_pages', false)
                ->assertSchemaStateSet([
                    'name' => $name,
                    'blueprint_id' => $type->id,
                    'system_pages' => false,
                    'site_id' => $page->site_id,
                ])
                ->callMountedAction()
                ->assertHasNoFormErrors();

            assertDatabaseHas(Page::class, [
                'id' => $page->id,
                'name' => $page->name,
            ]);

            assertDatabaseHas(Translation::class, [
                'id' => $originalTranslation->id,
                'translatable_id' => $page->getKey(),
                'translatable_type' => $page->getMorphClass(),
                'title' => $originalTranslation->title,
                'language_id' => $language->id,
            ]);

            assertDatabaseHas(Page::class, [
                'name' => $name,
                'blueprint_id' => $type->id,
                'site_id' => $page->site_id,
            ]);

            assertDatabaseHas(Translation::class, [
                'title' => $name,
                'language_id' => $language->id,
            ]);

            assertDatabaseHas(PageUrl::class, [
                'url' => '/' . $slug,
            ]);
        },
    )->with([
        [DefaultPageConfigurator::class],
        [LandingPageConfigurator::class],
        [ResultsPageConfigurator::class],
    ]);

    // Regression guard for CreatePageAction::setUp()'s ->databaseTransaction().
    it('rolls back the page when the modal create action fails saving authoring data', function (): void {
        $page = Page::factory()->withTranslations()->create();
        $type = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->create();
        $language = $page->site->language;

        $name = 'New page';
        $slug = str($name)->slug()->toString();

        Event::listen('eloquent.creating: ' . Translation::class, function (): void {
            throw new RuntimeException('Translation creation failed.');
        });

        expect(function () use ($page, $type, $language, $name, $slug): void {
            Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
                ->assertSuccessful()
                ->mountAction(TestAction::make(CreatePageAction::class))
                ->set('mountedActions.0.data.translations', [])
                ->fillForm([
                    'blueprint_id' => $type->id,
                    'name' => $name,
                    'parent_id' => null,
                    'translations' => [
                        (string) Str::uuid() => [
                            'language_id' => $language->id,
                            'title' => $name,
                            'meta' => ['slug' => $slug],
                        ],
                    ],
                ])
                ->callMountedAction();
        })->toThrow(RuntimeException::class, 'Translation creation failed.');

        assertDatabaseMissing(Page::class, ['name' => $name]);
    });

    it('required fields are required', function (): void {
        $page = Page::factory()->createOne();

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->assertSuccessful()
            ->callAction(CreatePageAction::class, [
                'name' => '',
                'layout_id' => '',
            ])
            ->assertHasFormErrors([
                'name' => 'required',
                'layout_id' => 'required',
            ]);
    });
});

describe('from the editor create action', function (): void {
    it('creates a sub-page of the page being edited', function (PageTypeEnum $typeEum): void {
        Blueprint::factory()->page()->default()->create();
        $type = $typeEum->createPageType();

        $language = Language::factory()->createOne();
        $site = Site::factory()->recycle($language)->hasSiteDomains()->create();

        $layoutEnum = $typeEum->defaultLayoutEnum();
        $layout = resolve(LayoutCreator::class)->create($layoutEnum);

        $name = 'New page';

        // A sub-page needs its parent translated into every language it is created in.
        $editedPage = Page::factory()->site($site)->withTranslations()->createOne();

        Livewire::test(EditPage::class, ['record' => $editedPage->getRouteKey()])
            ->assertSuccessful()
            ->mountAction(TestAction::make(CreatePageAction::class))
            ->set('mountedActions.0.data.translations', [])
            ->fillForm([
                'site_id' => $site->id,
                'blueprint_id' => $type->id,
                'name' => $name,
                'layout_id' => $layout->id,
            ])
            ->set('mountedActions.0.data.hide_system_pages', false)
            ->set(
                'mountedActions.0.data.translations',
                $site->languages->mapWithKeys(fn (Language $language): array => [
                    (string) Str::uuid() => [
                        'language_id' => $language->getKey(),
                        'title' => $name,
                        'meta' => [
                            'slug' => str($name)->slug()->toString(),
                        ],
                    ],
                ])
                    ->toArray(),
            )
            ->assertSchemaStateSet([
                'name' => $name,
                'blueprint_id' => $type->id,
                'layout_id' => $layout->id,
                'system_pages' => false,
                'site_id' => $site->id,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        assertDatabaseHas(Page::class, [
            'name' => $name,
            'blueprint_id' => $type->id,
            'layout_id' => $layout->id,
            'site_id' => $site->id,
            // A home page always sits at the site root.
            'parent_id' => $typeEum === PageTypeEnum::Home ? null : $editedPage->id,
        ]);
    })
        ->with(PageTypeEnum::cases());

});

describe('from list page', function (): void {
    it('required fields are required', function (): void {
        Blueprint::factory()->page()->default()->create();
        Site::factory()->withTranslations()->createOne(['default' => true]);
        Layout::factory()->default()->createOne();

        Livewire::test(ListPages::class)
            ->assertSuccessful()
            ->callAction('create', ['name' => ''])
            ->assertHasFormErrors(['name' => 'required']);

        expect(Page::query()->count())->toBe(0);
    });
});

it('keeps the selected site when opening quick create', function (): void {
    Site::factory()->withTranslations()->create(['default' => true]);
    $selected = Site::factory()->withTranslations()->create(['default' => false]);
    Blueprint::factory()->page()->default()->createOne();

    session()->put('capell.current_site_id', $selected->id);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertSchemaStateSet(['site_id' => $selected->id]);
});

it('keeps the site tab when opening quick create', function (): void {
    Site::factory()->withTranslations()->create(['default' => true]);
    $selected = Site::factory()->withTranslations()->create(['default' => false]);
    Blueprint::factory()->page()->default()->createOne();

    Livewire::test(ListPages::class)
        ->set('activeTab', (string) $selected->id)
        ->mountAction('create')
        ->assertSchemaStateSet(['site_id' => $selected->id]);
});

it('validates duplicate URLs when creating from the conflicting page editor', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $translation = $page->translations()->firstOrFail();
    $slug = 'duplicate-page';
    $translation->update(['meta' => ['slug' => $slug]]);
    $uuid = (string) Str::uuid();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->fillForm([
            'name' => 'Duplicate page',
            'site_id' => $page->site_id,
            'blueprint_id' => $page->blueprint_id,
            'layout_id' => $page->layout_id,
            'parent_id' => $page->parent_id,
            'translations' => [
                $uuid => [
                    'language_id' => $translation->language_id,
                    'title' => 'Duplicate page',
                    'meta' => ['slug' => $slug],
                ],
            ],
        ])
        ->callMountedAction()
        ->assertHasFormErrors(['translations.' . $uuid . '.meta.slug' => 'unique']);

    assertDatabaseMissing(Page::class, ['name' => 'Duplicate page']);
});

it('gives a page made in the create window no earlier addresses', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->hasSiteDomains()->create();
    $page = Page::factory()->site($site)->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->fillForm(['site_id' => $site->id, 'blueprint_id' => $page->blueprint_id, 'name' => 'Opening hours', 'layout_id' => $page->layout_id])
        ->set('mountedActions.0.data.translations', $site->languages->mapWithKeys(fn (Language $language): array => [
            (string) Str::uuid() => ['language_id' => $language->getKey(), 'title' => 'Opening hours', 'meta' => ['slug' => 'opening-hours']],
        ])->toArray())
        ->set('mountedActions.0.data._previous_urls', $site->languages->mapWithKeys(fn (Language $language): array => [$language->getKey() => '/another-address'])->toArray())
        ->callMountedAction()
        ->assertHasNoFormErrors();

    assertDatabaseHas(Page::class, ['name' => 'Opening hours']);
    assertDatabaseMissing(PageUrl::class, ['url' => '/another-address']);
});

it('keeps the edited page site when opening quick create', function (): void {
    Site::factory()->withTranslations()->create(['default' => true]);
    $selected = Site::factory()->withTranslations()->create(['default' => false]);
    Blueprint::factory()->page()->default()->createOne();
    $page = Page::factory()->withTranslations()->createOne(['site_id' => $selected->id]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->assertSchemaStateSet(['site_id' => $selected->id]);
});

it('keeps the selected site when opening the full page form', function (): void {
    Site::factory()->withTranslations()->create(['default' => true]);
    $selected = Site::factory()->withTranslations()->create(['default' => false]);
    Blueprint::factory()->page()->default()->createOne();
    session()->put('capell.current_site_id', $selected->id);

    Livewire::test(CreatePage::class)
        ->assertSchemaStateSet(['site_id' => $selected->id]);
});

it('explains missing parent languages before saving without clearing child input', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $parent = Page::factory()->site($site)->withTranslations($english)->createOne();
    Blueprint::factory()->page()->default()->createOne();
    $component = Livewire::test(CreatePage::class)->fillForm([
        'site_id' => $site->id,
        'parent_id' => $parent->id,
        'name' => 'Keep my child draft',
        'translations' => [
            'english' => ['language_id' => $english->id, 'title' => 'English draft'],
            'french' => ['language_id' => $french->id, 'title' => 'French draft'],
        ],
    ]);

    $component->assertSee(__('capell-admin::parent_languages.missing', ['languages' => $french->name]))
        ->assertSee(__('capell-admin::parent_languages.open_parent'))
        ->assertSeeHtml('href="' . e(GetEditPageResourceUrlAction::run($parent)) . '"')
        ->assertFormSet(['name' => 'Keep my child draft']);

    $parent->translations()->create(['language_id' => $french->id, 'title' => 'French parent']);
    // The window asks again by itself when the person comes back to it.
    $component->assertSeeHtml('x-on:focus.window="$wire.$refresh()"')
        ->call('$refresh')
        ->assertDontSeeHtml('data-parent-language-gap')
        ->assertFormSet(['name' => 'Keep my child draft']);
});

it('names a parent page by its name alone, with its path only where two pages share the name', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $only = Page::factory()->site($site)->withTranslations(slug: 'services')->createOne(['name' => 'Services']);
    Page::factory()->site($site)->parent($only)->withTranslations(slug: 'a-child')->createOne(['name' => 'A child']);
    $first = Page::factory()->site($site)->withTranslations(slug: 'team-one')->createOne(['name' => 'Team']);
    $second = Page::factory()->site($site)->withTranslations(slug: 'team-two')->createOne(['name' => 'Team']);
    $select = Livewire::test(CreatePage::class)->fillForm(['site_id' => $site->id])->instance()->getSchema('form')?->getComponent('parent_id');
    assert($select instanceof ParentSelect);
    $words = array_map(static fn (string|array $label): string => is_string($label) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($label))) : '', $select->getOptions());

    expect($words[$only->id])->toBe('Services')
        ->and($words[$first->id])->toBe('Team ' . $first->pageUrls()->firstOrFail()->url)
        ->and($words[$second->id])->toBe('Team ' . $second->pageUrls()->firstOrFail()->url)
        ->and($select->getHintActions())->toBe([]);
});

it('opens with the languages of the site, not with every language there is', function (bool $hasOtherSite): void {
    $english = Language::factory()->english()->createOne(['default' => true]);
    $french = Language::factory()->french()->createOne(['default' => false]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['default' => true]);
    Blueprint::factory()->page()->default()->createOne();
    Layout::factory()->site($site)->createOne(['default' => true]);

    if ($hasOtherSite) {
        Site::factory()->language($french)->withTranslations($french)->createOne(['default' => false]);
    }

    $form = Livewire::test(CreatePage::class);
    $translations = $form->get('data.translations');

    expect(array_column($translations, 'language_id'))->toBe([$english->id]);

    $form->assertDontSee(__('capell-admin::generic.tab'))
        ->assertDontSee(__('capell-admin::button.use_site_languages'))
        ->fillForm(['name' => 'Opening hours'])
        ->set(sprintf('data.translations.%s.title', array_key_first($translations)), 'Opening hours')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Opening hours')->sole()->translations()->pluck('language_id')->all())->toBe([$english->id])
        ->and(Page::query()->where('name', 'Opening hours')->sole()->site_id)->toBe($site->id);
})->with(['the only site' => false, 'one of two sites' => true]);

it('opens the requested page translation rather than the default language', function (bool $creating): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $page = Page::factory()->site($site)->withTranslations([$english, $french])->createOne();

    Livewire::withQueryParams(['language_id' => $french->id, 'site_id' => $site->id])
        ->test($creating ? CreatePage::class : EditPage::class, $creating ? [] : ['record' => $page->getRouteKey()])
        ->assertFormFieldExists('translations', function ($field) use ($french): bool {
            $rows = array_values($field->getState());

            return (int) ($rows[$field->getActiveTab() - 1]['language_id'] ?? 0) === $french->id;
        });
})->with(['edit' => false, 'create' => true]);

it('carries the filtered language into the edit link and quick create', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $type = Blueprint::factory()->page()->default()->createOne();
    $page = Page::factory()->site($site)->type($type)->withTranslations([$english, $french])->createOne();

    Livewire::test(ListPages::class)
        ->set('tableFilters.filter.language_id', $french->id)
        ->assertTableActionHasUrl('edit', GetEditPageResourceUrlAction::run($page) . '?language_id=' . $french->id, $page)
        ->mountAction('create')
        ->assertSchemaStateSet(['language_id' => $french->id])
        ->assertFormFieldVisible('language_id');
});

it('rechecks parent languages even when editing an unchanged parent relationship', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $parent = Page::factory()->site($site)->withTranslations($english)->createOne();
    $child = Page::factory()->site($site)->parent($parent)->withTranslations($english)->createOne();
    $component = Livewire::test(EditPage::class, ['record' => $child->getRouteKey()]);
    $translations = $component->get('data.translations');
    $translations['new-french'] = ['language_id' => $french->id, 'title' => 'French child', 'meta' => ['slug' => 'french-child']];

    $component->set('data.translations', $translations)
        ->call('save')
        ->assertNotified(__('capell-admin::message.page_language_parent', ['name' => $french->name]));

    expect($child->translations()->where('language_id', $french->id)->exists())->toBeFalse();
});

it('keeps the final parent language warning honest when the editor cannot update the parent', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $parent = Page::factory()->site($site)->withTranslations($english)->createOne();
    $child = Page::factory()->site($site)->parent($parent)->withTranslations([$english, $french])->createOne();
    foreach (['View:Page', 'Update:Page', 'Publish:Page'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $actor = test()->createUserWithPermission(['View:Page', 'Update:Page', 'Publish:Page']);
    $actor->assignedSiteIds = collect([$site->id]);

    test()->actingAs($actor);
    Gate::before(fn (mixed $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Page && $arguments[0]->is($parent) ? false : null);

    Livewire::test(EditPage::class, ['record' => $child->getRouteKey()])->call('save');
    SentNotifications::component()
        ->assertSee(__('capell-admin::parent_languages.ask_editor'))
        ->assertDontSee(GetEditPageResourceUrlAction::run($parent));
});

it('shares site language membership across repeated row and edit URL callbacks', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $type = Blueprint::factory()->page()->default()->createOne();
    $pages = Page::factory()->count(3)->site($site)->type($type)->withTranslations([$english, $french])->create();
    test()->actingAs(ScopedAdminUser::make(collect([$site->id])));
    $component = Livewire::test(ListPages::class)->set('tableFilters.filter.language_id', $french->id);
    $table = $component->instance()->getTable();
    $edit = $table->getAction('edit');
    assert($edit instanceof Action);
    $previousRequest = request();
    try {
        app()->instance('request', Request::create('/admin'));
        // Warm the unrelated resource URL resolver before measuring membership reads, under the same request root as the callbacks.
        $urls = $pages->mapWithKeys(fn (Page $page): array => [$page->id => GetEditPageResourceUrlAction::run($page) . '?language_id=' . $french->id]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        foreach ($pages as $page) {
            $edit->record($page);
            for ($evaluation = 0; $evaluation < 5; $evaluation++) {
                expect($table->getRecordUrl($page))->toBe($urls[$page->id])
                    ->and($edit->getUrl())->toBe($urls[$page->id]);
            }
        }

        $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/from [`"\[]?(sites|site_domains|languages)[`"\]]?(\s|$)/', $query['query']) === 1);
        DB::disableQueryLog();
        // A few for all the rows together, not some for each row or each time it is asked.
        expect(count($queries))->toBeLessThanOrEqual(4);
    } finally {
        DB::disableQueryLog();
        app()->instance('request', $previousRequest);
    }
});
